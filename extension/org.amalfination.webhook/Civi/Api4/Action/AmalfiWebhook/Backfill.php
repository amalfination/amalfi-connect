<?php

namespace Civi\Api4\Action\AmalfiWebhook;

use Civi\AmalfiWebhook\Entities;
use Civi\AmalfiWebhook\Outbox;
use Civi\AmalfiWebhook\Settings;
use Civi\Api4\Generic\Result;

/**
 * Queue the current rows of one entity as updates, so they are sent again.
 *
 * `since` keeps only rows changed since then, where CiviCRM records a change time: Individual,
 * Participant, Contribution, Activity and Relationship by their own `modified_date`; Email, Phone
 * and Address by their contact's. Tag, EntityTag, GroupContact, Event and the CiviVolunteer
 * entities have no change time (Event has none in APIv4) and are queued in full.
 *
 * Queued items collapse with anything already queued for the same row, so running a back-fill
 * twice sends each row once. Only contacts' rows for Individuals are sent (checked when sending).
 *
 * @method $this setEntity(string $entity)
 * @method string getEntity()
 * @method $this setSince(string $since)
 * @method string getSince()
 * @method $this setLimit(int $limit)
 * @method int getLimit()
 */
class Backfill extends \Civi\Api4\Generic\AbstractAction {

  /**
   * Payload entity name, e.g. Individual, EntityTag, Contribution.
   *
   * @var string
   * @required
   */
  protected $entity;

  /**
   * Only rows changed on or after this date-time (CiviCRM's time zone), e.g. "2026-12-01 00:00:00".
   *
   * @var string
   */
  protected $since;

  /**
   * At most this many rows (0 = no limit).
   *
   * @var int
   */
  protected $limit = 0;

  const PAGE = 500;

  public function _run(Result $result) {
    $entity = (string) $this->entity;
    if (!in_array($entity, Entities::all(), TRUE)) {
      throw new \CRM_Core_Exception('Unknown entity. One of: ' . implode(', ', Entities::all()));
    }
    if (!Settings::current()['ready']) {
      throw new \CRM_Core_Exception('The webhook is switched off or not configured; nothing would be sent.');
    }
    if (!Settings::capturing($entity)) {
      throw new \CRM_Core_Exception("Sending $entity is switched off (or CiviVolunteer is not installed).");
    }
    $refusal = Entities::backfillRefusal($entity, class_exists('\\Civi\\Api4\\' . Entities::apiEntity($entity)));
    if ($refusal) {
      throw new \CRM_Core_Exception($refusal);
    }

    $where = [];
    if ($entity === 'Individual') {
      $where[] = ['contact_type', '=', 'Individual'];
      $where[] = ['is_deleted', 'IN', [TRUE, FALSE]];
    }
    elseif ($entity === 'Tag') {
      $where[] = ['used_for', 'CONTAINS', 'civicrm_contact'];
    }
    elseif ($entity === 'EntityTag') {
      $where[] = ['entity_table', '=', 'civicrm_contact'];
    }
    if (isset(Entities::CONTACT_FIELD[$entity]) && $entity !== 'EntityTag') {
      $where[] = [Entities::CONTACT_FIELD[$entity] . '.contact_type', '=', 'Individual'];
    }
    if ($this->since && isset(Entities::SINCE_FIELD[$entity])) {
      $where[] = [Entities::SINCE_FIELD[$entity], '>=', $this->since];
    }

    $select = ['id'];
    if (isset(Entities::PAIR[$entity])) {
      $select[] = Entities::CONTACT_FIELD[$entity];
      $select[] = Entities::PAIR[$entity];
    }

    $outbox = new Outbox();
    $queued = 0;
    $lastId = 0;
    $max = (int) $this->limit;
    $apiEntity = Entities::apiEntity($entity);
    while (TRUE) {
      $page = civicrm_api4($apiEntity, 'get', [
        'checkPermissions' => FALSE,
        'select' => $select,
        'where' => array_merge($where, [['id', '>', $lastId]]),
        'orderBy' => ['id' => 'ASC'],
        'limit' => self::PAGE,
      ]);
      if (!count($page)) {
        break;
      }
      $now = time();
      foreach ($page as $row) {
        $lastId = (int) $row['id'];
        $key = isset(Entities::PAIR[$entity])
          ? Entities::pairKey($row[Entities::CONTACT_FIELD[$entity]], $row[Entities::PAIR[$entity]])
          : (string) $lastId;
        $outbox->record($entity, $key, $lastId, 'update', $now);
        $queued++;
        if ($max && $queued >= $max) {
          break 2;
        }
      }
    }
    $result[] = ['entity' => $entity, 'queued' => $queued, 'since' => $this->since ?: NULL];
  }

}
