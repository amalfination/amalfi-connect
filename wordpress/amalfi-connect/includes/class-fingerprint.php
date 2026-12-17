<?php
/**
 * The six-word fingerprint of a public key (design 4.1): the first 6 bytes of SHA-256 of the raw
 * 32-byte key, each byte an index into the 256-word list. The plugin computes it itself and
 * refuses a server answer that differs, so what the admin reads out is what this site holds.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Fingerprint {

	/** @return string[] */
	public static function words(): array {
		static $words = null;
		if ( null === $words ) {
			$words = require __DIR__ . '/fingerprint-words.php';
		}
		return $words;
	}

	public static function of( string $public_key_raw ): string {
		$words  = self::words();
		$digest = hash( 'sha256', $public_key_raw, true );
		$out    = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$out[] = $words[ ord( $digest[ $i ] ) ];
		}
		return implode( ' ', $out );
	}

	/** Same comparison the server makes: lower case, any non-letters are word breaks. */
	public static function normalise( string $text ): string {
		return trim( (string) preg_replace( '/[^a-z]+/', ' ', strtolower( $text ) ) );
	}
}
