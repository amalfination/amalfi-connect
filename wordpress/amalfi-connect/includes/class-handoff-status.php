<?php
/**
 * Words for the status page about the hand-off. Pure. Built by cyan.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Handoff_Status {

	/** Warn beyond this many seconds; signed calls and hand-offs are refused beyond 60. */
	const CLOCK_WARN_SECONDS = 30;

	/**
	 * A warning when this server's clock is more than 30 seconds from Amalfi's, else ''.
	 *
	 * @param ?int $skew Amalfi's time minus this server's (seconds), or null when unknown.
	 */
	public static function clock_warning( ?int $skew ): string {
		if ( null === $skew || abs( $skew ) <= self::CLOCK_WARN_SECONDS ) {
			return '';
		}
		return sprintf(
			'This server\'s clock is %d seconds %s Amalfi\'s. Signed requests and one-click sign-in allow only 60 seconds, so they will start failing. Ask your host to synchronise the server clock (NTP).',
			abs( $skew ),
			$skew > 0 ? 'behind' : 'ahead of'
		);
	}
}
