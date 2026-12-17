<?php

namespace Civi\AmalfiWebhook;

/**
 * What is sent for each entity, and how a hook call becomes changes to send.
 *
 * Pure: no CiviCRM calls, so it is unit-tested without a database.
 */
final class Entities {

  /**
   * The APIv4 `select` sent as `data` for each entity.
   *
   * Where Amalfination's poller reads the entity, the list is the poller's, copied from
   * amalfination `dev` at 3d68e837, shared/shared/interfaces/civicrm.py:
   *   Individual   contact_query()      lines 1641-1663 (constants EMAIL..STATE_NAME, lines 56-61)
   *   Contribution contribution_query() lines 1666-1683 (CONTRIBUTION_EMAIL, line 63)
   *   Event        event_query()        lines 1686-1712 (EVENT_* constants, lines 69-78)
   *   Tag          tag_query()          lines 1715-1720
   * Individual adds `is_deleted`, because Trash is sent as an update carrying it (strategy 5).
   *
   * The poller reads no other entity, so the rest carry the fields the receiver's handlers read
   * (CiviCRM.handle_cib_webhook and the _sync_* helpers it calls) and nothing more. Address uses
   * the same columns the poller reads through address_primary.* (lines 58-61).
   * Never selected anywhere: notes, activity subject/details, financial transaction ids.
   */
  const SELECT = [
    'Individual' => [
      'id', 'contact_type', 'contact_sub_type', 'first_name', 'last_name', 'display_name',
      'email_primary.email', 'phone_primary.phone', 'address_primary.street_address',
      'address_primary.city', 'address_primary.postal_code', 'address_primary.state_province_id:name',
      'is_deleted',
    ],
    'Email' => ['id', 'contact_id', 'email', 'is_primary'],
    'Phone' => ['id', 'contact_id', 'phone', 'is_primary'],
    'Address' => [
      'id', 'contact_id', 'is_primary', 'street_address', 'city', 'postal_code',
      'state_province_id:name',
    ],
    'Tag' => ['id', 'name', 'label', 'description', 'parent_id', 'used_for'],
    'EntityTag' => ['id', 'entity_table', 'entity_id', 'tag_id'],
    'GroupContact' => ['id', 'group_id', 'contact_id', 'status'],
    'Event' => [
      'id', 'title', 'summary', 'description', 'start_date', 'end_date', 'event_type_id:label',
      'event_type_id:name', 'max_participants', 'is_active', 'is_show_location',
      'loc_block_id.address_id.name', 'loc_block_id.address_id.street_address',
      'loc_block_id.address_id.supplemental_address_1', 'loc_block_id.address_id.city',
      'loc_block_id.address_id.state_province_id:abbr', 'loc_block_id.address_id.postal_code',
    ],
    // Ids, status and role only: the person is the contact, which the receiver links by id.
    'Participant' => ['id', 'event_id', 'contact_id', 'status_id:name', 'role_id:name', 'register_date'],
    'Contribution' => [
      'id', 'total_amount', 'currency', 'receive_date', 'contribution_status_id:name', 'contact_id',
      'contact_id.display_name', 'contact_id.email_primary.email',
    ],
    // CiviVolunteer (org.civicrm.volunteer) field names. Not verified: CiviVolunteer is not
    // installed on our test server.
    'VolunteerProject' => ['id', 'title', 'description', 'is_active', 'entity_table', 'entity_id'],
    'VolunteerNeed' => [
      'id', 'project_id', 'start_time', 'end_time', 'duration', 'quantity', 'is_active', 'is_flexible',
      'role_id',
    ],
    // Off by default. No subject, no details: free text about a person.
    'Activity' => ['id', 'activity_type_id:name', 'status_id:name', 'activity_date_time'],
    'Relationship' => [
      'id', 'relationship_type_id:name', 'contact_id_a', 'contact_id_b', 'is_active', 'start_date',
      'end_date',
    ],
  ];

  /** Sent unless switched off. */
  const DEFAULT_ON = [
    'Individual', 'Email', 'Phone', 'Address', 'Tag', 'EntityTag', 'GroupContact', 'Event',
    'Participant', 'Contribution', 'VolunteerProject', 'VolunteerNeed',
  ];

  /** Sent only if switched on. */
  const DEFAULT_OFF = ['Activity', 'Relationship'];

  /**
   * Rows that name several contacts: sent only if EVERY contact named is an Individual.
   * Relationship names its two in the row; an Activity's are its ActivityContact rows (source,
   * targets, assignees), read when sending.
   */
  const MULTI_CONTACT = [
    'Relationship' => ['contact_id_a', 'contact_id_b'],
  ];

  /** Only captured when CiviVolunteer is installed. */
  const NEEDS_CIVIVOLUNTEER = ['VolunteerProject', 'VolunteerNeed'];

  /**
   * Entities about one contact, and the field naming it. Only rows whose contact is an
   * Individual are sent (strategy 4.1 and 6: nothing about Organizations or Households).
   */
  const CONTACT_FIELD = [
    'Email' => 'contact_id',
    'Phone' => 'contact_id',
    'Address' => 'contact_id',
    'EntityTag' => 'entity_id',
    'GroupContact' => 'contact_id',
    'Participant' => 'contact_id',
    'Contribution' => 'contact_id',
  ];

  /**
   * Link entities, identified by (contact, other) rather than by their own row id, because the
   * bulk hooks report contact ids, not row ids. Value: the field holding the other id.
   */
  const PAIR = [
    'EntityTag' => 'tag_id',
    'GroupContact' => 'group_id',
  ];

  /**
   * For back-fill: the field `since` filters on. An entity not listed has no usable timestamp
   * (strategy 3.4) and is back-filled in full.
   */
  const SINCE_FIELD = [
    'Individual' => 'modified_date',
    'Email' => 'contact_id.modified_date',
    'Phone' => 'contact_id.modified_date',
    'Address' => 'contact_id.modified_date',
    'Participant' => 'modified_date',
    'Contribution' => 'modified_date',
    'Activity' => 'modified_date',
    'Relationship' => 'modified_date',
  ];

  /**
   * Why back-fill cannot queue $entity, or NULL if it can. Back-fill pages through rows with
   * APIv4; CiviVolunteer without APIv4 classes is read with APIv3 when sending, and back-fill has
   * no APIv3 paging, so it refuses those rather than fail inside the API.
   */
  public static function backfillRefusal(string $entity, bool $hasApi4): ?string {
    if (in_array($entity, self::NEEDS_CIVIVOLUNTEER, TRUE) && !$hasApi4) {
      return "Back-fill of $entity needs CiviVolunteer's APIv4 support, which this site does not have. "
        . 'Changes to it are still sent as they happen.';
    }
    return NULL;
  }

  /**
   * @return string[] every entity the extension can send
   */
  public static function all(): array {
    return array_merge(self::DEFAULT_ON, self::DEFAULT_OFF);
  }

  /**
   * The payload entity for a hook's $objectName, or NULL if it is not one we send.
   *
   * Contact hooks name the contact type. Organization and Household are never sent.
   */
  public static function payloadEntity(?string $objectName): ?string {
    if ($objectName === 'Individual' || $objectName === 'Contact') {
      return 'Individual';
    }
    if ($objectName !== NULL && $objectName !== 'Individual' && isset(self::SELECT[$objectName])) {
      return $objectName;
    }
    return NULL;
  }

  /**
   * The payload action for a hook $op, or NULL for ops that are not writes.
   *
   * Trash and restore arrive as `edit` (CRM_Contact_BAO_Contact::contactTrash), so they are
   * updates; the row's `is_deleted` tells them apart.
   */
  public static function action(string $op): ?string {
    switch ($op) {
      case 'create':
        return 'create';

      case 'edit':
      case 'update':
      case 'trash':
      case 'restore':
        return 'update';

      case 'delete':
        return 'delete';

      default:
        return NULL;
    }
  }

  /** The APIv4 entity to read for a payload entity. */
  public static function apiEntity(string $entity): string {
    return $entity === 'Individual' ? 'Contact' : $entity;
  }

  /** @return string[] */
  public static function select(string $entity): array {
    return self::SELECT[$entity] ?? ['id'];
  }

  /** The queue key of a link row. */
  public static function pairKey($contactId, $otherId): string {
    return (int) $contactId . ':' . (int) $otherId;
  }

  /**
   * The APIv4 `where` that reads the row a queue item names.
   *
   * @param string $entity
   * @param string $key the queue key: the row id, or "contact:other" for a link entity
   * @return array
   */
  public static function where(string $entity, string $key): array {
    if (isset(self::PAIR[$entity])) {
      [$contactId, $otherId] = array_map('intval', explode(':', $key, 2) + [1 => 0]);
      $where = [[self::CONTACT_FIELD[$entity], '=', $contactId], [self::PAIR[$entity], '=', $otherId]];
      if ($entity === 'EntityTag') {
        array_unshift($where, ['entity_table', '=', 'civicrm_contact']);
      }
      return $where;
    }
    $where = [['id', '=', (int) $key]];
    if ($entity === 'Individual') {
      // APIv4 get hides trashed contacts unless the query names is_deleted (strategy 3.4).
      $where[] = ['contact_type', '=', 'Individual'];
      $where[] = ['is_deleted', 'IN', [TRUE, FALSE]];
    }
    if ($entity === 'Tag') {
      $where[] = ['used_for', 'CONTAINS', 'civicrm_contact'];
    }
    return $where;
  }

  /**
   * The changes one hook call reports, one per row: [['key' => string, 'id' => ?int,
   * 'last_known' => ?array], ...]. A bulk EntityTag or GroupContact call becomes one change per
   * contact.
   *
   * @param string $entity payload entity
   * @param int|null $objectId the hook's $objectId
   * @param mixed $objectRef the hook's $objectRef (a DAO, or the bulk hooks' arrays)
   * @param array $captured rows read in hook_civicrm_pre for this delete, keyed by queue key
   * @return array
   */
  public static function changesFromHook(string $entity, ?int $objectId, $objectRef, array $captured = []): array {
    if (!isset(self::PAIR[$entity])) {
      if (!$objectId) {
        return [];
      }
      $key = (string) $objectId;
      return [['key' => $key, 'id' => $objectId, 'last_known' => $captured[$key] ?? NULL]];
    }

    $changes = [];
    $contactField = self::CONTACT_FIELD[$entity];
    $otherField = self::PAIR[$entity];

    if (is_object($objectRef)) {
      // APIv4 / writeRecord: one row, $objectId is the row id. A deleted DAO may carry only its
      // id, so the pair comes from what the pre hook read.
      $row = $captured['row:' . (int) $objectId] ?? NULL;
      $contactId = $objectRef->{$contactField} ?? ($row[$contactField] ?? NULL);
      $otherId = $objectRef->{$otherField} ?? ($row[$otherField] ?? NULL);
      $table = $objectRef->entity_table ?? ($row['entity_table'] ?? 'civicrm_contact');
      if ($entity === 'EntityTag' && $table !== 'civicrm_contact') {
        return [];
      }
      if ($contactId && $otherId) {
        $key = self::pairKey($contactId, $otherId);
        $changes[] = ['key' => $key, 'id' => $objectId ?: NULL, 'last_known' => $captured[$key] ?? $row];
      }
      return $changes;
    }

    if (!is_array($objectRef) || !$objectId) {
      return [];
    }
    if ($entity === 'EntityTag') {
      // [[contact ids], 'civicrm_contact'], $objectId is the tag id (CRM_Core_BAO_EntityTag).
      if (($objectRef[1] ?? NULL) !== 'civicrm_contact' || !is_array($objectRef[0] ?? NULL)) {
        return [];
      }
      $contactIds = $objectRef[0];
    }
    else {
      // [contact ids], $objectId is the group id (CRM_Contact_BAO_GroupContact).
      $contactIds = $objectRef;
    }
    foreach ($contactIds as $contactId) {
      if (!is_numeric($contactId) || (int) $contactId <= 0) {
        continue;
      }
      $key = self::pairKey($contactId, $objectId);
      $last = $captured[$key] ?? [$contactField => (int) $contactId, $otherField => (int) $objectId];
      if ($entity === 'EntityTag') {
        $last += ['entity_table' => 'civicrm_contact'];
      }
      $changes[] = ['key' => $key, 'id' => isset($last['id']) ? (int) $last['id'] : NULL, 'last_known' => $last];
    }
    return $changes;
  }

}
