<?php

/**
 * Settings for org.amalfination.webhook. Edited on Administer > System Settings > Amalfination
 * Webhook (civicrm/admin/amalfiwebhook), not on a generic settings page: that page would print the
 * stored secret back into the form.
 */

use CRM_Amalfiwebhook_ExtensionUtil as E;

return [
  'amalfiwebhook_enabled' => [
    'name' => 'amalfiwebhook_enabled',
    'type' => 'Boolean',
    'html_type' => 'checkbox',
    'default' => FALSE,
    'is_domain' => 1,
    'is_contact' => 0,
    'title' => E::ts('Send changes to the webhook'),
    'description' => E::ts('Nothing is queued or sent while this is off.'),
  ],
  'amalfiwebhook_url' => [
    'name' => 'amalfiwebhook_url',
    'type' => 'String',
    'html_type' => 'text',
    'default' => '',
    'is_domain' => 1,
    'is_contact' => 0,
    'title' => E::ts('Webhook target URL'),
    'description' => E::ts('https only (http is accepted for localhost).'),
  ],
  'amalfiwebhook_secret' => [
    'name' => 'amalfiwebhook_secret',
    'type' => 'String',
    'html_type' => 'password',
    'default' => '',
    'is_domain' => 1,
    'is_contact' => 0,
    'title' => E::ts('Webhook shared secret'),
    'description' => E::ts('Stored encrypted with the site credential key; never displayed.'),
  ],
  'amalfiwebhook_entities' => [
    'name' => 'amalfiwebhook_entities',
    'type' => 'Array',
    'html_type' => 'checkboxes',
    'default' => \Civi\AmalfiWebhook\Entities::DEFAULT_ON,
    'is_domain' => 1,
    'is_contact' => 0,
    'title' => E::ts('Entities to send'),
    'description' => E::ts('Activity and Relationship are off by default. VolunteerProject and VolunteerNeed are sent only when CiviVolunteer is installed.'),
  ],
];
