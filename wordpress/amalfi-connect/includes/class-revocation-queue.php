<?php
/**
 * WordPress users whose Amalfination link must be revoked (POST /api/v1/wp/links/revoke), kept
 * until Amalfi confirms. Pure: the storage and the call are passed in. Built by cyan.
 *
 * A hook adds a user (deleted, removed from the site, or no longer holding amalfi_handoff); the
 * queue is sent at the end of that request and retried by cron until it goes through. The status
 * page shows what is waiting and the last error, so a failure is never silent.
 *
 * Amalfi's answer decides what happens to an entry:
 *   ok                                         -> done, removed
 *   connection_revoked, connection_pending,
 *   not_connected                              -> removed: there is no live link to revoke (a
 *                                                 revoked connection's links are revoked with it,
 *                                                 a pending one never had any)
 *   anything else (no answer, unavailable,
 *   rate limited, key unreadable, ...)         -> kept, tried again later
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Revocation_Queue {

	const OPTION            = 'amalfi_connect_revocations';
	const BATCH             = 20;
	const NOTHING_TO_REVOKE = array( 'connection_revoked', 'connection_pending', 'not_connected' );

	private State_StoreInterface $store;
	/** @var callable():int */
	private $clock;

	public function __construct( State_StoreInterface $store, ?callable $clock = null ) {
		$this->store = $store;
		$this->clock = $clock ?? static fn(): int => time();
	}

	/** @return array<string, array{added:int,attempts:int,last_try:int,error:string}> user id => entry */
	public function pending(): array {
		$s = $this->store->load();
		return isset( $s['users'] ) && is_array( $s['users'] ) ? $s['users'] : array();
	}

	public function add( int $wp_user_id ): void {
		if ( $wp_user_id < 1 ) {
			return;
		}
		$users = $this->pending();
		$key   = (string) $wp_user_id;
		if ( ! isset( $users[ $key ] ) ) {
			$users[ $key ] = array(
				'added'    => ( $this->clock )(),
				'attempts' => 0,
				'last_try' => 0,
				'error'    => '',
			);
			$this->save( $users );
		}
	}

	/**
	 * Send up to $limit waiting revocations, oldest first.
	 *
	 * @param callable(int):Connection_Result $revoke Connection_Manager::revoke_link.
	 * @return array{sent:int,done:int,kept:int}
	 */
	public function flush( callable $revoke, int $limit = self::BATCH ): array {
		$users  = $this->pending();
		$before = array_map( 'strval', array_keys( $users ) );
		$sent   = 0;
		$done   = 0;
		foreach ( array_keys( $users ) as $key ) {
			if ( $sent >= $limit ) {
				break;
			}
			++$sent;
			try {
				$r     = $revoke( (int) $key );
				$ok    = $r->ok;
				$error = (string) ( $r->data['error'] ?? '' );
			} catch ( \Throwable $e ) {
				$ok    = false;
				$error = 'exception';
			}
			if ( $ok || in_array( $error, self::NOTHING_TO_REVOKE, true ) ) {
				unset( $users[ $key ] );
				++$done;
				continue;
			}
			$users[ $key ]['attempts'] = (int) $users[ $key ]['attempts'] + 1;
			$users[ $key ]['last_try'] = ( $this->clock )();
			$users[ $key ]['error']    = '' === $error ? 'no_answer' : $error;
		}
		// Re-read before saving: a hook may have added someone while the calls were in flight.
		foreach ( $this->pending() as $key => $entry ) {
			if ( ! in_array( (string) $key, $before, true ) && ! array_key_exists( $key, $users ) ) {
				$users[ $key ] = $entry;
			}
		}
		$this->save( $users );
		return array(
			'sent' => $sent,
			'done' => $done,
			'kept' => count( $users ),
		);
	}

	private function save( array $users ): void {
		$this->store->save( array( 'users' => $users ) );
	}
}
