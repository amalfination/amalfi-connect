<?php
/**
 * Outcome of a call to Amalfi. `data` may carry a secret (the webhook secret): it lives only in
 * memory, is hidden from dumps, and is never stored in a WordPress option, logged or printed.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Connection_Result {

	public bool $ok;
	public string $message;
	/** @var array<string,mixed> */
	public array $data;

	public function __construct( bool $ok, string $message, array $data = array() ) {
		$this->ok      = $ok;
		$this->message = $message;
		$this->data    = $data;
	}

	/** Do not leak `data` through var_dump or print_r. */
	public function __debugInfo(): array {
		return array(
			'ok'      => $this->ok,
			'message' => $this->message,
		);
	}
}
