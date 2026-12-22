<?php
require_once __DIR__ . '/Fakes.php';

use AmalfiConnect\Connection_Result;
use AmalfiConnect\Handoff_Audit;
use AmalfiConnect\Revocation_EnvironmentInterface;
use AmalfiConnect\Revocation_Hooks;
use AmalfiConnect\Revocation_Queue;
use PHPUnit\Framework\TestCase;

/** Built by cyan. A site's roles and users, in memory. */
final class Fake_Revocation_Env implements Revocation_EnvironmentInterface {
	public int $site = 1;
	public array $roles = array();
	/** @var array<int,array<string,bool>> */
	public array $caps = array();
	/** @var array<int,int[]> */
	public array $user_sites = array();
	/** @var array<int,string> "site:user" */
	public array $revoked = array();

	public function current_site_id(): int { return $this->site; }
	public function caps_meta_key(): string { return 'wp_capabilities'; }
	public function roles_option_name(): string { return 'wp_user_roles'; }
	public function roles(): array { return $this->roles; }
	public function user_caps( int $user_id ): array { return $this->caps[ $user_id ] ?? array(); }
	public function users_with_role( string $role ): array {
		$out = array();
		foreach ( $this->caps as $uid => $c ) {
			if ( ! empty( $c[ $role ] ) ) {
				$out[] = $uid;
			}
		}
		return $out;
	}
	public function sites_of_user( int $user_id ): array { return $this->user_sites[ $user_id ] ?? array( $this->site ); }
	public function revoke_later( int $site_id, int $user_id ): void { $this->revoked[] = $site_id . ':' . $user_id; }
}

final class RevocationTest extends TestCase {

	private Fake_Revocation_Env $env;
	private Revocation_Hooks $hooks;

	private static function roles( array $granting ): array {
		$out = array();
		foreach ( array( 'administrator', 'editor', 'subscriber' ) as $r ) {
			$out[ $r ] = array( 'name' => $r, 'capabilities' => in_array( $r, $granting, true ) ? array( 'amalfi_handoff' => true, 'read' => true ) : array( 'read' => true ) );
		}
		return $out;
	}

	protected function setUp(): void {
		$this->env        = new Fake_Revocation_Env();
		$this->env->roles = self::roles( array( 'editor' ) );
		$this->env->caps  = array(
			10 => array( 'editor' => true ),
			11 => array( 'subscriber' => true ),
			12 => array( 'editor' => true, 'administrator' => true ),
		);
		$this->hooks      = new Revocation_Hooks( $this->env );
	}

	/**
	 * Call a hook the way WordPress does: all of the action's own arguments, cut to the number the
	 * plugin registered (accepted_args), passed to the registered method.
	 */
	private function fire( string $hook, ...$args ): void {
		$spec = Revocation_Hooks::HOOKS[ $hook ];
		call_user_func_array( array( $this->hooks, $spec[0] ), array_slice( $args, 0, $spec[2] ) );
	}

	public function test_every_wordpress_event_in_the_plan_is_hooked(): void {
		foreach ( array( 'delete_user', 'remove_user_from_blog', 'wpmu_delete_user', 'set_user_role', 'remove_user_role', 'update_user_meta', 'updated_user_meta', 'delete_user_meta', 'deleted_user_meta', 'updated_option' ) as $hook ) {
			$this->assertArrayHasKey( $hook, Revocation_Hooks::HOOKS );
			$this->assertTrue( method_exists( Revocation_Hooks::class, Revocation_Hooks::HOOKS[ $hook ][0] ), $hook );
			$m = new ReflectionMethod( Revocation_Hooks::class, Revocation_Hooks::HOOKS[ $hook ][0] );
			$this->assertGreaterThanOrEqual( Revocation_Hooks::HOOKS[ $hook ][2], $m->getNumberOfParameters(), $hook );
		}
	}

	public function test_delete_user(): void {
		$this->fire( 'delete_user', 10, null, (object) array() );
		$this->assertSame( array( '1:10' ), $this->env->revoked );
	}

	public function test_remove_user_from_blog_revokes_on_that_site(): void {
		$this->fire( 'remove_user_from_blog', 10, 3, 0 );
		$this->assertSame( array( '3:10' ), $this->env->revoked );
	}

	public function test_wpmu_delete_user_revokes_on_every_site_of_the_user(): void {
		$this->env->user_sites[10] = array( 1, 4, 7 );
		$this->fire( 'wpmu_delete_user', 10, (object) array() );
		$this->assertSame( array( '1:10', '4:10', '7:10' ), $this->env->revoked );
	}

	public function test_set_user_role_away_from_a_granting_role(): void {
		$this->env->caps[10] = array( 'subscriber' => true );
		$this->fire( 'set_user_role', 10, 'subscriber', array( 'editor' ) );
		$this->assertSame( array( '1:10' ), $this->env->revoked );
	}

	public function test_set_user_role_that_keeps_or_gains_it_revokes_nothing(): void {
		$this->env->caps[11] = array( 'editor' => true );
		$this->fire( 'set_user_role', 11, 'editor', array( 'subscriber' ) );
		$this->env->caps[13] = array( 'subscriber' => true, 'amalfi_handoff' => true );
		$this->fire( 'set_user_role', 13, 'subscriber', array( 'editor' ) );
		$this->assertSame( array(), $this->env->revoked );
	}

	public function test_remove_user_role(): void {
		$this->env->caps[10] = array();
		$this->fire( 'remove_user_role', 10, 'editor' );
		$this->env->caps[12] = array( 'editor' => true );
		$this->fire( 'remove_user_role', 12, 'administrator' );
		$this->assertSame( array( '1:10' ), $this->env->revoked, 'only the user who no longer holds it' );
	}

	public function test_a_direct_remove_cap_is_seen_through_the_capabilities_meta(): void {
		$this->env->caps[11] = array( 'subscriber' => true, 'amalfi_handoff' => true );
		$this->fire( 'update_user_meta', 5, 11, 'wp_capabilities', array( 'subscriber' => true ) );
		$this->env->caps[11] = array( 'subscriber' => true );
		$this->fire( 'updated_user_meta', 5, 11, 'wp_capabilities', array( 'subscriber' => true ) );
		$this->assertSame( array( '1:11' ), $this->env->revoked );
	}

	public function test_a_capabilities_write_that_keeps_it_or_another_meta_key_revokes_nothing(): void {
		$this->fire( 'update_user_meta', 5, 10, 'wp_capabilities', array( 'editor' => true, 'x' => true ) );
		$this->fire( 'updated_user_meta', 5, 10, 'wp_capabilities', array( 'editor' => true, 'x' => true ) );
		$this->fire( 'update_user_meta', 5, 10, 'nickname', 'j' );
		$this->fire( 'updated_user_meta', 5, 10, 'nickname', 'j' );
		$this->fire( 'update_user_meta', 5, 11, 'wp_capabilities', array( 'author' => true ) );
		$this->fire( 'updated_user_meta', 5, 11, 'wp_capabilities', array( 'author' => true ) );
		$this->assertSame( array(), $this->env->revoked );
	}

	public function test_deleting_the_capabilities_meta(): void {
		$this->fire( 'delete_user_meta', array( 5 ), 10, 'wp_capabilities' );
		$this->env->caps[10] = array();
		$this->fire( 'deleted_user_meta', array( 5 ), 10, 'wp_capabilities' );
		$this->assertSame( array( '1:10' ), $this->env->revoked );
	}

	public function test_a_role_losing_the_capability_revokes_its_users_who_no_longer_hold_it(): void {
		$this->env->caps[14] = array( 'editor' => true, 'amalfi_handoff' => true );
		$this->fire( 'updated_option', 'wp_user_roles', self::roles( array( 'editor', 'administrator' ) ), self::roles( array( 'administrator' ) ) );
		// 10: editor only -> revoked. 12: also administrator, which still grants. 14: granted directly.
		$this->assertSame( array( '1:10' ), $this->env->revoked );
	}

	public function test_a_deleted_role_revokes_its_users(): void {
		$after = self::roles( array() );
		unset( $after['editor'] );
		$this->fire( 'updated_option', 'wp_user_roles', self::roles( array( 'editor' ) ), $after );
		$this->assertSame( array( '1:10', '1:12' ), $this->env->revoked );
	}

	public function test_other_options_are_ignored(): void {
		$this->fire( 'updated_option', 'blogname', self::roles( array( 'editor' ) ), self::roles( array() ) );
		$this->fire( 'updated_option', 'wp_2_user_roles', self::roles( array( 'editor' ) ), self::roles( array() ) );
		$this->assertSame( array(), $this->env->revoked );
	}

	/* ---- the queue ---- */

	private function queue( Memory_Row_Store $store, int &$now, ?float &$t = null ): Revocation_Queue {
		$t = $t ?? 0.0;
		return new Revocation_Queue(
			$store,
			function () use ( &$now ) { return $now; },
			function () use ( &$t ) { return $t; }
		);
	}

	public function test_queue_adds_once_and_removes_on_success(): void {
		$store = new Memory_Row_Store();
		$now   = 100;
		$q     = $this->queue( $store, $now );
		$q->add( 42 );
		$q->add( 42 );
		$q->add( 0 );
		$this->assertSame( array( '42' ), array_map( 'strval', array_keys( $q->pending() ) ) );
		$calls = array();
		$r     = $q->flush(
			function ( int $uid ) use ( &$calls ) {
				$calls[] = $uid;
				return new Connection_Result( true, 'ok', array( 'revoked' => 1 ) );
			}
		);
		$this->assertSame( array( 42 ), $calls );
		$this->assertSame( array( 'sent' => 1, 'done' => 1, 'kept' => 0 ), $r );
		$this->assertSame( array(), $q->pending() );
	}

	/** Probe: two requests, A reads, B adds 5, A adds 7: both must survive. */
	public function test_concurrent_adds_are_never_lost(): void {
		$store = new Memory_Row_Store();
		$now   = 100;
		$a     = $this->queue( $store, $now );
		$b     = $this->queue( $store, $now );
		$this->assertSame( array(), $a->pending() );
		$b->add( 5 );
		$a->add( 7 );
		$this->assertSame( array( '5', '7' ), array_map( 'strval', array_keys( $a->pending() ) ) );
	}

	public function test_failures_keep_their_row_and_nothing_to_revoke_is_dropped(): void {
		$store = new Memory_Row_Store();
		$now   = 100;
		$q     = $this->queue( $store, $now );
		foreach ( array( 1, 2, 3, 4 ) as $u ) {
			$q->add( $u );
		}
		$answers = array(
			1 => new Connection_Result( false, 'x', array( 'error' => 'invalid_client' ) ),
			2 => new Connection_Result( false, 'x', array( 'error' => 'connection_revoked' ) ),
			3 => new Connection_Result( false, 'x', array( 'error' => 'connection_pending' ) ),
			4 => new Connection_Result( false, 'x', array( 'error' => 'invalid_request' ) ),
		);
		$now = 200;
		$r   = $q->flush( fn( int $uid ) => $answers[ $uid ] );
		$this->assertSame( array( 'sent' => 4, 'done' => 2, 'kept' => 2 ), $r );
		$p = $q->pending();
		$this->assertSame( array( 'added' => 100, 'attempts' => 1, 'last_try' => 200, 'error' => 'invalid_client' ), $p['1'] );
		$this->assertSame( 'invalid_request', $p['4']['error'] );
	}

	public function test_a_run_stops_when_amalfi_cannot_be_reached_and_keeps_the_rest(): void {
		foreach ( array( '' => 'no_answer', 'unavailable' => 'unavailable', 'rate_limited' => 'rate_limited', 'not_connected' => 'not_connected' ) as $code => $stored ) {
			$store = new Memory_Row_Store();
			$now   = 100;
			$q     = $this->queue( $store, $now );
			foreach ( array( 1, 2, 3 ) as $u ) {
				$q->add( $u );
			}
			$calls = 0;
			$r     = $q->flush(
				function () use ( &$calls, $code ) {
					++$calls;
					return new Connection_Result( false, 'x', array( 'error' => $code ) );
				}
			);
			$this->assertSame( 1, $calls, "stops after '$code'" );
			$this->assertSame( 3, $r['kept'] );
			$this->assertSame( $stored, $q->pending()['1']['error'] );
		}
		$store = new Memory_Row_Store();
		$q     = $this->queue( $store, $now );
		$q->add( 9 );
		$q->flush( function () { throw new \RuntimeException( 'boom' ); } );
		$this->assertSame( 'exception', $q->pending()['9']['error'] );
	}

	/** a big queue drains in one run (no fixed 20), bounded only by the time budget. */
	public function test_the_cron_drains_until_empty_within_its_budget(): void {
		$store = new Memory_Row_Store();
		$now   = 100;
		$t     = 0.0;
		$q     = $this->queue( $store, $now, $t );
		for ( $u = 1; $u <= 2000; $u++ ) {
			$q->add( $u );
		}
		$r = $q->flush(
			function () use ( &$t ) {
				$t += 0.005;
				return new Connection_Result( true, 'ok' );
			}
		);
		$this->assertSame( array( 'sent' => 2000, 'done' => 2000, 'kept' => 0 ), $r );

		for ( $u = 1; $u <= 100; $u++ ) {
			$q->add( $u );
		}
		$t = 0.0;
		$r = $q->flush(
			function () use ( &$t ) {
				$t += 1.0;
				return new Connection_Result( true, 'ok' );
			}
		);
		$this->assertSame( 20, $r['sent'], '20 s budget at 1 s a call' );
		$this->assertSame( 80, $r['kept'] );
		$this->assertSame( 3, $q->flush( fn() => new Connection_Result( true, 'ok' ), 3 )['sent'], 'the shutdown limit' );
	}

	/* ---- the hourly audit ---- */

	public function test_the_audit_revokes_recorded_users_who_are_no_longer_allowed_and_forgets_them(): void {
		$now     = 100;
		$minted  = new Memory_Row_Store();
		$qrows   = new Memory_Row_Store();
		$queue   = $this->queue( $qrows, $now );
		$audit   = new Handoff_Audit( $minted, $queue, fn() => $now, fn() => 0.0 );
		foreach ( array( 10, 11, 12 ) as $u ) {
			$audit->record( $u );
		}
		$audit->record( 10 );
		$this->assertSame( array( 10, 11, 12 ), $audit->recorded() );
		$r = $audit->run( fn( int $uid ) => 11 === $uid );
		$this->assertSame( array( 'checked' => 3, 'revoked' => 2 ), $r );
		$this->assertSame( array( '10', '12' ), array_map( 'strval', array_keys( $queue->pending() ) ) );
		$this->assertSame( array( 11 ), $audit->recorded(), 'the revoked are forgotten, the allowed kept' );
		$audit->forget_all();
		$this->assertSame( array(), $audit->recorded() );
	}

	/** The WordPress glue: the click records, the hourly job audits before it drains. */
	public function test_the_plugin_records_at_the_click_and_audits_hourly(): void {
		$plugin = (string) file_get_contents( __DIR__ . '/../../includes/class-plugin.php' );
		$this->assertMatchesRegularExpression( '/handoff_form\( \$user_id, \$login, \$page, \$site \);\s*if \( \$r->ok \) \{\s*(\/\/[^\n]*\s*)?self::audit\(\)->record\( \$user_id \);/', $plugin );
		$this->assertMatchesRegularExpression( "/function cron_revocations\\(\\): void \\{\\s*if \\( 'active' === self::manager\\(\\)->status\\(\\) \\) \\{\\s*self::audit\\(\\)->run\\( array\\( self::class, 'user_allowed' \\) \\);/", $plugin );
	}

	public function test_the_audit_respects_its_budget(): void {
		$now    = 100;
		$t      = 0.0;
		$minted = new Memory_Row_Store();
		$audit  = new Handoff_Audit( $minted, $this->queue( new Memory_Row_Store(), $now ), fn() => $now, function () use ( &$t ) { return $t; } );
		foreach ( range( 1, 50 ) as $u ) {
			$audit->record( $u );
		}
		$r = $audit->run(
			function () use ( &$t ) {
				$t += 1.0;
				return true;
			}
		);
		$this->assertSame( 20, $r['checked'] );
	}

	/** the rule the click, the menus and the audit all use. */
	public function test_allowed_needs_existence_membership_on_multisite_and_own_capability(): void {
		$roles = self::roles( array( 'editor' ) );
		$this->assertTrue( \AmalfiConnect\Handoff_Capability::allowed( true, false, false, array( 'editor' => true ), $roles ) );
		$this->assertTrue( \AmalfiConnect\Handoff_Capability::allowed( true, true, true, array( 'editor' => true ), $roles ) );
		$this->assertFalse( \AmalfiConnect\Handoff_Capability::allowed( false, false, false, array( 'editor' => true ), $roles ), 'deleted' );
		$this->assertFalse( \AmalfiConnect\Handoff_Capability::allowed( true, true, false, array( 'editor' => true ), $roles ), 'not a member' );
		$this->assertFalse( \AmalfiConnect\Handoff_Capability::allowed( true, true, true, array( 'administrator' => true ), $roles ), 'a super admin\'s role without the capability' );
	}
}
