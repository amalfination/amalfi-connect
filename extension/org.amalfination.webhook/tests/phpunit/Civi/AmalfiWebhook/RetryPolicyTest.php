<?php

namespace Civi\AmalfiWebhook\Tests;

use Civi\AmalfiWebhook\RetryPolicy;
use PHPUnit\Framework\TestCase;

class RetryPolicyTest extends TestCase {

  public function testBackoffIsOneTwoFourMinutesUpToAnHour(): void {
    $minutes = array_map(function ($n) {
      return RetryPolicy::delay($n) / 60;
    }, range(1, 10));
    $this->assertSame([1, 2, 4, 8, 16, 32, 60, 60, 60, 60], $minutes);
  }

  public function testClassification(): void {
    $this->assertSame('sent', RetryPolicy::classify(200));
    $this->assertSame('sent', RetryPolicy::classify(204));
    $this->assertSame('retry', RetryPolicy::classify(NULL));
    $this->assertSame('retry', RetryPolicy::classify(429));
    $this->assertSame('retry', RetryPolicy::classify(500));
    $this->assertSame('retry', RetryPolicy::classify(503));
    foreach ([400, 401, 403, 404, 409, 410, 422] as $status) {
      $this->assertSame('fail', RetryPolicy::classify($status), (string) $status);
    }
    $this->assertSame('fail', RetryPolicy::classify(301));
    $this->assertSame('fail', RetryPolicy::classify(308));
  }

  public function testA500IsRetriedWithBackoff(): void {
    $d = RetryPolicy::decide(3, 1000, 2000, 500);
    $this->assertSame('retry', $d['outcome']);
    $this->assertSame(2000 + 240, $d['next_attempt_at']);
  }

  public function testA401IsNeverRetried(): void {
    $this->assertSame('failed', RetryPolicy::decide(1, 1000, 1000, 401)['outcome']);
    $this->assertSame('failed', RetryPolicy::decide(1, 1000, 1000, 422)['outcome']);
  }

  public function testRetryAfterIsHonouredUpToAnHour(): void {
    $this->assertSame(1000 + 600, RetryPolicy::decide(1, 1000, 1000, 429, 600)['next_attempt_at']);
    $this->assertSame(1000 + 3600, RetryPolicy::decide(1, 1000, 1000, 429, 99999)['next_attempt_at']);
    // Only for 429 and 503.
    $this->assertSame(1000 + 60, RetryPolicy::decide(1, 1000, 1000, 500, 600)['next_attempt_at']);
  }

  public function testTheFirstFailureStartsTheWindowHoweverLateItIs(): void {
    // Review on civicrm-stage #2: after 30 hours of cron downtime, the first failed attempt must
    // be retried, not failed at once. NULL = no earlier failed attempt: the window starts now.
    $d = RetryPolicy::decide(1, NULL, 30 * 3600, 503);
    $this->assertSame('retry', $d['outcome']);
    $this->assertSame(30 * 3600 + 60, $d['next_attempt_at']);
  }

  public function testASuccessIsSentHoweverLate(): void {
    // The payload is the row at send time, so a late delivery is still the current row.
    $this->assertSame('sent', RetryPolicy::decide(5, 0, 10 * 86400, 200)['outcome']);
  }

  public function testItGivesUpAfter24Hours(): void {
    $queued = 1000;
    $almost = $queued + 86400 - 3600;
    $this->assertSame('retry', RetryPolicy::decide(30, $queued, $almost, NULL)['outcome']);
    $late = $queued + 86400 - 1800;
    $d = RetryPolicy::decide(31, $queued, $late, NULL);
    $this->assertSame('failed', $d['outcome']);
    $this->assertSame('gave up after 24 hours', $d['reason']);
  }

  public function testTheScheduleSpansADay(): void {
    // Attempts every 1, 2, 4 ... 60 minutes from queueing: how many fit in 24 hours.
    $now = 0;
    $attempt = 0;
    while (TRUE) {
      $attempt++;
      $d = RetryPolicy::decide($attempt, 0, $now, 503);
      if ($d['outcome'] === 'failed') {
        break;
      }
      $now = $d['next_attempt_at'];
    }
    $this->assertGreaterThan(86400 - 3600, $now);
    $this->assertLessThanOrEqual(86400, $now);
    // 1+2+4+8+16+32 minutes, then hourly: the 29th failure is past the 24 hours.
    $this->assertSame(29, $attempt);
  }

}
