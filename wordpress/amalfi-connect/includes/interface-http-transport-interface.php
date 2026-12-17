<?php
/**
 * HTTP seam so the connect state machine is testable without WordPress.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

interface Http_TransportInterface {

	/**
	 * @param array<string,string> $headers
	 * @return array{status:int,body:string,retry_after:?int} status 0 when no answer.
	 */
	public function request( string $method, string $url, array $headers, string $body ): array;
}
