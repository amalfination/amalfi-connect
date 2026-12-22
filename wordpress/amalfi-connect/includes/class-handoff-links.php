<?php
/**
 * The hrefs for menu items, the admin-bar node and the shortcode. Pure. Built by cyan.
 *
 * Drawing a page NEVER mints a token: a hand-off link is only the site's address with the page key
 * and a nonce. The token is made when that link is followed (Handoff_Handler). This class has no
 * access to the key and cannot sign anything.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Handoff_Links {

	/**
	 * <home_url('/')>?amalfi_handoff=<page>&_wpnonce=<nonce for that page>: on the site's own
	 * address, so the hand-off page has the connected site's origin (never wp-admin's).
	 */
	public static function handoff_url( string $endpoint, string $page, string $nonce ): string {
		return $endpoint . ( false === strpos( $endpoint, '?' ) ? '?' : '&' ) . http_build_query(
			array(
				Handoff_Handler::PAGE_PARAM  => $page,
				Handoff_Handler::NONCE_PARAM => $nonce,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * @param array<int, array{key:string,label:string,page:string}> $items   Menu_Builder::items().
	 * @param bool                                                   $handoff The person holds amalfi_handoff: the link goes to the click
	 *                                                                        handler, which hands off, or falls back to the Phase 1 link
	 *                                                                        when Amalfi has the hand-off switched off. Otherwise the
	 *                                                                        Phase 1 link itself.
	 * @param callable(string):string                                $nonce   wp_create_nonce.
	 * @return array<int, array{label:string,page:string,href:string,handoff:bool}>
	 */
	public static function links( array $items, string $base_url, string $connection_id, string $endpoint, bool $handoff, callable $nonce ): array {
		$out = array();
		foreach ( $items as $item ) {
			$page  = (string) $item['page'];
			$out[] = array(
				'label'   => (string) $item['label'],
				'page'    => $page,
				'href'    => $handoff
					? self::handoff_url( $endpoint, $page, (string) $nonce( Handoff_Handler::nonce_action( $page ) ) )
					: Menu_Builder::open_url( $base_url, $connection_id, $page ),
				'handoff' => $handoff,
			);
		}
		return $out;
	}
}
