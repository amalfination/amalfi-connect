<?php

/**
 * The scheduled job that sends the queue. "Always" = on every cron run; run cron every minute.
 */

use CRM_Amalfiwebhook_ExtensionUtil as E;

return [
  [
    'name' => 'Job_AmalfiWebhookSend',
    'entity' => 'Job',
    'cleanup' => 'always',
    'update' => 'unmodified',
    'params' => [
      'version' => 3,
      'name' => E::ts('Send Amalfination webhook queue'),
      'description' => E::ts('Sends queued CiviCRM changes to the configured webhook, with retry and backoff.'),
      'run_frequency' => 'Always',
      'api_entity' => 'Job',
      'api_action' => 'amalfi_webhook_send',
      'parameters' => '',
      'is_active' => 1,
    ],
  ],
];
