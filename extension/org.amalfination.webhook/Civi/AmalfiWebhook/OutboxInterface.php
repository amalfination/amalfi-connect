<?php

namespace Civi\AmalfiWebhook;

/**
 * Where queued changes are kept. CiviCRM implementation: Outbox (SQL table); tests use a fake.
 */
interface OutboxInterface {

  /**
   * Items due now, oldest due first. Each: id, entity, entity_key, entity_id, action, event_id,
   * occurred_at, queued_at, attempts, first_failed_at (?int) (ints are ints), last_known (?array).
   */
  public function due(int $now, int $limit): array;

  /** Remove an item: sent, or nothing to send. No-op if it changed since read (event_id). */
  public function remove(int $id, string $eventId): void;

  /** Try again at $next. No-op if the item changed since it was read. */
  public function reschedule(int $id, string $eventId, int $attempts, int $next, ?int $status, string $error, int $failedAt = 0): void;

  /** Give up on the item; it stays listed as failed. No-op if it changed since it was read. */
  public function fail(int $id, string $eventId, int $attempts, ?int $status, string $error, int $failedAt = 0): void;

}
