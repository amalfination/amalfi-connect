<?php

namespace Civi\AmalfiWebhook;

/**
 * What to do after one delivery attempt (strategy section 5, "Retry"). Pure.
 *
 * - 2xx: sent, however late. `data` is read and `sent_at` stamped at send time, so a late message
 *   carries the row as it is now and the receiver's 10-minute `sent_at` window does not refuse it.
 *   Dropping it instead would lose the change.
 * - Network error, timeout, 5xx or 429: try again after 1, 2, 4, 8, 16, 32, then every 60
 *   minutes; a 429 or 503 Retry-After (seconds) is honoured up to 60 minutes.
 * - Any other 4xx (bad signature, unknown division, unsupported schema), and 3xx (redirects
 *   are never followed, so a redirect means a wrong URL): failed at once, never retried.
 * - Still not delivered 24 hours after its FIRST FAILED attempt: failed. The clock starts at a
 *   failure, not at queueing, so a message delayed by cron downtime gets its full 24 hours of
 *   retries rather than failing at its first error.
 */
final class RetryPolicy {

  const GIVE_UP_AFTER = 86400;
  const FIRST_DELAY = 60;
  const MAX_DELAY = 3600;

  /** Seconds to wait after the $attempt-th failed attempt (1-based). */
  public static function delay(int $attempt): int {
    $attempt = max(1, $attempt);
    if ($attempt > 7) {
      return self::MAX_DELAY;
    }
    return min(self::MAX_DELAY, self::FIRST_DELAY * (2 ** ($attempt - 1)));
  }

  /**
   * 'sent', 'retry' or 'fail' for one response. $status NULL means no response at all.
   */
  public static function classify(?int $status): string {
    if ($status === NULL) {
      return 'retry';
    }
    if ($status >= 200 && $status < 300) {
      return 'sent';
    }
    if ($status === 429 || $status >= 500) {
      return 'retry';
    }
    if ($status >= 300 && $status < 500) {
      return 'fail';
    }
    return 'retry';
  }

  /**
   * The outcome of an attempt.
   *
   * @param int $attempts attempts made so far, including this one
   * @param int|null $firstFailedAt epoch seconds of the item's first failed attempt; NULL if this
   *   attempt is the first to fail (the 24 hours start now)
   * @param int $now epoch seconds
   * @param int|null $status HTTP status, NULL if no response
   * @param int|null $retryAfter seconds from a Retry-After header, if any
   * @return array ['outcome' => 'sent'|'retry'|'failed', 'next_attempt_at' => ?int, 'reason' => string]
   */
  public static function decide(int $attempts, ?int $firstFailedAt, int $now, ?int $status, ?int $retryAfter = NULL): array {
    $class = self::classify($status);
    if ($class === 'sent') {
      return ['outcome' => 'sent', 'next_attempt_at' => NULL, 'reason' => 'HTTP ' . $status];
    }
    if ($class === 'fail') {
      return ['outcome' => 'failed', 'next_attempt_at' => NULL, 'reason' => 'HTTP ' . $status . ', not retried'];
    }
    $delay = self::delay($attempts);
    if ($retryAfter !== NULL && $retryAfter > 0 && ($status === 429 || $status === 503)) {
      $delay = max($delay, min($retryAfter, self::MAX_DELAY));
    }
    $next = $now + $delay;
    if ($next > ($firstFailedAt ?? $now) + self::GIVE_UP_AFTER) {
      return ['outcome' => 'failed', 'next_attempt_at' => NULL, 'reason' => 'gave up after 24 hours'];
    }
    return ['outcome' => 'retry', 'next_attempt_at' => $next, 'reason' => $status === NULL ? 'no response' : 'HTTP ' . $status];
  }

}
