<?php

namespace Civi\AmalfiWebhook\Tests;

use Civi\AmalfiWebhook\Collapse;
use PHPUnit\Framework\TestCase;

class CollapseTest extends TestCase {

  public function testActions(): void {
    $this->assertSame('create', Collapse::action(NULL, 'create'));
    $this->assertSame('update', Collapse::action(NULL, 'update'));
    $this->assertSame('create', Collapse::action('create', 'update'));
    $this->assertSame('update', Collapse::action('update', 'update'));
    $this->assertSame('delete', Collapse::action('create', 'delete'));
    $this->assertSame('delete', Collapse::action('update', 'delete'));
    $this->assertSame('create', Collapse::action('delete', 'create'));
    $this->assertSame('update', Collapse::action('delete', 'update'));
  }

  public function testASecondChangeBecomesOneNewMessage(): void {
    $pending = ['action' => 'create', 'entity_id' => 5, 'occurred_at' => 100, 'attempts' => 4, 'event_id' => 'old',
      'status' => 'pending', 'last_known' => NULL];
    $item = Collapse::merge($pending, ['action' => 'update', 'id' => 5, 'occurred_at' => 200], 300, 'new');
    $this->assertSame('create', $item['action']);
    $this->assertSame('new', $item['event_id']);
    $this->assertSame(200, $item['occurred_at']);
    $this->assertSame(0, $item['attempts']);
    $this->assertSame(300, $item['queued_at']);
    $this->assertSame(300, $item['next_attempt_at']);
    $this->assertSame('pending', $item['status']);
  }

  public function testOccurredAtNeverGoesBackwards(): void {
    $item = Collapse::merge(['action' => 'update', 'occurred_at' => 500], ['action' => 'update', 'id' => 1, 'occurred_at' => 400], 600, 'e');
    $this->assertSame(500, $item['occurred_at']);
  }

  public function testADeleteKeepsTheRowCapturedBeforeIt(): void {
    $item = Collapse::merge(['action' => 'update', 'occurred_at' => 1], ['action' => 'delete', 'id' => 1, 'occurred_at' => 2, 'last_known' => ['id' => 1, 'first_name' => 'A']], 3, 'e');
    $this->assertSame('delete', $item['action']);
    $this->assertSame(['id' => 1, 'first_name' => 'A'], $item['last_known']);
  }

  public function testARowAddedBackDropsTheDeletedCopy(): void {
    $item = Collapse::merge(['action' => 'delete', 'occurred_at' => 1, 'last_known' => ['entity_id' => 3]], ['action' => 'create', 'id' => NULL, 'occurred_at' => 2], 3, 'e');
    $this->assertSame('create', $item['action']);
    $this->assertNull($item['last_known']);
  }

  public function testARowAddedBackDoesNotKeepTheDeletedRowsId(): void {
    $item = Collapse::merge(['action' => 'delete', 'entity_id' => 300, 'occurred_at' => 1], ['action' => 'create', 'id' => NULL, 'occurred_at' => 2], 3, 'e');
    $this->assertNull($item['entity_id']);
  }

  public function testANewChangeRestartsTheFailureWindow(): void {
    $item = Collapse::merge(['action' => 'update', 'occurred_at' => 1, 'first_failed_at' => 5], ['action' => 'update', 'id' => 1, 'occurred_at' => 2], 9, 'e');
    $this->assertNull($item['first_failed_at']);
  }

  public function testAFailedItemIsRevivedByANewChange(): void {
    $item = Collapse::merge(['action' => 'update', 'occurred_at' => 1, 'status' => 'failed', 'attempts' => 9], ['action' => 'update', 'id' => 1, 'occurred_at' => 2], 3, 'e');
    $this->assertSame('pending', $item['status']);
    $this->assertSame(0, $item['attempts']);
  }

}
