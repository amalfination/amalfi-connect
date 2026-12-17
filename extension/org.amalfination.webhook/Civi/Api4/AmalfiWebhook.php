<?php

namespace Civi\Api4;

/**
 * Amalfination webhook sender: queue inspection and control.
 *
 * - `getQueue`: pending and failed items (no row data).
 * - `backfill`: queue current rows of one entity, optionally only those changed since a date.
 * - `run`: send what is due now (what the scheduled job does).
 * - `retry`: put failed items back in the queue.
 * - `purge`: delete failed items.
 *
 * All actions need "administer CiviCRM".
 *
 * @searchable none
 * @package Civi\Api4
 */
class AmalfiWebhook extends Generic\AbstractEntity {

  public static function getQueue($checkPermissions = TRUE) {
    return (new Action\AmalfiWebhook\GetQueue(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  public static function backfill($checkPermissions = TRUE) {
    return (new Action\AmalfiWebhook\Backfill(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  public static function run($checkPermissions = TRUE) {
    return (new Action\AmalfiWebhook\Run(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  public static function retry($checkPermissions = TRUE) {
    return (new Action\AmalfiWebhook\Retry(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  public static function purge($checkPermissions = TRUE) {
    return (new Action\AmalfiWebhook\Purge(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  public static function getFields($checkPermissions = TRUE) {
    return (new Generic\BasicGetFieldsAction(__CLASS__, __FUNCTION__, function() {
      return [
        ['name' => 'id', 'data_type' => 'Integer', 'title' => 'Queue item ID'],
        ['name' => 'entity', 'data_type' => 'String'],
        ['name' => 'entity_key', 'data_type' => 'String'],
        ['name' => 'entity_id', 'data_type' => 'Integer'],
        ['name' => 'action', 'data_type' => 'String'],
        ['name' => 'status', 'data_type' => 'String'],
        ['name' => 'occurred_at', 'data_type' => 'String'],
        ['name' => 'queued_at', 'data_type' => 'String'],
        ['name' => 'next_attempt_at', 'data_type' => 'String'],
        ['name' => 'attempts', 'data_type' => 'Integer'],
        ['name' => 'last_status', 'data_type' => 'Integer'],
        ['name' => 'last_error', 'data_type' => 'String'],
      ];
    }))->setCheckPermissions($checkPermissions);
  }

  public static function permissions() {
    return [
      'meta' => ['administer CiviCRM'],
      'default' => ['administer CiviCRM'],
    ];
  }

}
