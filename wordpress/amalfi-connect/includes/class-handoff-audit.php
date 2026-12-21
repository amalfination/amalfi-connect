<?php
/**
 * The safety net under the revocation hooks. Pure. Built by cyan.
 *
 * Hooks can miss a change: the plugin not loaded where a network administrator acted, the plugin
 * switched off at the time, a role editor that bypasses the usual writes. So every WordPress user
 * who was ever handed off from this site is recorded (one row each) when the token is made, and
 * the hourly cron re-checks every recorded user: still exists, still a member of this site (on
 * multisite), still holds amalfi_handoff from their own roles and capabilities (no super-admin
 * pass). Anyone who fails is queued for revocation and forgotten; they are recorded again only if
 * they are handed off again, which needs them to pass the same checks at the click.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Handoff_Audit {

	/** Option name prefix of the rows: amalfi_connect_minted_<user id>. */
	const PREFIX = 'amalfi_connect_minted_';

	private Row_StoreInterface $minted;
	private Revocation_Queue $queue;
	/** @var callable():int */
	private $clock;
	/** @var callable():float */
	private $timer;

	public function __construct( Row_StoreInterface $minted, Revocation_Queue $queue, ?callable $clock = null, ?callable $timer = null ) {
		$this->minted = $minted;
		$this->queue  = $queue;
		$this->clock  = $clock ?? static fn(): int => time();
		$this->timer  = $timer ?? static fn(): float => microtime( true );
	}

	/** A token was just made for this user. */
	public function record( int $wp_user_id ): void {
		if ( $wp_user_id > 0 ) {
			$this->minted->put( (string) $wp_user_id, array( 'last' => ( $this->clock )() ) );
		}
	}

	/** @return int[] */
	public function recorded(): array {
		return array_map( 'intval', array_keys( $this->minted->all() ) );
	}

	public function forget_all(): void {
		foreach ( $this->recorded() as $uid ) {
			$this->minted->delete( (string) $uid );
		}
	}

	/**
	 * @param callable(int):bool $still_allowed exists AND (single site OR member) AND holds the capability.
	 * @return array{checked:int,revoked:int}
	 */
	public function run( callable $still_allowed, float $budget_seconds = Revocation_Queue::BUDGET_SECONDS ): array {
		$deadline = ( $this->timer )() + $budget_seconds;
		$checked  = 0;
		$revoked  = 0;
		foreach ( $this->recorded() as $uid ) {
			if ( ( $this->timer )() >= $deadline ) {
				break;
			}
			++$checked;
			if ( ! $still_allowed( $uid ) ) {
				$this->queue->add( $uid );
				$this->minted->delete( (string) $uid );
				++$revoked;
			}
		}
		return array(
			'checked' => $checked,
			'revoked' => $revoked,
		);
	}
}
