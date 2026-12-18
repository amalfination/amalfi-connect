<?php
/**
 * Uninstall logic. On a single site it cleans that site; on a multisite network it visits every
 * site in turn, so no site is left connected to Amalfi with a live sending extension. One site's
 * failure never stops the others. The WordPress calls are injected so the loop is unit-tested.
 * Built by cyan.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Uninstaller {

	private Site_OperationsInterface $ops;
	/** @var callable():iterable<int> */
	private $list_sites;
	/** @var callable(int):void */
	private $switch_to;
	/** @var callable():void */
	private $restore;

	/**
	 * @param callable():iterable<int> $list_sites Every site (blog) id in the network.
	 * @param callable(int):void       $switch_to  switch_to_blog.
	 * @param callable():void          $restore    restore_current_blog.
	 */
	public function __construct( Site_OperationsInterface $ops, ?callable $list_sites = null, ?callable $switch_to = null, ?callable $restore = null ) {
		$this->ops        = $ops;
		$this->list_sites = $list_sites ?? static function (): array {
			return array();
		};
		$this->switch_to  = $switch_to ?? static function ( int $id ): void {};
		$this->restore    = $restore ?? static function (): void {};
	}

	/** The current site, exactly as uninstall always did it: every step, each best effort. */
	public function clean_current_site(): void {
		// Stop sending first: it needs the stored campaign, which disconnect() clears.
		$this->attempt( array( $this->ops, 'stop_sending' ) );
		$this->attempt( array( $this->ops, 'disconnect' ) );
		$this->attempt( array( $this->ops, 'delete_options' ) );
	}

	/**
	 * Every site in the network. A site with a connection is fully cleaned; a site that only holds
	 * leftover options has them deleted without touching Amalfi or CiviCRM (it never connected, and
	 * on a shared CiviCRM switching sending off would hit another site's setup); a site with nothing
	 * is skipped.
	 *
	 * @return array{visited:int,cleaned:int,failed:int}
	 */
	public function clean_network(): array {
		$out = array(
			'visited' => 0,
			'cleaned' => 0,
			'failed'  => 0,
		);
		try {
			$ids = $this->list_sites;
			$ids = $ids();
		} catch ( \Throwable $e ) {
			return $out;
		}
		foreach ( $ids as $id ) {
			++$out['visited'];
			$switched = false;
			try {
				( $this->switch_to )( (int) $id );
				$switched = true;
				if ( $this->ops->is_connected() ) {
					$this->clean_current_site();
					++$out['cleaned'];
				} elseif ( $this->ops->has_options() ) {
					$this->ops->delete_options();
					++$out['cleaned'];
				}
			} catch ( \Throwable $e ) {
				++$out['failed'];
			}
			if ( $switched ) {
				try {
					( $this->restore )();
				} catch ( \Throwable $e ) {
					unset( $e ); // Nothing more can be done for this site; carry on with the rest.
				}
			}
		}
		return $out;
	}

	private function attempt( callable $step ): void {
		try {
			$step();
		} catch ( \Throwable $e ) {
			unset( $e ); // Best effort: the next step still runs.
		}
	}
}
