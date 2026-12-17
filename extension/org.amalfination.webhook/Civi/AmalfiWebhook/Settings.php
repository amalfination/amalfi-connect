<?php

namespace Civi\AmalfiWebhook;

use Civi;

/**
 * The extension's settings, as the hooks and the job use them.
 *
 * One destination (v1): a target URL and a shared secret. The secret is stored encrypted with
 * CiviCRM's credential key (`crypto.token`, tag CRED, as core does for the SMTP password); with
 * no CIVICRM_CRED_KEYS configured CiviCRM stores it as plain text. It is never logged and never
 * shown back on any screen.
 */
class Settings {

  const ENABLED = 'amalfiwebhook_enabled';
  const URL = 'amalfiwebhook_url';
  const SECRET = 'amalfiwebhook_secret';
  const ENTITIES = 'amalfiwebhook_entities';

  const VOLUNTEER_EXTENSION = 'org.civicrm.volunteer';

  /** Settings as used at runtime, read once per request. */
  public static function current(): array {
    if (!isset(Civi::$statics[__CLASS__]['current'])) {
      Civi::$statics[__CLASS__]['current'] = self::load();
    }
    return Civi::$statics[__CLASS__]['current'];
  }

  /** Forget the cached copy (after saving the settings form). */
  public static function flush(): void {
    unset(Civi::$statics[__CLASS__]);
  }

  /** Whether changes to $entity are being captured now. */
  public static function capturing(string $entity): bool {
    $s = self::current();
    return $s['ready'] && in_array($entity, $s['entities'], TRUE);
  }

  public static function saveSecret(string $plain): void {
    Civi::settings()->set(self::SECRET, Civi::service('crypto.token')->encrypt($plain, 'CRED'));
    self::flush();
  }

  public static function civiVolunteerInstalled(): bool {
    try {
      return \CRM_Extension_System::singleton()->getManager()->getStatus(self::VOLUNTEER_EXTENSION) === \CRM_Extension_Manager::STATUS_INSTALLED;
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }

  /** The secret in clear, for signing only. '' if unset or unreadable. */
  public static function secret(): string {
    $stored = (string) Civi::settings()->get(self::SECRET);
    if ($stored === '') {
      return '';
    }
    try {
      return (string) Civi::service('crypto.token')->decrypt($stored, '*');
    }
    catch (\Throwable $e) {
      // Wrong or missing CRED key. Nothing is sent until the secret is entered again.
      return '';
    }
  }

  private static function load(): array {
    $settings = Civi::settings();
    $url = trim((string) $settings->get(self::URL));
    $chosen = $settings->get(self::ENTITIES);
    if (!is_array($chosen)) {
      $chosen = Entities::DEFAULT_ON;
    }
    $available = self::civiVolunteerInstalled() ? Entities::all() : array_diff(Entities::all(), Entities::NEEDS_CIVIVOLUNTEER);
    $secret = self::secret();
    return [
      'enabled' => (bool) $settings->get(self::ENABLED),
      'url' => $url,
      'secret' => $secret,
      'entities' => array_values(array_intersect($chosen, $available)),
      'ready' => (bool) $settings->get(self::ENABLED) && Config::urlProblem($url) === NULL && $secret !== '',
    ];
  }

  /**
   * The site's environment setting when it is not Production, else NULL.
   *
   * Outside Production CiviCRM runs no scheduled job unless the job's parameters include
   * runInNonProductionEnvironment=1 (CRM_Core_BAO_Setting::isAPIJobAllowedToRun), so the queue is
   * not sent by cron. That is kept as the default on purpose: a staging copy of a live CRM must not
   * send to a real campaign. Changes are still queued; AmalfiWebhook.run sends them by hand.
   */
  public static function nonProductionEnvironment(): ?string {
    try {
      $environment = \CRM_Core_Config::environment(NULL, TRUE);
      return $environment === 'Production' ? NULL : (string) $environment;
    }
    catch (\Throwable $e) {
      return NULL;
    }
  }

  /** This site's address, sent as `site`. */
  public static function site(): ?string {
    try {
      return rtrim(Civi::paths()->getUrl('[cms.root]/.', 'absolute'), '/.') ?: NULL;
    }
    catch (\Throwable $e) {
      return NULL;
    }
  }

  public static function version(): string {
    try {
      return (string) \CRM_Extension_System::singleton()->getMapper()->keyToInfo('org.amalfination.webhook')->version;
    }
    catch (\Throwable $e) {
      return '1.0.0';
    }
  }

  /** A Sender for the current settings. */
  public static function sender(): Sender {
    $s = self::current();
    return new Sender(new Outbox(), new ApiRowSource(), new GuzzleTransport(), [
      'url' => $s['url'],
      'secret' => $s['secret'],
      'site' => self::site(),
      'entities' => $s['entities'],
      'version' => self::version(),
    ], NULL, function (string $level, string $message) {
      Civi::log('amalfiwebhook')->log($level, 'amalfiwebhook: ' . $message);
    });
  }

}
