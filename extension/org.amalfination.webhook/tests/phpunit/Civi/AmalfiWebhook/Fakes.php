<?php

namespace Civi\AmalfiWebhook\Tests;

use Civi\AmalfiWebhook\OutboxInterface;
use Civi\AmalfiWebhook\RowSourceInterface;
use Civi\AmalfiWebhook\TransportInterface;

/** In-memory outbox: items by id. */
class FakeOutbox implements OutboxInterface {

  /** Default queue time: just before the tests' clock (SenderTest::NOW). */
  const T0 = 1796860800 - 10;

  public $items = [];

  public function add(array $item): void {
    $this->items[$item['id']] = $item + [
      'entity_id' => NULL, 'attempts' => 0, 'last_known' => NULL, 'status' => 'pending',
      'next_attempt_at' => 0, 'occurred_at' => self::T0, 'queued_at' => self::T0, 'first_failed_at' => NULL,
    ];
  }

  public function due(int $now, int $limit): array {
    $due = array_filter($this->items, function ($i) use ($now) {
      return $i['status'] === 'pending' && $i['next_attempt_at'] <= $now;
    });
    return array_slice(array_values($due), 0, $limit);
  }

  public function remove(int $id, string $eventId): void {
    if (($this->items[$id]['event_id'] ?? NULL) === $eventId) {
      unset($this->items[$id]);
    }
  }

  public function reschedule(int $id, string $eventId, int $attempts, int $next, ?int $status, string $error, int $failedAt = 0): void {
    if (($this->items[$id]['event_id'] ?? NULL) === $eventId) {
      $this->items[$id] = ['attempts' => $attempts, 'next_attempt_at' => $next, 'last_status' => $status, 'last_error' => $error,
        'first_failed_at' => $this->items[$id]['first_failed_at'] ?? $failedAt] + $this->items[$id];
    }
  }

  public function fail(int $id, string $eventId, int $attempts, ?int $status, string $error, int $failedAt = 0): void {
    if (($this->items[$id]['event_id'] ?? NULL) === $eventId) {
      $this->items[$id] = ['status' => 'failed', 'attempts' => $attempts, 'last_status' => $status, 'last_error' => $error,
        'first_failed_at' => $this->items[$id]['first_failed_at'] ?? $failedAt] + $this->items[$id];
    }
  }

}

/** Rows by "entity/key"; contacts' types by id. */
class FakeRows implements RowSourceInterface {

  public $rows = [];
  public $contactTypes = [];
  public $fetches = 0;

  public function fetch(string $entity, string $key): ?array {
    $this->fetches++;
    return $this->rows["$entity/$key"] ?? NULL;
  }

  public function inScope(string $entity, array $row): bool {
    $field = \Civi\AmalfiWebhook\Entities::CONTACT_FIELD[$entity] ?? NULL;
    if ($entity === 'Individual') {
      return ($row['contact_type'] ?? 'Individual') === 'Individual';
    }
    if (!$field) {
      return TRUE;
    }
    return ($this->contactTypes[$row[$field] ?? 0] ?? NULL) === 'Individual';
  }

}

/** Answers from a script; records every request. */
class FakeTransport implements TransportInterface {

  public $responses = [];
  public $requests = [];

  public function post(string $url, string $body, array $headers): array {
    $this->requests[] = ['url' => $url, 'body' => $body, 'headers' => $headers];
    $next = array_shift($this->responses);
    return $next ?? ['status' => 200, 'retry_after' => NULL, 'error' => NULL];
  }

}
