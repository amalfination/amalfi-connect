<?php

namespace Civi\AmalfiWebhook;

/**
 * Sends one request. CiviCRM implementation: GuzzleTransport; tests use a fake.
 */
interface TransportInterface {

  /**
   * POST $body. Never follows redirects, never throws.
   *
   * @return array ['status' => ?int (NULL: no response), 'retry_after' => ?int seconds,
   *   'error' => ?string (no URL, no body)]
   */
  public function post(string $url, string $body, array $headers): array;

}
