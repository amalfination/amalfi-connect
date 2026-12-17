<?php

namespace Civi\AmalfiWebhook\Tests;

use Civi\AmalfiWebhook\Config;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase {

  public function testHttpsIsRequiredExceptOnLoopback(): void {
    $this->assertNull(Config::urlProblem('https://amalfination.com/api/v1/webhooks/civicrm/cib/div'));
    $this->assertNull(Config::urlProblem('http://localhost:8099/hook'));
    $this->assertNull(Config::urlProblem('http://127.0.0.1/hook'));
    $this->assertNull(Config::urlProblem('http://[::1]:80/hook'));
    $this->assertNotNull(Config::urlProblem('http://amalfination.com/hook'));
    $this->assertNotNull(Config::urlProblem('http://localhost.evil.example/hook'));
    $this->assertNotNull(Config::urlProblem('ftp://amalfination.com/'));
    $this->assertNotNull(Config::urlProblem('amalfination.com/hook'));
    $this->assertNotNull(Config::urlProblem(''));
    $this->assertNotNull(Config::urlProblem('https://user:pw@amalfination.com/'));
    $this->assertNotNull(Config::urlProblem('https://amalfination.com/#x'));
  }

  public function testSecretRules(): void {
    $this->assertNotNull(Config::secretProblem('short'));
    $this->assertNotNull(Config::secretProblem(' ' . str_repeat('a', 40)));
    $this->assertNull(Config::secretProblem(str_repeat('a', 32)));
  }

  public function testTheSecretIsNeverDescribedByValue(): void {
    $secret = 'cross-check-secret-0123456789abcdef';
    $text = Config::describeSecret($secret);
    $this->assertSame('set (35 characters)', $text);
    $this->assertStringNotContainsString(substr($secret, -4), $text);
    $this->assertSame('not set', Config::describeSecret(''));
  }

}
