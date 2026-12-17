<?php

namespace Civi\AmalfiWebhook;

use Civi;

/**
 * The hooks: turn CiviCRM writes into outbox items. Nothing is sent from here.
 *
 * - hook_civicrm_pre, deletes only: read the row as it is before it goes, so the delete message
 *   can carry it (kept in memory for this request; a rolled-back delete never reaches
 *   postCommit and is simply forgotten).
 * - hook_civicrm_postCommit: after the transaction commits, record the change in the outbox.
 *
 * Both catch everything. A failure here is logged as hook, entity and id plus the exception
 * class (an exception message can quote SQL with a person's details) and the CiviCRM save goes
 * on as if this extension were not installed. The polling reconciliation in Amalfination, or a
 * back-fill, picks the change up later.
 */
class Capture {

  public static function pre($op, $objectName, $id, $params): void {
    if ($op !== 'delete') {
      return;
    }
    try {
      $entity = Entities::payloadEntity(is_string($objectName) ? $objectName : NULL);
      if (!$entity || !Settings::capturing($entity) || !$id) {
        return;
      }
      $rows = new ApiRowSource();
      $stash = &Civi::$statics[__CLASS__]['captured'][$entity];
      $stash = $stash ?? [];
      if (isset(Entities::PAIR[$entity])) {
        if (is_array($params) && $entity === 'EntityTag' && is_array($params[0] ?? NULL)) {
          // Bulk remove: [[contact ids], entity table], $id is the tag id.
          if (($params[1] ?? NULL) === 'civicrm_contact') {
            $stash = self::chunkedPairs($rows, $entity, (int) $id, $params[0]) + $stash;
          }
        }
        elseif (is_array($params) && $entity === 'GroupContact' && isset($params[0]) && !is_array($params[0]) && !isset($params['group_id'])) {
          // Bulk remove: [contact ids], $id is the group id.
          $stash = self::chunkedPairs($rows, $entity, (int) $id, $params) + $stash;
        }
        elseif (is_array($params) && $entity === 'EntityTag' && isset($params['tag_id'], $params['entity_id'])) {
          // CRM_Core_BAO_EntityTag::del: params name the pair, $id is the tag id.
          if (($params['entity_table'] ?? 'civicrm_contact') === 'civicrm_contact') {
            $stash = $rows->fetchPairs($entity, (int) $params['tag_id'], [(int) $params['entity_id']]) + $stash;
          }
        }
        else {
          // APIv4 delete (deleteRecord): $id is the row id.
          $row = civicrm_api4($entity, 'get', [
            'checkPermissions' => FALSE,
            'select' => Entities::select($entity),
            'where' => [['id', '=', (int) $id]],
          ])->first();
          if ($row) {
            $contactId = $row[Entities::CONTACT_FIELD[$entity]] ?? 0;
            $otherId = $row[Entities::PAIR[$entity]] ?? 0;
            $stash['row:' . (int) $id] = $row;
            $stash[Entities::pairKey($contactId, $otherId)] = $row;
          }
        }
      }
      else {
        $row = $rows->fetch($entity, (string) (int) $id);
        if ($row) {
          $stash[(string) (int) $id] = $row;
        }
      }
    }
    catch (\Throwable $e) {
      self::logFailure('pre', $objectName, $id, $e);
    }
  }

  public static function postCommit($op, $objectName, $objectId, $objectRef): void {
    try {
      $action = Entities::action((string) $op);
      $entity = Entities::payloadEntity(is_string($objectName) ? $objectName : NULL);
      if (!$action || !$entity || !Settings::capturing($entity)) {
        return;
      }
      $captured = [];
      if ($action === 'delete') {
        $captured = Civi::$statics[__CLASS__]['captured'][$entity] ?? [];
      }
      $outbox = new Outbox();
      $now = time();
      foreach (Entities::changesFromHook($entity, $objectId ? (int) $objectId : NULL, $objectRef, $captured) as $change) {
        $lastKnown = $change['last_known'];
        if ($action === 'delete' && $entity === 'GroupContact') {
          // Removal from a group keeps the row with status Removed, and says so.
          $lastKnown = ['status' => 'Removed'] + (array) $lastKnown;
          $lastKnown['status'] = 'Removed';
        }
        try {
          $outbox->record($entity, $change['key'], $change['id'], $action, $now, $action === 'delete' ? $lastKnown : NULL);
        }
        catch (\Throwable $e) {
          // One row failing must not lose the rest of a bulk change.
          self::logFailure('postCommit', $objectName, $change['key'], $e);
        }
        if ($action === 'delete') {
          unset(Civi::$statics[__CLASS__]['captured'][$entity][$change['key']]);
        }
      }
    }
    catch (\Throwable $e) {
      self::logFailure('postCommit', $objectName, $objectId, $e);
    }
  }

  /** Read the rows of a bulk removal, 500 contacts per query. */
  private static function chunkedPairs(ApiRowSource $rows, string $entity, int $otherId, array $contactIds): array {
    $found = [];
    foreach (array_chunk(array_values(array_filter($contactIds, 'is_numeric')), 500) as $chunk) {
      $found += $rows->fetchPairs($entity, $otherId, $chunk);
    }
    return $found;
  }

  private static function logFailure(string $hook, $objectName, $id, \Throwable $e): void {
    try {
      Civi::log('amalfiwebhook')->warning(sprintf('amalfiwebhook: %s capture failed for %s %s (%s); the change was not queued',
        $hook, is_string($objectName) ? $objectName : '?', is_scalar($id) ? (string) $id : '?', (new \ReflectionClass($e))->getShortName()));
    }
    catch (\Throwable $ignored) {
      // Logging must not fail a save either.
    }
  }

}
