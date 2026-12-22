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
			'https://campaign.example.org/',
			true,
			function ( string $action ) use ( &$asked ) {
				$asked[] = $action;
				return 'nonce-for-' . $action;
			}
		);
		$this->assertSame( array( 'amalfi_handoff:doorknocking', 'amalfi_handoff:maps' ), $asked );
		$this->assertSame( 'https://campaign.example.org/?amalfi_handoff=doorknocking&_wpnonce=nonce-for-amalfi_handoff%3Adoorknocking', $links[0]['href'] );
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
			'https://campaign.example.org/',
			false,
			function () {
				$this->fail( 'no nonce for a Phase 1 link' );
			}
		);
		$this->assertSame( 'https://amalfination.test/wp/open?c=wpc_x&page=maps', $links[1]['href'] );
		$this->assertFalse( $links[1]['handoff'] );
	}

	/**
	 * The click is served from the site's own address (home_url), so the hand-off form's Origin is
	 * the connected site's even when wp-admin is on another host; never wp-admin/admin-post.php.
	 */
	public function test_the_click_link_is_on_the_sites_own_origin(): void {
		$this->assertSame( 'https://campaign.example.org/?amalfi_handoff=maps&_wpnonce=n', Handoff_Links::handoff_url( 'https://campaign.example.org/', 'maps', 'n' ) );
		$this->assertSame( 'https://net.example/campb/?lang=en&amalfi_handoff=maps&_wpnonce=n', Handoff_Links::handoff_url( 'https://net.example/campb/?lang=en', 'maps', 'n' ) );
		$plugin = (string) file_get_contents( __DIR__ . '/../../includes/class-plugin.php' );
		$this->assertStringContainsString( "return home_url( '/' );", $plugin, 'the endpoint is home_url' );
		$this->assertStringNotContainsString( "add_action( 'admin_post_' . Handoff_Handler::ACTION", $plugin, 'no wp-admin entry point' );
		$this->assertStringNotContainsString( "admin_post_nopriv_' . Handoff_Handler::ACTION", $plugin );
		$this->assertMatchesRegularExpression( "/add_action\\( 'init', array\\( \\\$this, 'maybe_handle_handoff' \\)/", $plugin );
	}

	/** The PHP code of a file without its comments. */
	private static function code_only( string $file ): string {
		$out = '';
		foreach ( token_get_all( (string) file_get_contents( $file ) ) as $t ) {
			if ( is_array( $t ) && in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$out .= is_array( $t ) ? $t[1] : $t;
		}
		return $out;
	}

	/** holding the capability is judged from the user's own data, never current_user_can(). */
	public function test_holding_is_never_current_user_can(): void {
		$dir = __DIR__ . '/../../includes/';
		$env = self::code_only( $dir . 'class-wp-handoff-environment.php' );
		$this->assertStringNotContainsString( 'current_user_can', $env );
		$this->assertStringContainsString( 'Handoff_Capability::grants(', $env );
		$plugin = (string) file_get_contents( $dir . 'class-plugin.php' );
		$this->assertStringNotContainsString( 'current_user_can( Handoff_Capability::CAP )', $plugin );
	}

	/** link labels come from Amalfi and WordPress prints menu titles as given. */
	public function test_menu_labels_are_escaped(): void {
		$plugin = (string) file_get_contents( __DIR__ . '/../../includes/class-plugin.php' );
		preg_match_all( "/(?:add_submenu_page\\(|\\\$submenu\\[)[^\n]*\\['label'\\][^\n]*/", $plugin, $m );
		$this->assertNotEmpty( $m[0] );
		foreach ( $m[0] as $line ) {
			$this->assertDoesNotMatchRegularExpression( "/(?<!esc_html\\( )\\\$(item|link)\\['label'\\]/", $line, $line );
		}
	}

	/** a holder's menu heading opens the links page (its own first item), not a hand-off. */
	public function test_the_holder_menu_heading_opens_the_links_page(): void {
		$plugin = (string) file_get_contents( __DIR__ . '/../../includes/class-plugin.php' );
		$this->assertStringContainsString( "add_submenu_page( self::SLUG . '-links', 'AmalfiNation', 'Links', Handoff_Capability::CAP, self::SLUG . '-links', array( \$this, 'render_links' ) );", $plugin );
	}

	/** Stacked links are easy to hit: each is a block at least 24px high. */
	public function test_the_links_page_gives_each_link_a_full_target(): void {
		$plugin = (string) file_get_contents( __DIR__ . '/../../includes/class-plugin.php' );
		$this->assertStringContainsString( '<li><a style="display:block;min-height:24px;padding:8px 0" href="', $plugin );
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
