<?php

namespace Civi\AmalfiWebhook\Tests;

use Civi\AmalfiWebhook\Payload;
use Civi\AmalfiWebhook\Sender;
use PHPUnit\Framework\TestCase;

class SenderTest extends TestCase {

  const SECRET = 'unit-test-secret-0123456789abcdef0123';
  const NOW = 1796860800;

  private $outbox;
  private $rows;
  private $transport;
  private $log = [];

  protected function setUp(): void {
    $this->outbox = new FakeOutbox();
    $this->rows = new FakeRows();
    $this->transport = new FakeTransport();
    $this->log = [];
  }

  private function sender(array $entities = ['Individual', 'Email', 'EntityTag', 'Tag'], ?callable $clock = NULL): Sender {
    return new Sender($this->outbox, $this->rows, $this->transport, [
      'url' => 'https://receiver.example/hook',
      'secret' => self::SECRET,
      'site' => 'https://crm.example.org',
      'entities' => $entities,
    ], $clock ?? function () {
      return self::NOW;
    }, function ($level, $message) {
      $this->log[] = "$level $message";
    });
  }

  public function testAnUpdateSendsTheRowAsItIsNowSignedAndRemovesTheItem(): void {
    $this->rows->rows['Individual/7'] = ['id' => 7, 'contact_type' => 'Individual', 'first_name' => 'Ada'];
    $this->outbox->add(['id' => 1, 'entity' => 'Individual', 'entity_key' => '7', 'entity_id' => 7, 'action' => 'update', 'event_id' => 'ev-1', 'occurred_at' => self::NOW - 5]);

    $stats = $this->sender()->run();

    $this->assertSame(1, $stats['sent']);
    $this->assertSame([], $this->outbox->items);
    $req = $this->transport->requests[0];
    $this->assertSame('https://receiver.example/hook', $req['url']);
    $this->assertSame(hash_hmac('sha256', $req['body'], self::SECRET), $req['headers']['X-CIB-Signature']);
    $body = json_decode($req['body'], TRUE);
    $this->assertSame(['entity' => 'Individual', 'action' => 'update', 'id' => 7,
      'data' => ['id' => 7, 'contact_type' => 'Individual', 'first_name' => 'Ada'], 'event_id' => 'ev-1',
      'occurred_at' => Payload::isoUtc(self::NOW - 5), 'sent_at' => Payload::isoUtc(self::NOW), 'schema' => 1,
      'site' => 'https://crm.example.org'], $body);
  }

  public function testADeleteSendsTheLastKnownRowWithoutReadingAgain(): void {
    $this->outbox->add(['id' => 1, 'entity' => 'Individual', 'entity_key' => '7', 'entity_id' => 7, 'action' => 'delete', 'event_id' => 'e',
      'last_known' => ['id' => 7, 'contact_type' => 'Individual', 'first_name' => 'Ada', 'not_selected' => 'x']]);
    $this->sender()->run();
    $this->assertSame(0, $this->rows->fetches);
    $body = json_decode($this->transport->requests[0]['body'], TRUE);
    $this->assertSame('delete', $body['action']);
    $this->assertSame(['id' => 7, 'contact_type' => 'Individual', 'first_name' => 'Ada'], $body['data']);
  }

  public function testABulkTagRemovalSendsOneMessagePerContact(): void {
    foreach ([11, 12] as $i => $contact) {
      $this->rows->contactTypes[$contact] = 'Individual';
      $this->outbox->add(['id' => $i + 1, 'entity' => 'EntityTag', 'entity_key' => "$contact:5", 'action' => 'delete', 'event_id' => "e$i",
        'last_known' => ['entity_table' => 'civicrm_contact', 'entity_id' => $contact, 'tag_id' => 5]]);
    }
    $this->sender()->run();
    $this->assertCount(2, $this->transport->requests);
    $second = json_decode($this->transport->requests[1]['body'], TRUE);
    $this->assertSame(['entity_table' => 'civicrm_contact', 'entity_id' => 12, 'tag_id' => 5], $second['data']);
    $this->assertNull($second['id']);
  }

  public function testRowsAboutOrganizationsAreNeverSent(): void {
    $this->rows->contactTypes[30] = 'Organization';
    $this->rows->rows['Email/9'] = ['id' => 9, 'contact_id' => 30, 'email' => 'info@org.example'];
    $this->outbox->add(['id' => 1, 'entity' => 'Email', 'entity_key' => '9', 'entity_id' => 9, 'action' => 'update', 'event_id' => 'e']);
    $stats = $this->sender()->run();
    $this->assertSame(1, $stats['skipped']);
    $this->assertSame([], $this->transport->requests);
    $this->assertSame([], $this->outbox->items);
    $this->assertStringNotContainsString('info@org.example', implode("\n", $this->log));
  }

  public function testAVanishedRowIsDroppedNotSentAsADelete(): void {
    $this->outbox->add(['id' => 1, 'entity' => 'Individual', 'entity_key' => '8', 'entity_id' => 8, 'action' => 'update', 'event_id' => 'e']);
    $stats = $this->sender()->run();
    $this->assertSame(1, $stats['skipped']);
    $this->assertSame([], $this->transport->requests);
  }

  public function testAnEntitySwitchedOffSinceQueueingIsDropped(): void {
    $this->rows->rows['Event/2'] = ['id' => 2];
    $this->outbox->add(['id' => 1, 'entity' => 'Event', 'entity_key' => '2', 'entity_id' => 2, 'action' => 'update', 'event_id' => 'e']);
    $this->assertSame(1, $this->sender(['Individual'])->run()['skipped']);
    $this->assertSame([], $this->transport->requests);
  }

  public function testA503IsRescheduledAndA401Fails(): void {
    $this->rows->rows['Tag/1'] = ['id' => 1, 'name' => 'a'];
    $this->rows->rows['Tag/2'] = ['id' => 2, 'name' => 'b'];
    $this->outbox->add(['id' => 1, 'entity' => 'Tag', 'entity_key' => '1', 'entity_id' => 1, 'action' => 'update', 'event_id' => 'a']);
    $this->outbox->add(['id' => 2, 'entity' => 'Tag', 'entity_key' => '2', 'entity_id' => 2, 'action' => 'update', 'event_id' => 'b']);
    $this->transport->responses = [
      ['status' => 503, 'retry_after' => NULL, 'error' => NULL],
      ['status' => 401, 'retry_after' => NULL, 'error' => NULL],
    ];
    $stats = $this->sender()->run();
    $this->assertSame(['sent' => 0, 'retry' => 1, 'failed' => 1, 'skipped' => 0, 'stopped_early' => FALSE], $stats);
    $this->assertSame('pending', $this->outbox->items[1]['status']);
    $this->assertSame(1, $this->outbox->items[1]['attempts']);
    $this->assertSame(self::NOW + 60, $this->outbox->items[1]['next_attempt_at']);
    $this->assertSame('failed', $this->outbox->items[2]['status']);
    $this->assertSame(401, $this->outbox->items[2]['last_status']);
  }

  public function testANetworkErrorRecordsTheErrorClassOnly(): void {
    $this->rows->rows['Tag/1'] = ['id' => 1];
    $this->outbox->add(['id' => 1, 'entity' => 'Tag', 'entity_key' => '1', 'entity_id' => 1, 'action' => 'update', 'event_id' => 'a']);
    $this->transport->responses = [['status' => NULL, 'retry_after' => NULL, 'error' => 'ConnectException']];
    $this->sender()->run();
    $this->assertSame('no response: ConnectException', $this->outbox->items[1]['last_error']);
  }

  public function testARunStopsAfterThreeUndeliverableItemsInARow(): void {
    for ($i = 1; $i <= 6; $i++) {
      $this->rows->rows["Tag/$i"] = ['id' => $i];
      $this->outbox->add(['id' => $i, 'entity' => 'Tag', 'entity_key' => (string) $i, 'entity_id' => $i, 'action' => 'update', 'event_id' => "e$i"]);
    }
    $this->transport->responses = array_fill(0, 6, ['status' => NULL, 'retry_after' => NULL, 'error' => 'ConnectException']);
    $stats = $this->sender()->run();
    $this->assertTrue($stats['stopped_early']);
    $this->assertCount(3, $this->transport->requests);
  }

  public function testAnItemChangedWhileSendingIsNotRemoved(): void {
    $this->rows->rows['Tag/1'] = ['id' => 1];
    $this->outbox->add(['id' => 1, 'entity' => 'Tag', 'entity_key' => '1', 'entity_id' => 1, 'action' => 'update', 'event_id' => 'old']);
    $item = $this->outbox->due(self::NOW, 1)[0];
    // A new change collapses into the item (new event_id) while the old version is in flight.
    $this->outbox->items[1]['event_id'] = 'new';
    $this->assertSame('sent', $this->sender()->sendOne($item));
    $this->assertArrayHasKey(1, $this->outbox->items, 'the newer change must still be queued');
  }

  public function testALateItemIsSentWithSentAtStampedAtSendTime(): void {
    $this->rows->rows['Tag/1'] = ['id' => 1];
    $this->outbox->add(['id' => 1, 'entity' => 'Tag', 'entity_key' => '1', 'entity_id' => 1, 'action' => 'update', 'event_id' => 'e',
      'occurred_at' => self::NOW - 30 * 3600, 'queued_at' => self::NOW - 30 * 3600]);
    $this->assertSame(1, $this->sender()->run()['sent']);
    $body = json_decode($this->transport->requests[0]['body'], TRUE);
    $this->assertSame(Payload::isoUtc(self::NOW), $body['sent_at']);
    $this->assertSame(Payload::isoUtc(self::NOW - 30 * 3600), $body['occurred_at']);
  }

  public function testTheFirstFailureAfterLongCronDowntimeIsRetried(): void {
    $this->rows->rows['Tag/1'] = ['id' => 1];
    $this->outbox->add(['id' => 1, 'entity' => 'Tag', 'entity_key' => '1', 'entity_id' => 1, 'action' => 'update', 'event_id' => 'e',
      'queued_at' => self::NOW - 30 * 3600]);
    $this->transport->responses = [['status' => 503, 'retry_after' => NULL, 'error' => NULL]];
    $this->sender()->run();
    $this->assertSame('pending', $this->outbox->items[1]['status']);
    $this->assertSame(self::NOW, $this->outbox->items[1]['first_failed_at']);
  }

  public function testTheTopLevelIdIsTheRowSentNotAStaleQueuedId(): void {
    // Review on civicrm-stage #2: untag then re-tag in bulk before a send leaves the item holding
    // the deleted row's id; the row sent is the new one.
    $this->rows->contactTypes[12] = 'Individual';
    $this->rows->rows['EntityTag/12:5'] = ['id' => 301, 'entity_table' => 'civicrm_contact', 'entity_id' => 12, 'tag_id' => 5];
    $this->outbox->add(['id' => 1, 'entity' => 'EntityTag', 'entity_key' => '12:5', 'entity_id' => 300, 'action' => 'create', 'event_id' => 'e']);
    $this->sender()->run();
    $body = json_decode($this->transport->requests[0]['body'], TRUE);
    $this->assertSame(301, $body['id']);
    $this->assertSame($body['id'], $body['data']['id']);
  }

  public function testItGivesUpAfter24Hours(): void {
    $this->rows->rows['Tag/1'] = ['id' => 1];
    $this->outbox->add(['id' => 1, 'entity' => 'Tag', 'entity_key' => '1', 'entity_id' => 1, 'action' => 'update', 'event_id' => 'e',
      'first_failed_at' => self::NOW - 86400 + 30, 'attempts' => 28]);
    $this->transport->responses = [['status' => 500, 'retry_after' => NULL, 'error' => NULL]];
    $this->sender()->run();
    $this->assertSame('failed', $this->outbox->items[1]['status']);
    $this->assertSame('gave up after 24 hours', $this->outbox->items[1]['last_error']);
  }

  public function testLogsCarryNoRowData(): void {
    $this->rows->rows['Individual/7'] = ['id' => 7, 'first_name' => 'Ada', 'email_primary.email' => 'ada@example.org'];
    $this->outbox->add(['id' => 1, 'entity' => 'Individual', 'entity_key' => '7', 'entity_id' => 7, 'action' => 'update', 'event_id' => 'e']);
    $this->transport->responses = [['status' => 500, 'retry_after' => NULL, 'error' => NULL]];
    $this->sender()->run();
    $log = implode("\n", $this->log);
    $this->assertStringContainsString('Individual 7', $log);
    $this->assertStringNotContainsString('Ada', $log);
    $this->assertStringNotContainsString('ada@example.org', $log);
    $this->assertStringNotContainsString(self::SECRET, $log);
  }

}
