<?php
use AmalfiConnect\Connection_Result;
use AmalfiConnect\Handoff_EnvironmentInterface;
use AmalfiConnect\Handoff_Handler;
use AmalfiConnect\Handoff_Response;
use PHPUnit\Framework\TestCase;

/** Built by cyan. A person and a request, set field by field. */
final class Fake_Handoff_Env implements Handoff_EnvironmentInterface {
	public bool $logged_in   = true;
	public int $uid          = 42;
	public string $login     = 'jane';
	public string $good_nonce = 'n0nce';
	/** @var array<int,array{string,string}> */
	public array $nonce_checks = array();
	public bool $cap          = true;
	public bool $multisite    = false;
	public bool $member       = true;
	public bool $enabled      = true;
	public array $offered     = array( 'doorknocking', 'maps' );
	public string $phase1     = 'https://amalfination.test/wp/open?c=wpc_x&page=';

	public function is_logged_in(): bool { return $this->logged_in; }
	public function user_id(): int { return $this->uid; }
	public function user_login(): string { return $this->login; }
	public function verify_nonce( string $nonce, string $action ): bool {
		$this->nonce_checks[] = array( $nonce, $action );
		return $nonce === $this->good_nonce && 'amalfi_handoff:doorknocking' === $action;
	}
	public function can_handoff(): bool { return $this->cap; }
	public function is_multisite(): bool { return $this->multisite; }
	public function is_member_of_site(): bool { return $this->member; }
	public function handoff_enabled(): bool { return $this->enabled; }
	public function page_offered( string $page ): bool { return in_array( $page, $this->offered, true ); }
	public function phase1_url( string $page ): string { return '' === $this->phase1 ? '' : $this->phase1 . $page; }
	public function site_url(): string { return 'https://campaign.example.org'; }
	public function login_url(): string { return 'https://campaign.example.org/wp-login.php'; }
}

final class HandoffHandlerTest extends TestCase {

	private Fake_Handoff_Env $env;
	/** @var array<int,array> every mint call's arguments */
	private array $minted = array();
	private ?Connection_Result $mint_answer = null;

	protected function setUp(): void {
		$this->env         = new Fake_Handoff_Env();
		$this->minted      = array();
		$this->mint_answer = null;
	}

	private function handle( array $query = array( 'amalfi_handoff' => 'doorknocking', '_wpnonce' => 'n0nce' ) ): Handoff_Response {
		$h = new Handoff_Handler(
			$this->env,
			function ( int $uid, string $login, string $page, string $site ): Connection_Result {
				$this->minted[] = func_get_args();
				return $this->mint_answer ?? new Connection_Result( true, 'ok', array( 'action' => 'https://amalfination.test/wp/handoff', 'assertion' => 'aaa.bbb.ccc' ) );
			}
		);
		$res = $h->handle( $query );
		// Every answer, refusal or not: never cached, never framed, the referrer policy Amalfi needs.
		$this->assertStringContainsString( 'no-store', $res->headers['Cache-Control'] );
		$this->assertSame( 'strict-origin-when-cross-origin', $res->headers['Referrer-Policy'] );
		$this->assertSame( 'DENY', $res->headers['X-Frame-Options'] );
		$this->assertStringNotContainsString( 'no-referrer', implode( "\n", $res->headers ) . $res->body );
		return $res;
	}

	public function test_a_click_with_everything_in_order_mints_once_and_posts_it(): void {
		$res = $this->handle();
		$this->assertSame( 200, $res->status );
		$this->assertSame( array( array( 42, 'jane', 'doorknocking', 'https://campaign.example.org' ) ), $this->minted );
		$this->assertStringContainsString( '<form id="amalfi-handoff" method="post" action="https://amalfination.test/wp/handoff">', $res->body );
		$this->assertStringContainsString( '<input type="hidden" name="assertion" value="aaa.bbb.ccc">', $res->body );
		$this->assertStringContainsString( '<meta name="referrer" content="strict-origin-when-cross-origin">', $res->body );
		// Visible whether or not the inline script runs (blocked by CSP, an extension or no JavaScript).
		$this->assertStringContainsString( '<button type="submit">Continue to Amalfination</button></form>', $res->body );
		$this->assertStringNotContainsString( '<noscript>', $res->body );
		$this->assertSame( array( array( 'n0nce', 'amalfi_handoff:doorknocking' ) ), $this->env->nonce_checks, 'the nonce is checked for THIS page' );
	}

	public function test_the_csp_allows_exactly_the_inline_script(): void {
		$res = $this->handle();
		$this->assertSame( 1, preg_match( '#<script>(.*?)</script>#', $res->body, $m ) );
		$hash = base64_encode( hash( 'sha256', $m[1], true ) );
		$this->assertStringContainsString( "script-src 'sha256-" . $hash . "'", $res->headers['Content-Security-Policy'] );
		$this->assertStringContainsString( "frame-ancestors 'none'", $res->headers['Content-Security-Policy'] );
	}

	public function test_signed_out_is_refused_without_minting(): void {
		$this->env->logged_in = false;
		$res                  = $this->handle();
		$this->assertSame( 403, $res->status );
		$this->assertSame( array(), $this->minted );
		$this->assertStringContainsString( 'href="https://campaign.example.org/wp-login.php"', $res->body );
	}

	public function test_no_nonce_is_refused_without_minting(): void {
		$res = $this->handle( array( 'amalfi_handoff' => 'doorknocking' ) );
		$this->assertSame( 403, $res->status );
		$this->assertSame( array(), $this->minted );
	}

	public function test_a_wrong_nonce_is_refused_without_minting(): void {
		$res = $this->handle( array( 'amalfi_handoff' => 'doorknocking', '_wpnonce' => 'forged' ) );
		$this->assertSame( 403, $res->status );
		$this->assertSame( array(), $this->minted );
	}

	public function test_a_nonce_for_another_page_does_not_open_this_one(): void {
		$res = $this->handle( array( 'amalfi_handoff' => 'maps', '_wpnonce' => 'n0nce' ) );
		$this->assertSame( 403, $res->status );
		$this->assertSame( array( array( 'n0nce', 'amalfi_handoff:maps' ) ), $this->env->nonce_checks );
		$this->assertSame( array(), $this->minted );
	}

	public function test_a_nonce_that_is_not_a_string_is_refused(): void {
		$res = $this->handle( array( 'amalfi_handoff' => 'doorknocking', '_wpnonce' => array( 'n0nce' ) ) );
		$this->assertSame( 403, $res->status );
		$this->assertSame( array(), $this->minted );
	}

	public function test_without_the_capability_is_refused_without_minting(): void {
		$this->env->cap = false;
		$res            = $this->handle();
		$this->assertSame( 403, $res->status );
		$this->assertSame( array(), $this->minted );
	}

	public function test_a_non_member_on_multisite_is_refused_even_with_the_capability(): void {
		$this->env->multisite = true;
		$this->env->member    = false;
		$this->env->cap       = true; // a super admin passes every current_user_can.
		$res                  = $this->handle();
		$this->assertSame( 403, $res->status );
		$this->assertSame( array(), $this->minted );
	}

	public function test_a_member_on_multisite_is_handed_off(): void {
		$this->env->multisite = true;
		$this->assertSame( 200, $this->handle()->status );
		$this->assertCount( 1, $this->minted );
	}

	public function test_membership_is_not_asked_on_a_single_site(): void {
		$this->env->member = false;
		$this->assertSame( 200, $this->handle()->status );
	}

	public function test_a_page_amalfi_does_not_offer_or_a_bad_key_is_404(): void {
		foreach ( array( 'settings', '../admin', '', 'DOORKNOCKING' ) as $page ) {
			$this->env->nonce_checks = array();
			$res                     = $this->handle( array( 'amalfi_handoff' => $page, '_wpnonce' => 'n0nce' ) );
			$this->assertSame( 404, $res->status, $page );
		}
		$this->assertSame( 404, $this->handle( array( '_wpnonce' => 'n0nce' ) )->status );
		$this->assertSame( array(), $this->minted );
	}

	public function test_with_the_handoff_off_in_amalfi_it_falls_back_to_the_phase_1_link_without_a_token(): void {
		$this->env->enabled = false;
		$res                = $this->handle();
		$this->assertSame( 302, $res->status );
		$this->assertSame( 'https://amalfination.test/wp/open?c=wpc_x&page=doorknocking', $res->headers['Location'] );
		$this->assertSame( '', $res->body );
		$this->assertSame( array(), $this->minted );
	}

	public function test_the_fallback_still_needs_the_nonce_and_the_capability(): void {
		$this->env->enabled = false;
		$this->env->cap     = false;
		$this->assertSame( 403, $this->handle()->status );
		$this->env->cap = true;
		$this->assertSame( 403, $this->handle( array( 'amalfi_handoff' => 'doorknocking' ) )->status );
	}

	public function test_a_mint_failure_is_a_plain_503(): void {
		$this->mint_answer = new Connection_Result( false, 'The stored key cannot be read <b>now</b>.' );
		$res               = $this->handle();
		$this->assertSame( 503, $res->status );
		$this->assertStringContainsString( 'The stored key cannot be read &lt;b&gt;now&lt;/b&gt;.', $res->body );
		$this->assertStringNotContainsString( '<form', $res->body );
	}

	public function test_everything_written_into_the_page_is_escaped(): void {
		$this->mint_answer = new Connection_Result(
			true,
			'ok',
			array(
				'action'    => 'https://a.test/wp/handoff"><script>alert(1)</script>',
				'assertion' => "x'\"><img src=x onerror=alert(2)>",
			)
		);
		$res               = $this->handle();
		$this->assertStringNotContainsString( '<script>alert(1)', $res->body );
		$this->assertStringNotContainsString( '<img', $res->body );
		$this->assertStringContainsString( '&quot;&gt;&lt;script&gt;', $res->body );
		$this->assertSame( 1, substr_count( $res->body, '<script>' ), 'only the auto-submit script' );
	}
}
