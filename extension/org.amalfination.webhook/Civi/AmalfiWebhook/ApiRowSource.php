<?php

namespace Civi\AmalfiWebhook;

/**
 * Reads rows with APIv4 (permission checks off: this runs as the system, from cron).
 *
 * CiviVolunteer entities are read with APIv4 when CiviVolunteer provides it, else APIv3.
 */
class ApiRowSource implements RowSourceInterface {

  /** @var array contact id => contact_type, or FALSE when there is no such contact */
  private $contactTypes = [];

  public function fetch(string $entity, string $key): ?array {
    $select = Entities::select($entity);
    $where = Entities::where($entity, $key);
    $apiEntity = Entities::apiEntity($entity);

    if (in_array($entity, Entities::NEEDS_CIVIVOLUNTEER, TRUE) && !class_exists('\\Civi\\Api4\\' . $apiEntity)) {
      $result = civicrm_api3($apiEntity, 'get', ['id' => (int) $key, 'return' => $select, 'sequential' => 1]);
      $row = $result['values'][0] ?? NULL;
      return $row ? array_intersect_key($row, array_flip($select)) : NULL;
    }

    $row = civicrm_api4($apiEntity, 'get', [
      'checkPermissions' => FALSE,
      'select' => $select,
      'where' => $where,
      'limit' => 1,
    ])->first();
    return $row ?: NULL;
  }

  /**
   * Fetch several rows at once, for the pre hook of a bulk tag removal.
   *
   * @return array queue key => row
   */
  public function fetchPairs(string $entity, int $otherId, array $contactIds): array {
    if (!isset(Entities::PAIR[$entity]) || !$contactIds) {
      return [];
    }
    $contactField = Entities::CONTACT_FIELD[$entity];
    $otherField = Entities::PAIR[$entity];
    $where = [[$otherField, '=', $otherId], [$contactField, 'IN', array_map('intval', $contactIds)]];
    if ($entity === 'EntityTag') {
      $where[] = ['entity_table', '=', 'civicrm_contact'];
    }
    $rows = civicrm_api4($entity, 'get', [
      'checkPermissions' => FALSE,
      'select' => Entities::select($entity),
      'where' => $where,
    ]);
    $byKey = [];
    foreach ($rows as $row) {
      $byKey[Entities::pairKey($row[$contactField], $row[$otherField])] = $row;
    }
    return $byKey;
  }

  public function inScope(string $entity, array $row): bool {
    if ($entity === 'Individual') {
      return !isset($row['contact_type']) || $row['contact_type'] === 'Individual';
    }
    if ($entity === 'EntityTag' && ($row['entity_table'] ?? 'civicrm_contact') !== 'civicrm_contact') {
      return FALSE;
    }
    if (isset(Entities::MULTI_CONTACT[$entity])) {
      $ids = array_map(function ($field) use ($row) {
        return (int) ($row[$field] ?? 0);
      }, Entities::MULTI_CONTACT[$entity]);
      return $this->allIndividuals($ids);
    }
    if ($entity === 'Activity') {
      // Source, targets and assignees. None found (a deleted activity's are gone): not sent.
      $ids = array_column((array) civicrm_api4('ActivityContact', 'get', [
        'checkPermissions' => FALSE,
        'select' => ['contact_id'],
        'where' => [['activity_id', '=', (int) ($row['id'] ?? 0)]],
      ]), 'contact_id');
      return $this->allIndividuals($ids);
    }
    if (!isset(Entities::CONTACT_FIELD[$entity])) {
      return TRUE;
    }
    $contactId = (int) ($row[Entities::CONTACT_FIELD[$entity]] ?? 0);
    if ($contactId <= 0) {
      return FALSE;
    }
    return $this->contactType($contactId) === 'Individual';
  }

  /** At least one contact, and every one an Individual. */
  private function allIndividuals(array $contactIds): bool {
    $contactIds = array_filter(array_map('intval', $contactIds));
    if (!$contactIds) {
      return FALSE;
    }
    foreach ($contactIds as $contactId) {
      if ($this->contactType($contactId) !== 'Individual') {
        return FALSE;
      }
    }
    return TRUE;
  }

  /** The contact's type, trashed contacts included; NULL if there is no such contact. */
  private function contactType(int $contactId): ?string {
    if (!array_key_exists($contactId, $this->contactTypes)) {
      $contact = civicrm_api4('Contact', 'get', [
        'checkPermissions' => FALSE,
        'select' => ['contact_type'],
        'where' => [['id', '=', $contactId], ['is_deleted', 'IN', [TRUE, FALSE]]],
        'limit' => 1,
      ])->first();
      $this->contactTypes[$contactId] = $contact['contact_type'] ?? FALSE;
    }
    return $this->contactTypes[$contactId] ?: NULL;
  }

}
