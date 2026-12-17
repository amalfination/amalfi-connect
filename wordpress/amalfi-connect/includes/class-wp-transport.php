<?php
/**
 * wp_remote_request transport. TLS verification on, no redirects followed, https only.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || exit;

final class Wp_Transport implements Http_TransportInterface {

	public function request( string $method, string $url, array $headers, string $body ): array {
		if ( 'https://' !== substr( $url, 0, 8 ) ) {
			return array( 'status' => 0, 'body' => '', 'retry_after' => null );
		}
		$res = wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'headers'     => $headers,
				'body'        => '' === $body ? null : $body,
				'timeout'     => 15,
				'redirection' => 0,
				'sslverify'   => true,
			)
		);
		if ( is_wp_error( $res ) ) {
			return array( 'status' => 0, 'body' => '', 'retry_after' => null );
		}
		$ra = wp_remote_retrieve_header( $res, 'retry-after' );
		return array(
			'status'      => (int) wp_remote_retrieve_response_code( $res ),
			'body'        => (string) wp_remote_retrieve_body( $res ),
			'retry_after' => is_numeric( $ra ) ? (int) $ra : null,
		);
	}
}
