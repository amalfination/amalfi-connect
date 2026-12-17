<?php

namespace Civi\AmalfiWebhook;

use CRM_Core_DAO;

/**
 * The queue: table civicrm_amalfi_webhook_outbox, one row per CiviCRM row with a change waiting.
 *
 * Not Civi::queue(). The strategy names it, but its items cannot be found by (entity, id), so a
 * second change to the same row could not collapse into the first, and its retry interval is
 * fixed rather than per item. A small table gives both, plus a plain list of what is pending or
 * failed for the admin screen. Sent items are deleted at once; only pending and failed remain.
 *
 * Times are epoch seconds (no time-zone conversions in SQL).
 *
 * Concurrency: every write that follows a read is conditional on the item's event_id being the
 * one read. Recording a change gives the item a new event_id, so a sender that read the old
 * version can never delete or reschedule the newer change (it is sent on the next run).
 */
class Outbox implements OutboxInterface {

  const TABLE = 'civicrm_amalfi_webhook_outbox';

  const COLUMNS = 'id, entity, entity_key, entity_id, action, status, event_id, occurred_at, queued_at, next_attempt_at, attempts, first_failed_at, last_status, last_error, last_known';

  /**
   * Record one change, collapsing it into the item already queued for the row.
   *
   * @param string $entity payload entity
   * @param string $key row id, or "contact:other" for a link entity
   * @param int|null $id the row id, if known
   * @param string $action create|update|delete
   * @param int $occurredAt epoch seconds
   * @param array|null $lastKnown the row before a delete
   */
  public function record(string $entity, string $key, ?int $id, string $action, int $occurredAt, ?array $lastKnown = NULL): void {
    $change = ['action' => $action, 'id' => $id, 'occurred_at' => $occurredAt, 'last_known' => $action === 'delete' ? $lastKnown : NULL];
    for ($try = 0; $try < 5; $try++) {
      $now = time();
      $pending = $this->find($entity, $key);
      $item = Collapse::merge($pending, $change, $now, Payload::uuid4());
      if ($pending === NULL) {
        $dao = CRM_Core_DAO::executeQuery(
          'INSERT IGNORE INTO ' . self::TABLE . ' (entity, entity_key, entity_id, action, status, event_id, occurred_at, queued_at, next_attempt_at, attempts, last_known)
           VALUES (%1, %2, NULLIF(%3, 0), %4, %5, %6, %7, %8, %9, 0, NULLIF(%10, \'\'))',
          $this->params($entity, $key, $item)
        );
      }
      else {
        $params = $this->params($entity, $key, $item);
        $params[11] = [$pending['id'], 'Integer'];
        $params[12] = [$pending['event_id'], 'String'];
        $dao = CRM_Core_DAO::executeQuery(
          'UPDATE ' . self::TABLE . ' SET entity_id = NULLIF(%3, 0), action = %4, status = %5, event_id = %6, occurred_at = %7,
             queued_at = %8, next_attempt_at = %9, attempts = 0, first_failed_at = NULL, last_status = NULL, last_error = NULL, last_known = NULLIF(%10, \'\')
           WHERE id = %11 AND event_id = %12',
          $params
        );
      }
      // affectedRows(), not SELECT ROW_COUNT(): through CiviCRM's DAO layer the latter reads 0.
      if ((int) $dao->affectedRows() === 1) {
        return;
      }
      // Someone else inserted or changed this item between our read and write: merge again.
    }
    throw new \RuntimeException('outbox item kept changing');
  }

  /** The item for a row, or NULL. */
  public function find(string $entity, string $key): ?array {
    $dao = CRM_Core_DAO::executeQuery(
      'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . ' WHERE entity = %1 AND entity_key = %2',
      [1 => [$entity, 'String'], 2 => [$key, 'String']]
    );
    return $dao->fetch() ? self::row($dao) : NULL;
  }

  public function due(int $now, int $limit): array {
    $dao = CRM_Core_DAO::executeQuery(
      'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . " WHERE status = 'pending' AND next_attempt_at <= %1
       ORDER BY next_attempt_at, id LIMIT %2",
      [1 => [$now, 'Integer'], 2 => [max(1, $limit), 'Integer']]
    );
    $items = [];
    while ($dao->fetch()) {
      $items[] = self::row($dao);
    }
    return $items;
  }

  public function remove(int $id, string $eventId): void {
    CRM_Core_DAO::executeQuery('DELETE FROM ' . self::TABLE . ' WHERE id = %1 AND event_id = %2',
      [1 => [$id, 'Integer'], 2 => [$eventId, 'String']]);
  }

  public function reschedule(int $id, string $eventId, int $attempts, int $next, ?int $status, string $error, int $failedAt = 0): void {
    $this->setOutcome($id, $eventId, 'pending', $attempts, $next, $status, $error, $failedAt ?: time());
  }

  public function fail(int $id, string $eventId, int $attempts, ?int $status, string $error, int $failedAt = 0): void {
    $this->setOutcome($id, $eventId, 'failed', $attempts, time(), $status, $error, $failedAt ?: time());
  }

  /**
   * Items for the admin screen and the API, without the stored row data.
   *
   * @param string $status pending|failed|all
   */
  public function list(string $status = 'all', int $limit = 200): array {
    $where = in_array($status, ['pending', 'failed'], TRUE) ? 'WHERE status = %1' : '';
    $dao = CRM_Core_DAO::executeQuery(
      'SELECT id, entity, entity_key, entity_id, action, status, occurred_at, queued_at, next_attempt_at, attempts, first_failed_at, last_status, last_error
       FROM ' . self::TABLE . " $where ORDER BY status, next_attempt_at, id LIMIT %2",
      [1 => [$status, 'String'], 2 => [max(1, $limit), 'Integer']]
    );
    $items = [];
    while ($dao->fetch()) {
      $items[] = [
        'id' => (int) $dao->id,
        'entity' => $dao->entity,
        'entity_key' => $dao->entity_key,
        'entity_id' => $dao->entity_id === NULL ? NULL : (int) $dao->entity_id,
        'action' => $dao->action,
        'status' => $dao->status,
        'occurred_at' => Payload::isoUtc((int) $dao->occurred_at),
        'queued_at' => Payload::isoUtc((int) $dao->queued_at),
        'next_attempt_at' => $dao->status === 'pending' ? Payload::isoUtc((int) $dao->next_attempt_at) : NULL,
        'attempts' => (int) $dao->attempts,
        'first_failed_at' => $dao->first_failed_at === NULL ? NULL : Payload::isoUtc((int) $dao->first_failed_at),
        'last_status' => $dao->last_status === NULL ? NULL : (int) $dao->last_status,
        'last_error' => $dao->last_error,
      ];
    }
    return $items;
  }

  /** @return array ['pending' => n, 'failed' => n] */
  public function counts(): array {
    $counts = ['pending' => 0, 'failed' => 0];
    $dao = CRM_Core_DAO::executeQuery('SELECT status, COUNT(*) AS n FROM ' . self::TABLE . ' GROUP BY status');
    while ($dao->fetch()) {
      $counts[$dao->status] = (int) $dao->n;
    }
    return $counts;
  }

  /**
   * Put failed items back in the queue, as new messages due now.
   *
   * @param int[] $ids none: every failed item
   * @return int items revived
   */
  public function retryFailed(array $ids = []): int {
    $revived = 0;
    foreach ($this->failedIds($ids) as $id) {
      $dao = CRM_Core_DAO::executeQuery(
        'UPDATE ' . self::TABLE . " SET status = 'pending', attempts = 0, first_failed_at = NULL, queued_at = %2, next_attempt_at = %2,
           event_id = %3, last_status = NULL, last_error = NULL WHERE id = %1 AND status = 'failed'",
        [1 => [$id, 'Integer'], 2 => [time(), 'Integer'], 3 => [Payload::uuid4(), 'String']]
      );
      $revived += (int) $dao->affectedRows();
    }
    return $revived;
  }

  /**
   * Delete failed items (with the row data a failed delete holds).
   *
   * @param int[] $ids none: every failed item
   * @return int items deleted
   */
  public function purgeFailed(array $ids = []): int {
    $purged = 0;
    foreach ($this->failedIds($ids) as $id) {
      $dao = CRM_Core_DAO::executeQuery('DELETE FROM ' . self::TABLE . " WHERE id = %1 AND status = 'failed'", [1 => [$id, 'Integer']]);
      $purged += (int) $dao->affectedRows();
    }
    return $purged;
  }

  private function failedIds(array $ids): array {
    if ($ids) {
      return array_values(array_filter(array_map('intval', $ids)));
    }
    $dao = CRM_Core_DAO::executeQuery('SELECT id FROM ' . self::TABLE . " WHERE status = 'failed'");
    $found = [];
    while ($dao->fetch()) {
      $found[] = (int) $dao->id;
    }
    return $found;
  }

  private function setOutcome(int $id, string $eventId, string $status, int $attempts, int $next, ?int $httpStatus, string $error, int $failedAt): void {
    CRM_Core_DAO::executeQuery(
      'UPDATE ' . self::TABLE . ' SET status = %3, attempts = %4, next_attempt_at = %5, last_status = NULLIF(%6, 0), last_error = %7,
         first_failed_at = COALESCE(first_failed_at, %8)
       WHERE id = %1 AND event_id = %2',
      [
        1 => [$id, 'Integer'],
        2 => [$eventId, 'String'],
        3 => [$status, 'String'],
        4 => [$attempts, 'Integer'],
        5 => [$next, 'Integer'],
        6 => [(int) $httpStatus, 'Integer'],
        7 => [mb_substr($error, 0, 255), 'String'],
        8 => [$failedAt, 'Integer'],
      ]
    );
  }

  /** NULLs travel as 0 / '' and are turned back by NULLIF in the SQL. */
  private function params(string $entity, string $key, array $item): array {
    $lastKnown = $item['last_known'] === NULL ? NULL : json_encode($item['last_known'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return [
      1 => [$entity, 'String'],
      2 => [$key, 'String'],
      3 => [(int) ($item['entity_id'] ?? 0), 'Integer'],
      4 => [$item['action'], 'String'],
      5 => [$item['status'], 'String'],
      6 => [$item['event_id'], 'String'],
      7 => [$item['occurred_at'], 'Integer'],
      8 => [$item['queued_at'], 'Integer'],
      9 => [$item['next_attempt_at'], 'Integer'],
      10 => [$lastKnown ?? '', 'String'],
    ];
  }

  private static function row($dao): array {
    $lastKnown = $dao->last_known === NULL || $dao->last_known === '' ? NULL : json_decode($dao->last_known, TRUE);
    return [
      'id' => (int) $dao->id,
      'entity' => $dao->entity,
      'entity_key' => $dao->entity_key,
      'entity_id' => $dao->entity_id === NULL ? NULL : (int) $dao->entity_id,
      'action' => $dao->action,
      'status' => $dao->status,
      'event_id' => $dao->event_id,
      'occurred_at' => (int) $dao->occurred_at,
      'queued_at' => (int) $dao->queued_at,
      'next_attempt_at' => (int) $dao->next_attempt_at,
      'attempts' => (int) $dao->attempts,
      'first_failed_at' => $dao->first_failed_at === NULL ? NULL : (int) $dao->first_failed_at,
      'last_status' => $dao->last_status === NULL ? NULL : (int) $dao->last_status,
      'last_error' => $dao->last_error,
      'last_known' => is_array($lastKnown) ? $lastKnown : NULL,
    ];
  }

}
