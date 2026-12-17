<?php

/**
 * Bootstrap for the pure unit tests: autoload Civi\AmalfiWebhook\* from this extension only.
 * The classes under test make no CiviCRM calls; the ones that do (Outbox, ApiRowSource,
 * Capture, Settings, GuzzleTransport) are exercised by tests/e2e against a real CiviCRM.
 */

spl_autoload_register(function (string $class): void {
  $prefix = 'Civi\\AmalfiWebhook\\';
  if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
    return;
  }
  $file = dirname(__DIR__, 2) . '/Civi/AmalfiWebhook/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
  if (is_file($file)) {
    require_once $file;
  }
});

require_once __DIR__ . '/Civi/AmalfiWebhook/Fakes.php';
