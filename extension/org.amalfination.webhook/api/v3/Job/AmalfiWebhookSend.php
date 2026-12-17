<?php

/**
 * Job.amalfi_webhook_send: send what is due in the Amalfination webhook queue.
 *
 * One run at a time (a lock), at most `limit` items (default 200) and about 50 seconds, so a
 * per-minute cron never overlaps itself.
 */

use Civi\AmalfiWebhook\Settings;

function _civicrm_api3_job_amalfi_webhook_send_spec(&$spec) {
  $spec['limit'] = [
    'title' => 'Maximum items per run',
    'type' => CRM_Utils_Type::T_INT,
    'api.default' => 200,
  ];
}

function civicrm_api3_job_amalfi_webhook_send($params) {
  $settings = Settings::current();
  if (!$settings['ready']) {
    return civicrm_api3_create_success(['skipped' => 'not configured or switched off'], $params, 'Job', 'amalfi_webhook_send');
  }
  $lock = Civi::lockManager()->acquire('worker.amalfiwebhook.send');
  if (!$lock->isAcquired()) {
    return civicrm_api3_create_success(['skipped' => 'another run is in progress'], $params, 'Job', 'amalfi_webhook_send');
  }
  try {
    $stats = Settings::sender()->run((int) ($params['limit'] ?? 200), 50);
  }
  finally {
    $lock->release();
  }
  return civicrm_api3_create_success($stats, $params, 'Job', 'amalfi_webhook_send');
}
