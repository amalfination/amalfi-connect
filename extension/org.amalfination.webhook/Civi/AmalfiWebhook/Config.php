<?php

namespace Civi\AmalfiWebhook;

/**
 * Checks on the destination settings. Pure.
 */
final class Config {

  const MIN_SECRET_LENGTH = 32;

  const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

  /**
   * Why $url cannot be the destination, or NULL if it can.
   *
   * https only. http is allowed for a loopback host, for testing on one machine.
   * No user:password in the URL (it would be stored and shown as plain text).
   */
  public static function urlProblem(string $url): ?string {
    $url = trim($url);
    if ($url === '') {
      return 'The target URL is empty.';
    }
    $parts = parse_url($url);
    if ($parts === FALSE || empty($parts['scheme']) || empty($parts['host'])) {
      return 'The target URL is not a valid absolute URL.';
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
      return 'The target URL must not contain a user name or password.';
    }
    if (isset($parts['fragment'])) {
      return 'The target URL must not contain a #fragment.';
    }
    $scheme = strtolower($parts['scheme']);
    $host = strtolower($parts['host']);
    if ($scheme === 'https') {
      return NULL;
    }
    if ($scheme === 'http' && in_array($host, self::LOOPBACK_HOSTS, TRUE)) {
      return NULL;
    }
    return 'The target URL must start with https:// (http:// is accepted only for localhost).';
  }

  /** Why $secret cannot be used, or NULL if it can. */
  public static function secretProblem(string $secret): ?string {
    if (strlen($secret) < self::MIN_SECRET_LENGTH) {
      return 'The secret must be at least ' . self::MIN_SECRET_LENGTH . ' characters.';
    }
    if (trim($secret) !== $secret) {
      return 'The secret must not start or end with spaces.';
    }
    return NULL;
  }

  /** How a screen may describe the stored secret: never its value. */
  public static function describeSecret(?string $secret): string {
    if ($secret === NULL || $secret === '') {
      return 'not set';
    }
    return 'set (' . strlen($secret) . ' characters)';
  }

}
