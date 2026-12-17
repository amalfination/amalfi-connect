<?php

namespace Civi\AmalfiWebhook;

/**
 * The message body and its signature. Pure.
 *
 * Shape (strategy section 5, Option C): Campaign In A Box's `{entity, action, id, data}` plus
 * optional keys a receiver that does not know them ignores:
 *
 *   {"entity":"Individual","action":"update","id":123,"data":{...},
 *    "event_id":"<uuid4>","occurred_at":"2026-11-10T03:21:00Z","sent_at":"2026-11-10T03:21:04Z",
 *    "schema":1,"site":"https://crm.example.org"}
 *
 * The signature is X-CIB-Signature: lower-case hex HMAC-SHA256 of the exact body bytes sent,
 * keyed with the shared secret. `sent_at` and `event_id` are inside the signed body, so a
 * receiver can refuse old or repeated messages without a new header.
 */
final class Payload {

  const SCHEMA = 1;
  const SIGNATURE_HEADER = 'X-CIB-Signature';

  /**
   * @param string $entity
   * @param string $action create|update|delete
   * @param int|null $id
   * @param array $data
   * @param string $eventId
   * @param int $occurredAt epoch seconds
   * @param int $sentAt epoch seconds
   * @param string|null $site
   * @return array
   */
  public static function build(string $entity, string $action, ?int $id, array $data, string $eventId, int $occurredAt, int $sentAt, ?string $site): array {
    $payload = [
      'entity' => $entity,
      'action' => $action,
      'id' => $id,
      // An empty PHP array would encode as [], and `data` must be an object.
      'data' => $data ?: new \stdClass(),
      'event_id' => $eventId,
      'occurred_at' => self::isoUtc($occurredAt),
      'sent_at' => self::isoUtc($sentAt),
      'schema' => self::SCHEMA,
    ];
    if ($site) {
      $payload['site'] = $site;
    }
    return $payload;
  }

  /** The body bytes: compact JSON, slashes and non-ASCII left as they are. */
  public static function encode(array $payload): string {
    return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
  }

  /** Lower-case hex HMAC-SHA256 of $body. */
  public static function sign(string $body, string $secret): string {
    return hash_hmac('sha256', $body, $secret);
  }

  /** @return array request headers for $body */
  public static function headers(string $body, string $secret, string $version = '1.0.0'): array {
    return [
      'Content-Type' => 'application/json',
      self::SIGNATURE_HEADER => self::sign($body, $secret),
      'User-Agent' => 'org.amalfination.webhook/' . $version,
    ];
  }

  public static function isoUtc(int $epoch): string {
    return gmdate('Y-m-d\TH:i:s\Z', $epoch);
  }

  /** A random (version 4) UUID. $bytes, 16 of them, only for tests. */
  public static function uuid4(?string $bytes = NULL): string {
    $b = $bytes ?? random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $hex = bin2hex($b);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
  }

}
