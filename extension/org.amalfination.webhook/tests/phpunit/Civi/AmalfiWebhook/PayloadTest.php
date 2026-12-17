<?php

namespace Civi\AmalfiWebhook\Tests;

use Civi\AmalfiWebhook\Payload;
use PHPUnit\Framework\TestCase;

class PayloadTest extends TestCase {

  public function testShapeAndKeyOrder(): void {
    $p = Payload::build('Individual', 'update', 123, ['id' => 123], 'e-1', 0, 4, 'https://crm.example.org');
    $this->assertSame(['entity', 'action', 'id', 'data', 'event_id', 'occurred_at', 'sent_at', 'schema', 'site'], array_keys($p));
    $this->assertSame(1, $p['schema']);
    $this->assertSame('1970-01-01T00:00:00Z', $p['occurred_at']);
    $this->assertSame('1970-01-01T00:00:04Z', $p['sent_at']);
  }

  public function testEmptyDataIsAnObject(): void {
    $body = Payload::encode(Payload::build('Tag', 'delete', 5, [], 'e', 0, 0, NULL));
    $this->assertStringContainsString('"data":{}', $body);
    $this->assertStringNotContainsString('"site"', $body);
  }

  public function testEncodingIsCompactAndKeepsUnicodeAndSlashes(): void {
    $body = Payload::encode(['a' => 'Zoë O\'Brien/Smith', 'b' => 1.0, 'c' => ['x', 'y']]);
    $this->assertSame('{"a":"Zoë O\'Brien/Smith","b":1.0,"c":["x","y"]}', $body);
  }

  public function testSignatureIsHexHmacSha256OfTheBody(): void {
    // RFC 4231 test case 2.
    $this->assertSame('5bdcc146bf60754e6a042426089575c75a003f089d2739839dec58b964ec3843',
      Payload::sign('what do ya want for nothing?', 'Jefe'));
    $headers = Payload::headers('{}', 'k');
    $this->assertSame(hash_hmac('sha256', '{}', 'k'), $headers['X-CIB-Signature']);
    $this->assertSame('application/json', $headers['Content-Type']);
  }

  public function testUuid4(): void {
    $this->assertSame('00000000-0000-4000-8000-000000000000', Payload::uuid4(str_repeat("\0", 16)));
    $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', Payload::uuid4());
    $this->assertNotSame(Payload::uuid4(), Payload::uuid4());
  }

}
