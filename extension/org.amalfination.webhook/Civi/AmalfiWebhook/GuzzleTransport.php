<?php

namespace Civi\AmalfiWebhook;

/**
 * POST with the Guzzle client CiviCRM ships. TLS certificates are verified, redirects are never
 * followed, and every call is bounded by a connect and a total timeout, so a slow destination
 * can hold up only the scheduled job, never a CiviCRM save.
 */
class GuzzleTransport implements TransportInterface {

  const CONNECT_TIMEOUT = 5;
  const TIMEOUT = 15;

  /** @var \GuzzleHttp\Client|null */
  private $client;

  public function __construct($client = NULL) {
    $this->client = $client;
  }

  public function post(string $url, string $body, array $headers): array {
    try {
      $client = $this->client ?? new \GuzzleHttp\Client();
      $response = $client->request('POST', $url, [
        'body' => $body,
        'headers' => $headers,
        'connect_timeout' => self::CONNECT_TIMEOUT,
        'timeout' => self::TIMEOUT,
        'allow_redirects' => FALSE,
        'http_errors' => FALSE,
        'verify' => TRUE,
      ]);
      $retryAfter = $response->getHeaderLine('Retry-After');
      return [
        'status' => $response->getStatusCode(),
        'retry_after' => ctype_digit($retryAfter) ? (int) $retryAfter : NULL,
        'error' => NULL,
      ];
    }
    catch (\Throwable $e) {
      // The exception's class only: its message repeats the URL and can quote the request.
      return ['status' => NULL, 'retry_after' => NULL, 'error' => (new \ReflectionClass($e))->getShortName()];
    }
  }

}
