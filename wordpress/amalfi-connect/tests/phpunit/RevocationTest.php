<?php
require_once __DIR__ . '/Fakes.php';

use AmalfiConnect\Connection_Result;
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

	private function queue( Memory_Store $store, int &$now ): Revocation_Queue {
		return new Revocation_Queue( $store, function () use ( &$now ) { return $now; } );
	}

	public function test_queue_adds_once_and_removes_on_success(): void {
		$store = new Memory_Store();
		$now   = 100;
		$q     = $this->queue( $store, $now );
		$q->add( 42 );
		$q->add( 42 );
		$q->add( 0 );
		$this->assertSame( array( 42 ), array_keys( $q->pending() ) );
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

	public function test_queue_keeps_failures_with_their_error_and_drops_nothing_to_revoke(): void {
		$store = new Memory_Store();
		$now   = 100;
		$q     = $this->queue( $store, $now );
		foreach ( array( 1, 2, 3, 4, 5 ) as $u ) {
			$q->add( $u );
		}
		$answers = array(
			1 => new Connection_Result( false, 'x', array( 'error' => 'unavailable' ) ),
			2 => new Connection_Result( false, 'x', array( 'error' => '' ) ),
			3 => new Connection_Result( false, 'x', array( 'error' => 'connection_revoked' ) ),
			4 => new Connection_Result( false, 'x', array( 'error' => 'connection_pending' ) ),
		);
		$now = 200;
		$r   = $q->flush(
			function ( int $uid ) use ( $answers ) {
				if ( 5 === $uid ) {
					throw new \RuntimeException( 'boom' );
				}
				return $answers[ $uid ];
			}
		);
		$this->assertSame( array( 'sent' => 5, 'done' => 2, 'kept' => 3 ), $r );
		$p = $q->pending();
		$this->assertSame( array( 1, 2, 5 ), array_keys( $p ) );
		$this->assertSame( array( 'added' => 100, 'attempts' => 1, 'last_try' => 200, 'error' => 'unavailable' ), $p[1] );
		$this->assertSame( 'no_answer', $p[2]['error'] );
		$this->assertSame( 'exception', $p[5]['error'] );
	}

	public function test_queue_flush_respects_the_limit_and_keeps_someone_added_meanwhile(): void {
		$store = new Memory_Store();
		$now   = 100;
		$q     = $this->queue( $store, $now );
		$q->add( 1 );
		$q->add( 2 );
		$q->flush(
			function ( int $uid ) use ( $q ) {
				$q->add( 9 ); // a hook in the same request.
				return new Connection_Result( true, 'ok' );
			},
			1
		);
		$this->assertSame( array( 2, 9 ), array_keys( $q->pending() ) );
	}
}
