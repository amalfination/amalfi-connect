<?php

namespace Civi\AmalfiWebhook;

/**
 * Collapsing a new change into the item already queued for the same row.
 *
 * One queue item per row (entity + key). A second change before the first is sent does not add a
 * message: the item is rewritten to say what to send now. Pure, so it is unit-tested.
 */
final class Collapse {

  /**
   * The action to send after $new happens to a row whose queued action is $old.
   *
   * - A delete always wins: the row is gone.
   * - A create not yet sent stays a create when the row is then edited.
   * - Anything else takes the newer action (a row removed then added back, e.g. a tag
   *   re-applied, is a create).
   */
  public static function action(?string $old, string $new): string {
    if ($new === 'delete') {
      return 'delete';
    }
    if ($old === 'create' && $new === 'update') {
      return 'create';
    }
    return $new;
  }

  /**
   * The item to store for a change.
   *
   * The item becomes a new message: new event_id (so a receiver that has already applied the
   * old one does not drop it as a duplicate), attempts and the 24-hour clock restart, and it is
   * due now. A failed item is revived the same way: the row has changed since it failed.
   *
   * @param array|null $pending the stored item, or NULL if none
   * @param array $change ['action', 'id', 'occurred_at' (epoch), 'last_known' (?array)]
   * @param int $now epoch seconds
   * @param string $eventId a fresh uuid
   * @return array the item fields to write
   */
  public static function merge(?array $pending, array $change, int $now, string $eventId): array {
    $action = self::action($pending['action'] ?? NULL, $change['action']);
    $occurred = max((int) ($pending['occurred_at'] ?? 0), (int) $change['occurred_at']);
    $lastKnown = NULL;
    if ($action === 'delete') {
      $lastKnown = $change['last_known'] ?? ($pending['last_known'] ?? NULL);
    }
    // A row deleted and then added back (a bulk untag and re-tag) is a new row: the deleted row's
    // id must not be kept. Its id, when the hook did not give it, is read at send time.
    $keepOldId = ($pending['action'] ?? NULL) !== 'delete' || $action === 'delete';
    return [
      'entity_id' => $change['id'] ?? ($keepOldId ? ($pending['entity_id'] ?? NULL) : NULL),
      'action' => $action,
      'status' => 'pending',
      'event_id' => $eventId,
      'occurred_at' => $occurred,
      'queued_at' => $now,
      'next_attempt_at' => $now,
      'attempts' => 0,
      'first_failed_at' => NULL,
      'last_status' => NULL,
      'last_error' => NULL,
      'last_known' => $lastKnown,
    ];
  }

}
