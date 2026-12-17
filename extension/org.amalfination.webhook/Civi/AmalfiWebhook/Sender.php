<?php

namespace Civi\AmalfiWebhook;

/**
 * Sends what is due in the outbox: one run of the scheduled job.
 *
 * No CiviCRM calls of its own: the outbox, the row source and the transport are passed in, so
 * the whole send path is unit-tested with fakes.
 *
 * Per item:
 * - an entity switched off since it was queued: dropped;
 * - a delete: `data` is the row as it was just before the delete (read in hook_civicrm_pre);
 * - anything else: `data` is the row read now. A row that is no longer there (or is a test or
 *   template row the read does not return) is dropped: a real delete fires its own hook, which
 *   has already turned the item into a delete;
 * - a row about a contact that is not an Individual: dropped;
 * - then signed, posted, and removed, rescheduled or failed per RetryPolicy.
 *
 * A run stops early after three items in a row could not be delivered (the destination is
 * down: no point waiting out a timeout per item) or when its time budget is spent.
 */
class Sender {

  const STOP_AFTER_CONSECUTIVE_RETRIES = 3;

  /** @var OutboxInterface */
  private $outbox;

  /** @var RowSourceInterface */
  private $rows;

  /** @var TransportInterface */
  private $transport;

  /** @var callable(): int */
  private $clock;

  /** @var callable(string, string): void|null */
  private $log;

  /** @var string */
  private $url;

  /** @var string */
  private $secret;

  /** @var string|null */
  private $site;

  /** @var string[] */
  private $enabled;

  /** @var string */
  private $version;

  /**
   * @param array $config url, secret, site (?string), entities (enabled payload entities),
   *   version (optional, for the User-Agent)
   * @param callable|null $clock returns epoch seconds
   * @param callable|null $log fn(string $level, string $message); messages carry no row data
   */
  public function __construct(OutboxInterface $outbox, RowSourceInterface $rows, TransportInterface $transport, array $config, ?callable $clock = NULL, ?callable $log = NULL) {
    $this->outbox = $outbox;
    $this->rows = $rows;
    $this->transport = $transport;
    $this->url = (string) $config['url'];
    $this->secret = (string) $config['secret'];
    $this->site = $config['site'] ?? NULL;
    $this->enabled = array_values($config['entities'] ?? []);
    $this->version = $config['version'] ?? '1.0.0';
    $this->clock = $clock ?? 'time';
    $this->log = $log;
  }

  /**
   * @return array counts: sent, retry, failed, skipped; stopped_early (bool)
   */
  public function run(int $limit = 200, int $budgetSeconds = 50): array {
    $stats = ['sent' => 0, 'retry' => 0, 'failed' => 0, 'skipped' => 0, 'stopped_early' => FALSE];
    $start = $this->now();
    $retriesInARow = 0;
    foreach ($this->outbox->due($start, $limit) as $item) {
      if ($this->now() - $start >= $budgetSeconds) {
        $stats['stopped_early'] = TRUE;
        break;
      }
      $outcome = $this->sendOne($item);
      $stats[$outcome]++;
      $retriesInARow = $outcome === 'retry' ? $retriesInARow + 1 : 0;
      if ($retriesInARow >= self::STOP_AFTER_CONSECUTIVE_RETRIES) {
        $stats['stopped_early'] = TRUE;
        break;
      }
    }
    return $stats;
  }

  /**
   * @return string sent|retry|failed|skipped
   */
  public function sendOne(array $item): string {
    $id = (int) $item['id'];
    $eventId = (string) $item['event_id'];
    $entity = (string) $item['entity'];
    $label = $entity . ' ' . ($item['entity_id'] ?? $item['entity_key']);
    $attempts = (int) $item['attempts'] + 1;

    try {
      if (!in_array($entity, $this->enabled, TRUE)) {
        $this->outbox->remove($id, $eventId);
        $this->log('info', "$label dropped: sending $entity is switched off");
        return 'skipped';
      }

      if ($item['action'] === 'delete') {
        $data = $this->onlySelected($entity, (array) ($item['last_known'] ?? []));
      }
      else {
        $data = $this->rows->fetch($entity, (string) $item['entity_key']);
        if ($data === NULL) {
          $this->outbox->remove($id, $eventId);
          $this->log('info', "$label dropped: no such row to send");
          return 'skipped';
        }
      }
      if (!$this->rows->inScope($entity, $data)) {
        $this->outbox->remove($id, $eventId);
        $this->log('info', "$label dropped: not about an Individual");
        return 'skipped';
      }

      // The top-level id is the row sent: for anything but a delete, the row read now (a queued
      // id can be stale: a tag removed and added back is a new EntityTag row).
      $rowId = ($item['action'] !== 'delete' && isset($data['id'])) ? $data['id'] : ($item['entity_id'] ?? ($data['id'] ?? NULL));
      $payload = Payload::build($entity, (string) $item['action'], $rowId === NULL ? NULL : (int) $rowId, $data,
        $eventId, (int) $item['occurred_at'], $this->now(), $this->site);
      $body = Payload::encode($payload);
      $response = $this->transport->post($this->url, $body, Payload::headers($body, $this->secret, $this->version));
      $status = $response['status'] ?? NULL;
      $decision = RetryPolicy::decide($attempts, $this->firstFailedAt($item), $this->now(), $status, $response['retry_after'] ?? NULL);
      $reason = $decision['reason'];
      if ($status === NULL && !empty($response['error'])) {
        $reason .= ': ' . $response['error'];
      }
    }
    catch (\Throwable $e) {
      // A read or encode failure here: try again later. The class only; messages can hold data.
      $status = NULL;
      $decision = RetryPolicy::decide($attempts, $this->firstFailedAt($item), $this->now(), NULL);
      $reason = $decision['reason'] . ': ' . (new \ReflectionClass($e))->getShortName();
    }

    switch ($decision['outcome']) {
      case 'sent':
        $this->outbox->remove($id, $eventId);
        $this->log('info', "$label {$item['action']} sent ($reason)");
        return 'sent';

      case 'retry':
        $this->outbox->reschedule($id, $eventId, $attempts, (int) $decision['next_attempt_at'], $status, $reason, $this->now());
        $this->log('warning', "$label not delivered, attempt $attempts ($reason); will retry");
        return 'retry';

      default:
        $this->outbox->fail($id, $eventId, $attempts, $status, $reason, $this->now());
        $this->log('error', "$label failed ($reason)");
        return 'failed';
    }
  }

  /** The selected fields only (and the id): a pre-captured row never carries more. */
  private function onlySelected(string $entity, array $row): array {
    return array_intersect_key($row, array_flip(Entities::select($entity)));
  }

  private function firstFailedAt(array $item): ?int {
    return isset($item['first_failed_at']) ? (int) $item['first_failed_at'] : NULL;
  }

  private function now(): int {
    return (int) call_user_func($this->clock);
  }

  private function log(string $level, string $message): void {
    if ($this->log) {
      call_user_func($this->log, $level, $message);
    }
  }

}
