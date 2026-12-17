<?php

/**
 * org.amalfination.webhook: send CiviCRM changes to one signed HTTPS webhook.
 *
 * The hooks only queue. Sending is the scheduled job's (Job.amalfi_webhook_send), so a slow or
 * unreachable destination can never slow or fail a CiviCRM save. See README.md.
 *
 * Copyright (C) 2026 Technology Strategies Pty Ltd (trading as Amalfination).
 * License: GPL-3.0-or-later. See LICENSE.txt.
 */

require_once 'amalfiwebhook.civix.php';

use CRM_Amalfiwebhook_ExtensionUtil as E;

/**
 * Implements hook_civicrm_config().
 */
function amalfiwebhook_civicrm_config(&$config): void {
  _amalfiwebhook_civix_civicrm_config($config);
}

/**
 * Implements hook_civicrm_install().
 */
function amalfiwebhook_civicrm_install(): void {
  _amalfiwebhook_civix_civicrm_install();
}

/**
 * Implements hook_civicrm_enable().
 */
function amalfiwebhook_civicrm_enable(): void {
  _amalfiwebhook_civix_civicrm_enable();
}

/**
 * Implements hook_civicrm_pre(): remember a row before it is deleted.
 */
function amalfiwebhook_civicrm_pre($op, $objectName, $id, &$params): void {
  \Civi\AmalfiWebhook\Capture::pre($op, $objectName, $id, $params);
}

/**
 * Implements hook_civicrm_postCommit(): queue the change once it is committed.
 */
function amalfiwebhook_civicrm_postCommit($op, $objectName, $objectId, $objectRef): void {
  \Civi\AmalfiWebhook\Capture::postCommit($op, $objectName, $objectId, $objectRef);
}

/**
 * Implements hook_civicrm_navigationMenu(): Administer > System Settings > Amalfination Webhook.
 */
function amalfiwebhook_civicrm_navigationMenu(&$menu): void {
  _amalfiwebhook_civix_insert_navigation_menu($menu, 'Administer/System Settings', [
    'label' => E::ts('Amalfination Webhook'),
    'name' => 'amalfiwebhook_settings',
    'url' => 'civicrm/admin/amalfiwebhook?reset=1',
    'permission' => 'administer CiviCRM',
    'operator' => 'OR',
    'separator' => 0,
  ]);
  _amalfiwebhook_civix_insert_navigation_menu($menu, 'Administer/System Settings', [
    'label' => E::ts('Amalfination Webhook Queue'),
    'name' => 'amalfiwebhook_queue',
    'url' => 'civicrm/admin/amalfiwebhook/queue?reset=1',
    'permission' => 'administer CiviCRM',
    'operator' => 'OR',
    'separator' => 0,
  ]);
}
