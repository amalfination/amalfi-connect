<?php

/**
 * A stand-in receiver for the end-to-end test, served by PHP's built-in server:
 *
 *   php -S 127.0.0.1:8099 stub_receiver.php
 *
 * Verifies X-CIB-Signature against the secret in $STUB_DIR/secret (hex HMAC-SHA256 of the raw
 * body, constant-time compare), appends one JSON line per request to $STUB_DIR/requests.jsonl,
 * and answers with the status in $STUB_DIR/status (default 200; 401 on a bad signature).
 * Test use only. $STUB_DIR defaults to /tmp/amalfiwebhook-stub.
 */

$dir = getenv('STUB_DIR') ?: '/tmp/amalfiwebhook-stub';
$body = file_get_contents('php://input');
$secret = trim((string) @file_get_contents("$dir/secret"));
$given = $_SERVER['HTTP_X_CIB_SIGNATURE'] ?? '';
$signatureOk = $secret !== '' && hash_equals(hash_hmac('sha256', $body, $secret), strtolower($given));

$status = (int) trim((string) @file_get_contents("$dir/status")) ?: 200;
if (!$signatureOk) {
  $status = 401;
}

file_put_contents("$dir/requests.jsonl", json_encode([
  'method' => $_SERVER['REQUEST_METHOD'],
  'path' => $_SERVER['REQUEST_URI'],
  'content_type' => $_SERVER['CONTENT_TYPE'] ?? '',
  'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
  'signature_ok' => $signatureOk,
  'answered' => $status,
  'body' => $body,
]) . "\n", FILE_APPEND | LOCK_EX);

http_response_code($status);
header('Content-Type: application/json');
echo json_encode(['received' => $signatureOk, 'processed' => $status < 300]);
