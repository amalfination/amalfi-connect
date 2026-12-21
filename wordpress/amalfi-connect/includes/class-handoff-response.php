<?php
/**
 * What Handoff_Handler answers: a status, headers and an HTML body (already escaped). The body of
 * a 200 holds a hand-off token, so it is sent once and never stored or logged. Built by cyan.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Handoff_Response {

	public int $status;
	/** @var array<string,string> */
	public array $headers;
	public string $body;

	/** @param array<string,string> $headers */
	public function __construct( int $status, array $headers, string $body ) {
		$this->status  = $status;
		$this->headers = $headers;
		$this->body    = $body;
	}

	/** Keep the token out of var_dump and print_r. */
	public function __debugInfo(): array {
		return array( 'status' => $this->status );
	}
}
