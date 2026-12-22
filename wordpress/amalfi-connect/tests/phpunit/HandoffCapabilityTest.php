<?php
use AmalfiConnect\Handoff_Capability;
use AmalfiConnect\Handoff_Status;
use PHPUnit\Framework\TestCase;

/** Built by cyan. */
final class HandoffCapabilityTest extends TestCase {

	private function roles( array $granting ): array {
		$out = array();
		foreach ( array( 'administrator', 'editor', 'author', 'subscriber' ) as $r ) {
			$out[ $r ] = array(
				'name'         => ucfirst( $r ),
				'capabilities' => array_merge( array( 'read' => true ), in_array( $r, $granting, true ) ? array( 'amalfi_handoff' => true ) : array() ),
			);
		}
		return $out;
	}

	public function test_by_default_no_role_grants_it(): void {
		$this->assertSame( array( 'administrator' => false, 'editor' => false, 'author' => false, 'subscriber' => false ), Handoff_Capability::roles_granting( $this->roles( array() ) ) );
	}

	public function test_grants_follows_roles_then_the_users_own_entries(): void {
		$roles = $this->roles( array( 'editor' ) );
		$this->assertTrue( Handoff_Capability::grants( array( 'editor' => true ), $roles ) );
		$this->assertFalse( Handoff_Capability::grants( array( 'subscriber' => true ), $roles ) );
		$this->assertTrue( Handoff_Capability::grants( array( 'subscriber' => true, 'amalfi_handoff' => true ), $roles ), 'granted to the user directly' );
		$this->assertFalse( Handoff_Capability::grants( array( 'editor' => true, 'amalfi_handoff' => false ), $roles ), 'denied to the user directly' );
		$this->assertFalse( Handoff_Capability::grants( array( 'editor' => false ), $roles ) );
		$this->assertFalse( Handoff_Capability::grants( array(), $roles ) );
		$this->assertFalse( Handoff_Capability::grants( 'not an array', $roles ) );
	}

	public function test_roles_that_lost_it(): void {
		$this->assertSame( array( 'editor' ), Handoff_Capability::roles_that_lost( $this->roles( array( 'editor', 'author' ) ), $this->roles( array( 'author' ) ) ) );
		$deleted = $this->roles( array( 'editor' ) );
		$after   = $deleted;
		unset( $after['editor'] );
		$this->assertSame( array( 'editor' ), Handoff_Capability::roles_that_lost( $deleted, $after ), 'a deleted role lost it too' );
		$this->assertSame( array(), Handoff_Capability::roles_that_lost( $this->roles( array() ), $this->roles( array( 'author' ) ) ) );
	}

	public function test_plan_sets_exactly_the_chosen_roles(): void {
		$this->assertSame( array( 'add' => array( 'subscriber' ), 'remove' => array( 'editor' ) ), Handoff_Capability::plan( array( 'author', 'subscriber', 'no-such-role' ), $this->roles( array( 'editor', 'author' ) ) ) );
		$this->assertSame( array( 'add' => array(), 'remove' => array( 'editor', 'author' ) ), Handoff_Capability::plan( array(), $this->roles( array( 'editor', 'author' ) ) ) );
	}

	public function test_plan_with_no_roles_chosen_removes_it_everywhere(): void {
		$roles = array(
			'editor' => array( 'capabilities' => array( Handoff_Capability::CAP => true ) ),
			'author' => array( 'capabilities' => array() ),
		);
		$this->assertSame( array( 'add' => array(), 'remove' => array( 'editor' ) ), Handoff_Capability::plan( array(), $roles ) );
	}

	public function test_activation_applies_the_chosen_roles_even_when_none_are_chosen(): void {
		$plugin = (string) file_get_contents( __DIR__ . '/../../includes/class-plugin.php' );
		$start  = strpos( $plugin, 'public static function activate()' );
		$body   = substr( $plugin, $start, strpos( $plugin, 'public static function deactivate()' ) - $start );
		$this->assertStringContainsString( 'self::apply_handoff_roles( is_array( $chosen ) ? $chosen : array() );', $body );
		$this->assertStringNotContainsString( '&& $chosen', $body );
	}

	public function test_the_capability_contract_never_points_at_current_user_can(): void {
		$doc = (string) file_get_contents( __DIR__ . '/../../includes/interface-handoff-environment-interface.php' );
		$this->assertStringContainsString( 'Handoff_Capability::grants', $doc );
		$this->assertStringNotContainsString( "current_user_can( 'amalfi_handoff' ). A super admin passes", $doc );
	}

	public function test_clock_warning_beyond_30_seconds_only(): void {
		$this->assertSame( '', Handoff_Status::clock_warning( null ) );
		$this->assertSame( '', Handoff_Status::clock_warning( 30 ) );
		$this->assertSame( '', Handoff_Status::clock_warning( -30 ) );
		$this->assertStringContainsString( '31 seconds behind', Handoff_Status::clock_warning( 31 ) );
		$this->assertStringContainsString( '45 seconds ahead of', Handoff_Status::clock_warning( -45 ) );
	}
}
