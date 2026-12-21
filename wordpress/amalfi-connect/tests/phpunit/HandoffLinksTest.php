<?php
use AmalfiConnect\Handoff_Links;
use PHPUnit\Framework\TestCase;

/** Built by cyan. Drawing a link never mints a token. */
final class HandoffLinksTest extends TestCase {

	private const ITEMS = array(
		array( 'key' => 'doorknocking', 'label' => 'Door knocking', 'page' => 'doorknocking' ),
		array( 'key' => 'maps', 'label' => 'Maps', 'page' => 'maps' ),
	);

	/** A JWS: three base64url segments, the first a JSON header. */
	private function assertNoToken( string $s ): void {
		$this->assertDoesNotMatchRegularExpression( '/eyJ[A-Za-z0-9_-]*\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+/', $s );
		$this->assertStringNotContainsString( 'assertion', $s );
	}

	public function test_a_holders_links_go_to_the_click_handler_with_a_nonce_per_page(): void {
		$asked = array();
		$links = Handoff_Links::links(
			self::ITEMS,
			'https://amalfination.test',
			'wpc_x',
			'admin-post.php',
			true,
			function ( string $action ) use ( &$asked ) {
				$asked[] = $action;
				return 'nonce-for-' . $action;
			}
		);
		$this->assertSame( array( 'amalfi_handoff:doorknocking', 'amalfi_handoff:maps' ), $asked );
		$this->assertSame( 'admin-post.php?action=amalfi_handoff&amalfi_page=doorknocking&_wpnonce=nonce-for-amalfi_handoff%3Adoorknocking', $links[0]['href'] );
		$this->assertTrue( $links[0]['handoff'] );
		foreach ( $links as $l ) {
			$this->assertNoToken( $l['href'] );
		}
	}

	public function test_other_people_get_the_phase_1_link_and_no_nonce_is_made(): void {
		$links = Handoff_Links::links(
			self::ITEMS,
			'https://amalfination.test',
			'wpc_x',
			'admin-post.php',
			false,
			function () {
				$this->fail( 'no nonce for a Phase 1 link' );
			}
		);
		$this->assertSame( 'https://amalfination.test/wp/open?c=wpc_x&page=maps', $links[1]['href'] );
		$this->assertFalse( $links[1]['handoff'] );
	}

	/**
	 * Structural guard: the only code that can sign a hand-off is Connection_Manager::handoff_form,
	 * and the only caller is Plugin::handle_handoff (the click). Menu, toolbar, shortcode and the
	 * links page draw hrefs through Handoff_Links, which cannot reach the key.
	 */
	public function test_only_the_click_handler_mints(): void {
		$dir     = __DIR__ . '/../../includes/';
		$callers = array();
		foreach ( glob( $dir . '*.php' ) as $file ) {
			$src = (string) file_get_contents( $file );
			if ( preg_match_all( '/(?:->|::)handoff_form\(|Handoff_Assertion::token\(/', $src, $m, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $m[0] as $hit ) {
					$before = substr( $src, 0, $hit[1] );
					preg_match_all( '/function\s+([a-z_]+)\s*\(/', $before, $fn );
					$callers[] = basename( $file ) . ':' . end( $fn[1] );
				}
			}
		}
		sort( $callers );
		$this->assertSame( array( 'class-connection-manager.php:handoff_form', 'class-plugin.php:handle_handoff' ), $callers );
		$links = (string) file_get_contents( $dir . 'class-handoff-links.php' );
		foreach ( array( 'Jws::', 'Key_Store', 'Connection_Manager', 'manager()', 'sodium_' ) as $forbidden ) {
			$this->assertStringNotContainsString( $forbidden, $links );
		}
	}
}
