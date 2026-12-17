<?php
/**
 * Pure logic (no WordPress calls): turn the feature list Amalfi returns into menu items and links.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Menu_Builder {

	const PAGE_KEY = '/^[a-z0-9_-]{1,40}$/';

	/**
	 * Keep only well-formed entries from GET /api/v1/wp/features: {key, label, page}.
	 * Anything else is dropped, never trusted (a label is shown, so it is escaped on output).
	 *
	 * @param mixed $features
	 * @return array<int, array{key:string,label:string,page:string}>
	 */
	public static function clean_features( $features ): array {
		if ( ! is_array( $features ) ) {
			return array();
		}
		$out  = array();
		$seen = array();
		foreach ( $features as $f ) {
			if ( ! is_array( $f ) || ! isset( $f['key'], $f['label'], $f['page'] ) || ! is_string( $f['key'] ) || ! is_string( $f['label'] ) || ! is_string( $f['page'] ) ) {
				continue;
			}
			$label = trim( $f['label'] );
			if ( '' === $label || strlen( $label ) > 80 || 1 !== preg_match( self::PAGE_KEY, $f['page'] ) || 1 !== preg_match( self::PAGE_KEY, $f['key'] ) || isset( $seen[ $f['page'] ] ) ) {
				continue;
			}
			$seen[ $f['page'] ] = true;
			$out[]              = array(
				'key'   => $f['key'],
				'label' => $label,
				'page'  => $f['page'],
			);
		}
		return $out;
	}

	/**
	 * Menu items: none unless the connection is active and the features are known.
	 *
	 * @param mixed $features Result of clean_features, or null if unknown.
	 * @return array<int, array{key:string,label:string,page:string}>
	 */
	public static function items( string $status, ?array $features ): array {
		return ( 'active' === $status && null !== $features ) ? self::clean_features( $features ) : array();
	}

	/** Phase 1 link (design 9.5): {BASE}/wp/open?c=<connection_id>&page=<page key>. */
	public static function open_url( string $base_url, string $connection_id, string $page ): string {
		return rtrim( $base_url, '/' ) . '/wp/open?c=' . rawurlencode( $connection_id ) . '&page=' . rawurlencode( $page );
	}
}
