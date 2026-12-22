<?php
/**
 * WordPress users whose Amalfination link must be revoked (POST /api/v1/wp/links/revoke), kept
 * until Amalfi confirms. Pure: the storage, the call and the clocks are passed in. Built by cyan.
 *
 * One row per user (Row_StoreInterface: an option each in WordPress), so concurrent requests
 * adding different users never lose one another, and sending one revocation rewrites only its own
 * row. A hook adds a user; a few are sent at the end of that request; the hourly cron drains the
 * rest until the queue is empty or its time budget is spent. The status page shows what is waiting
 * and the last error, so a failure is never silent.
 *
 * Amalfi's answer decides what happens to a row:
 *   ok                                         -> done, removed
 *   connection_revoked, connection_pending     -> removed: no live link to revoke (a revoked
 *                                                 connection's links went with it, a pending one
 *                                                 never had any)
 *   anything else                              -> kept, with its attempts and last error. After
 *                                                 a failure that means Amalfi cannot be reached
 *                                                 or this site cannot sign (no answer, unavailable,
 *                                                 rate limited, not connected), the run stops:
 *                                                 the next one tries again.
 *
 * `not_connected` is KEPT on purpose: rows only arise while the site is connected, so a row that
 * meets "not connected" was left by a disconnect Amalfi never confirmed, and an administrator must
 * see it (the status page) rather than have it vanish.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Revocation_Queue {

	/** Option name prefix of the rows: amalfi_connect_revoke_<user id>. */
	const PREFIX            = 'amalfi_connect_revoke_';
	/** Sent at the end of the request that queued them. */
	const AT_SHUTDOWN       = 5;
	/** Seconds the cron (or the status page button) may spend draining. */
	const BUDGET_SECONDS    = 20.0;
	const NOTHING_TO_REVOKE = array( 'connection_revoked', 'connection_pending' );
	/** Errors after which the rest of this run would fail the same way. */
	const STOP_ERRORS = array( 'no_answer', 'unavailable', 'rate_limited', 'not_connected', 'key_unreadable', 'exception' );

	private Row_StoreInterface $rows;
	/** @var callable():int */
	private $clock;
	/** @var callable():float */
	private $timer;

	public function __construct( Row_StoreInterface $rows, ?callable $clock = null, ?callable $timer = null ) {
		$this->rows  = $rows;
		$this->clock = $clock ?? static fn(): int => time();
		$this->timer = $timer ?? static fn(): float => microtime( true );
	}

	/** @return array<string, array{added:int,attempts:int,last_try:int,error:string}> user id => row */
	public function pending(): array {
		$out = array();
		foreach ( $this->rows->all() as $key => $row ) {
			$out[ (string) $key ] = $row;
		}
		return $out;
	}

	public function add( int $wp_user_id ): void {
		if ( $wp_user_id < 1 ) {
			return;
		}
		$this->rows->add(
			(string) $wp_user_id,
			array(
				'added'    => ( $this->clock )(),
				'attempts' => 0,
				'last_try' => 0,
				'error'    => '',
			)
		);
	}

	public function clear(): void {
		foreach ( array_keys( $this->pending() ) as $key ) {
			$this->rows->delete( (string) $key );
		}
	}

	/**
	 * Send waiting revocations, oldest first, until the queue is empty, $limit were sent, the time
	 * budget is spent, or Amalfi cannot be reached.
	 *
	 * @param callable(int):Connection_Result $revoke Connection_Manager::revoke_link.
	 * @return array{sent:int,done:int,kept:int}
	 */
	public function flush( callable $revoke, int $limit = PHP_INT_MAX, float $budget_seconds = self::BUDGET_SECONDS ): array {
		$deadline = ( $this->timer )() + $budget_seconds;
		$sent     = 0;
		$done     = 0;
		foreach ( $this->pending() as $key => $row ) {
			if ( $sent >= $limit || ( $this->timer )() >= $deadline ) {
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
				$this->rows->delete( (string) $key );
				++$done;
				continue;
			}
			$error = '' === $error ? 'no_answer' : $error;
			$this->rows->put(
				(string) $key,
				array(
					'added'    => (int) ( $row['added'] ?? 0 ),
					'attempts' => (int) ( $row['attempts'] ?? 0 ) + 1,
					'last_try' => ( $this->clock )(),
					'error'    => $error,
				)
			);
			if ( in_array( $error, self::STOP_ERRORS, true ) ) {
				break;
			}
		}
		return array(
			'sent' => $sent,
			'done' => $done,
			'kept' => count( $this->rows->all() ),
		);
	}
}
