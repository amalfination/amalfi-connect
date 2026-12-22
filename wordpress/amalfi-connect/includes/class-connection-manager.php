<?php
/**
 * The connect state machine and every signed call to Amalfi (design sections 4 and 9.3-9.4).
 *
 *   (none) --connect--> pending --Amalfi Admin confirms--> active --disconnect--> (none)
 *                          \--revoked by Amalfi--> revoked
 *
 * No WordPress calls: the HTTP transport, the state store and the clock are passed in, so it is
 * unit-tested. The private key is generated here, held sealed in the state, opened only to sign
 * and wiped from memory afterwards. Nothing secret is ever put in a message.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Connection_Manager {

	const ROTATE_AFTER = 7776000; // 90 days.

	private Http_TransportInterface $http;
	private State_StoreInterface $store;
	private ?string $enc_key;
	/** @var callable():int */
	private $clock;
	/** @var callable():string */
	private $jti;
	/** @var callable(int):void Pause in milliseconds (replaced in tests). */
	private $sleep;

	public function __construct( Http_TransportInterface $http, State_StoreInterface $store, ?string $enc_key, ?callable $clock = null, ?callable $jti = null, ?callable $sleep = null ) {
		$this->http    = $http;
		$this->store   = $store;
		$this->enc_key = $enc_key;
		$this->clock   = $clock ?? static fn(): int => time();
		$this->sleep   = $sleep ?? static function ( int $ms ): void {
			usleep( $ms * 1000 );
		};
		$this->jti     = $jti ?? static fn(): string => Jws::b64url( random_bytes( 16 ) );
	}

	/** @return array<string,mixed> */
	public function state(): array {
		return $this->store->load();
	}

	public function status(): string {
		$s = $this->store->load();
		return (string) ( $s['status'] ?? 'none' );
	}

	/** @param array{plugin:string,wordpress:string,civicrm:string} $versions */
	public function connect( string $base_url, string $code, string $site_url, array $versions ): Connection_Result {
		if ( null === $this->enc_key ) {
			return new Connection_Result( false, 'This site has no key material to protect the private key (no AMALFI_KEY and no salts). Define AMALFI_KEY in wp-config.php.' );
		}
		if ( ! Settings_Validator::site_url_ok( $site_url ) ) {
			return new Connection_Result( false, 'This website\'s address must start with https:// before it can be connected to Amalfi. Change the WordPress Address and Site Address in Settings > General first.' );
		}
		if ( ! Settings_Validator::is_connection_code( $code ) ) {
			return new Connection_Result( false, 'That does not look like a connection code (AMC- followed by 24 letters and digits).' );
		}
		$code    = Settings_Validator::normalise_code( $code );
		$keypair = sodium_crypto_sign_keypair();
		$secret  = sodium_crypto_sign_secretkey( $keypair );
		$public  = sodium_crypto_sign_publickey( $keypair );
		sodium_memzero( $keypair );

		$url  = $base_url . '/api/v1/wp/connect';
		$now  = ( $this->clock )();
		$body = $this->json(
			array(
				'code'              => $code,
				'site_url'          => $site_url,
				'public_key'        => Jws::b64url( $public ),
				'plugin_version'    => $versions['plugin'],
				'wordpress_version' => $versions['wordpress'],
				'civicrm_version'   => $versions['civicrm'],
				'pop'               => Client_Assertion::pop( $secret, $url, $code, $site_url, $now ),
			)
		);
		$res = $this->http->request( 'POST', $url, array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ), $body );
		if ( 201 !== $res['status'] ) {
			sodium_memzero( $secret );
			return new Connection_Result( false, $this->error_message( $res, 'connect' ) );
		}
		$j = json_decode( $res['body'], true );
		if ( ! is_array( $j ) || empty( $j['connection_id'] ) || empty( $j['kid'] ) || empty( $j['fingerprint'] ) || ! is_string( $j['connection_id'] ) || ! is_string( $j['kid'] ) ) {
			sodium_memzero( $secret );
			return new Connection_Result( false, 'Amalfi answered, but not in the expected form. Nothing was saved.' );
		}
		// The words the admin reads out must be the ones for the key THIS site holds.
		$fingerprint = Fingerprint::of( $public );
		if ( Fingerprint::normalise( (string) $j['fingerprint'] ) !== $fingerprint ) {
			sodium_memzero( $secret );
			return new Connection_Result( false, 'Amalfi returned a key fingerprint that does not match this site\'s key. Nothing was saved. Ask an Amalfi administrator to withdraw the connection and make a new code.' );
		}
		$this->store->save(
			array(
				'status'         => 'pending',
				'base_url'       => $base_url,
				'connection_id'  => $j['connection_id'],
				'kid'            => $j['kid'],
				'division_id'    => (string) ( $j['division_id'] ?? '' ),
				'division_name'  => (string) ( $j['division_name'] ?? '' ),
				'fingerprint'    => $fingerprint,
				'sealed_key'     => Key_Store::seal( $secret, $this->enc_key ),
				'key_created_at' => $now,
			)
		);
		sodium_memzero( $secret );
		return new Connection_Result( true, 'Connected, waiting for an Amalfi administrator to confirm the fingerprint.' );
	}

	/** Ask Amalfi where the connection stands; updates pending to active or revoked. */
	public function refresh(): Connection_Result {
		$r = $this->call( 'GET', '/connection', null );
		if ( ! $r['ok'] ) {
			// A pending connection may still call this; 403 connection_revoked means it was revoked.
			if ( 'connection_revoked' === $r['error'] ) {
				$this->set_status( 'revoked' );
			}
			return new Connection_Result( false, $r['message'] );
		}
		$status = (string) ( $r['json']['status'] ?? '' );
		if ( in_array( $status, array( 'pending', 'active', 'revoked' ), true ) ) {
			$s           = $this->state();
			$s['status'] = $status;
			if ( isset( $r['json']['key_expires_at'] ) && is_int( $r['json']['key_expires_at'] ) ) {
				$s['rotate_by'] = $r['json']['key_expires_at']; // a rotate-by date, not an expiry.
			}
			$this->store->save( $s );
		}
		$server_time = $r['json']['server_time'] ?? null;
		return new Connection_Result(
			true,
			'Status: ' . $status . '.',
			array(
				// Only a literal true switches the hand-off on; anything else keeps the Phase 1 link.
				'handoff_enabled' => true === ( $r['json']['handoff_enabled'] ?? null ),
				// Amalfi's clock (epoch seconds) and how far this site's clock is from it, when Amalfi says.
				'server_time'     => is_int( $server_time ) ? $server_time : null,
				'clock_skew'      => is_int( $server_time ) ? $server_time - ( $this->clock )() : null,
			)
		);
	}

	/**
	 * Phase 2: the hand-off for ONE click, as the form the browser must post: data['action'] (the
	 * Amalfi URL) and data['assertion'] (the signed token). Call this only from the click handler,
	 * after its checks; never while drawing a page. The key is opened only to sign and wiped.
	 */
	public function handoff_form( int $wp_user_id, string $wp_login, string $page, string $wp_site ): Connection_Result {
		$s = $this->state();
		if ( 'active' !== ( $s['status'] ?? '' ) || empty( $s['connection_id'] ) || empty( $s['kid'] ) || empty( $s['base_url'] ) ) {
			return new Connection_Result( false, 'This site is not connected to Amalfi.' );
		}
		if ( null === $this->enc_key || empty( $s['sealed_key'] ) ) {
			return new Connection_Result( false, 'This site has no usable key.' );
		}
		$secret = Key_Store::open( (string) $s['sealed_key'], $this->enc_key );
		if ( null === $secret ) {
			return new Connection_Result( false, 'The stored key cannot be read (the site salts or AMALFI_KEY changed). An administrator must disconnect and connect again.' );
		}
		try {
			$token = Handoff_Assertion::token( (string) $s['kid'], $secret, (string) $s['connection_id'], (string) $s['base_url'], $wp_user_id, $page, $wp_site, $wp_login, ( $this->clock )(), ( $this->jti )() );
		} catch ( \InvalidArgumentException $e ) {
			return new Connection_Result( false, 'That link is not valid.' );
		} finally {
			sodium_memzero( $secret );
		}
		return new Connection_Result(
			true,
			'ok',
			array(
				'action'    => Handoff_Assertion::audience( (string) $s['base_url'] ),
				'assertion' => $token,
			)
		);
	}

	/**
	 * Phase 2: tell Amalfi that this WordPress user must no longer be handed off from this site
	 * (deleted, removed from the site, or no longer holding amalfi_handoff). Idempotent on Amalfi's
	 * side. data['error'] is Amalfi's error code ('' when it could not be reached).
	 */
	public function revoke_link( int $wp_user_id ): Connection_Result {
		if ( $wp_user_id < 1 ) {
			return new Connection_Result( false, 'No such user.', array( 'error' => 'invalid_request' ) );
		}
		$r = $this->call( 'POST', '/links/revoke', $this->json( array( 'wordpress_user_id' => (string) $wp_user_id ) ) );
		if ( ! $r['ok'] ) {
			return new Connection_Result( false, $r['message'], array( 'error' => $r['error'] ) );
		}
		return new Connection_Result( true, 'Link revoked.', array( 'revoked' => (int) ( $r['json']['revoked'] ?? 0 ) ) );
	}

	/** @return Connection_Result data['features'] is a list of {key,label,page}. */
	public function features(): Connection_Result {
		$r = $this->call( 'GET', '/features', null );
		if ( ! $r['ok'] ) {
			return new Connection_Result( false, $r['message'] );
		}
		return new Connection_Result( true, 'ok', array( 'features' => Menu_Builder::clean_features( $r['json']['features'] ?? null ) ) );
	}

	/** Ask for a NEW webhook secret. The caller stores it at once and drops it. */
	public function sync_secret(): Connection_Result {
		$s = $this->state();
		$r = $this->call( 'POST', '/sync/secret', '{}' );
		if ( ! $r['ok'] && 'conflict' === $r['error'] ) {
			// Another secret change overlapped. Nothing was issued. Retry once with a fresh assertion (new jti).
			( $this->sleep )( 750 );
			$r = $this->call( 'POST', '/sync/secret', '{}' );
		}
		if ( ! $r['ok'] ) {
			return new Connection_Result( false, $r['message'] );
		}
		$url    = (string) ( $r['json']['webhook_url'] ?? '' );
		$secret = (string) ( $r['json']['secret'] ?? '' );
		if ( Settings_Validator::webhook_url( (string) ( $s['base_url'] ?? '' ), (string) ( $s['division_id'] ?? '' ) ) !== $url || strlen( $secret ) < 32 ) {
			return new Connection_Result( false, 'Amalfi sent a webhook address or secret that does not look right. Nothing was changed.' );
		}
		return new Connection_Result( true, 'ok', array( 'webhook_url' => $url, 'secret' => $secret ) );
	}

	public function needs_rotation(): bool {
		$s   = $this->state();
		$now = ( $this->clock )();
		if ( 'active' !== ( $s['status'] ?? '' ) ) {
			return false;
		}
		// Amalfi's rotate-by date when we have it; else 90 days from when this key was made.
		return isset( $s['rotate_by'] ) ? $now >= (int) $s['rotate_by'] : ( $now - (int) ( $s['key_created_at'] ?? 0 ) ) > self::ROTATE_AFTER;
	}

	/** New key pair, proof of possession, signed with the current key (design 4.3). */
	public function rotate(): Connection_Result {
		$s = $this->state();
		if ( null === $this->enc_key || empty( $s['sealed_key'] ) ) {
			return new Connection_Result( false, 'No stored key to rotate.' );
		}
		$keypair = sodium_crypto_sign_keypair();
		$secret  = sodium_crypto_sign_secretkey( $keypair );
		$public  = sodium_crypto_sign_publickey( $keypair );
		sodium_memzero( $keypair );
		$url  = $s['base_url'] . '/api/v1/wp/keys/rotate';
		$body = $this->json(
			array(
				'public_key' => Jws::b64url( $public ),
				'pop'        => Client_Assertion::pop( $secret, $url, null, null, ( $this->clock )(), (string) $s['connection_id'] ),
			)
		);
		$r = $this->call( 'POST', '/keys/rotate', $body );
		if ( ! $r['ok'] || empty( $r['json']['kid'] ) || ! is_string( $r['json']['kid'] ) ) {
			sodium_memzero( $secret );
			return new Connection_Result( false, $r['ok'] ? 'Amalfi answered in an unexpected form. The old key is kept.' : $r['message'] );
		}
		$s['kid']            = $r['json']['kid'];
		$s['sealed_key']     = Key_Store::seal( $secret, $this->enc_key );
		$s['key_created_at'] = ( $this->clock )();
		$s['fingerprint']    = Fingerprint::of( $public );
		unset( $s['rotate_by'] ); // the next status check brings the new date.
		$this->store->save( $s );
		sodium_memzero( $secret );
		return new Connection_Result( true, 'Key rotated.' );
	}

	/**
	 * Tell Amalfi, then forget everything locally. Local state is cleared even if Amalfi is unreachable.
	 * Only a CONFIRMED (active) connection may stop sync; a pending one never asks (Amalfi refuses it).
	 */
	public function disconnect( bool $stop_sync ): Connection_Result {
		$s = $this->state();
		if ( empty( $s ) ) {
			// Amalfi was not asked, so this is no confirmation: an earlier disconnect may never have reached it.
			return new Connection_Result( true, 'Not connected.' );
		}
		$stop = $stop_sync && 'active' === ( $s['status'] ?? '' );
		$r    = $this->call( 'POST', '/disconnect', $this->json( array( 'stop_sync' => $stop ) ) );
		$this->store->clear();
		if ( ! $r['ok'] ) {
			if ( 'connection_revoked' === $r['error'] ) {
				return new Connection_Result( true, 'Disconnected. Amalfi had already revoked this connection.', array( 'server_confirmed' => true ) );
			}
			// data['server_confirmed'] stays unset: Amalfi was not told, so its links may still be live.
			return new Connection_Result( true, 'Disconnected here. Amalfi could not be reached; ask an Amalfi administrator to disconnect the site there too.' . ( $stop ? ' Amalfi did NOT replace the webhook secret: ask them to stop CiviCRM sync there, or replace the secret in Amalfi.' : '' ) );
		}
		$msg = 'Disconnected.';
		if ( ! $stop ) {
			$msg .= $stop_sync
				? ' Amalfi kept its webhook secret: replacing it is only possible once an Amalfi administrator has confirmed the connection.'
				: ' CiviCRM sync was left running.';
		} elseif ( array_key_exists( 'sync_stopped', $r['json'] ) ) {
			$err = $r['json']['sync_stop_error'] ?? null;
			if ( ! empty( $r['json']['sync_stopped'] ) ) {
				$msg .= ' Sync stopped: Amalfi replaced the webhook secret, so CiviCRM deliveries are refused from now on.';
			} else {
				$msg .= ' ' . $this->sync_stop_message( is_string( $err ) ? $err : '' );
			}
		} else {
			// An older Amalfi that does not report the outcome.
			$msg .= ' Amalfi was asked to stop CiviCRM sync but did not say whether it worked: check in Amalfi.';
		}
		return new Connection_Result( true, $msg, array( 'server_confirmed' => true ) );
	}

	/** Plain words for the fixed codes Amalfi gives when it did not stop sync. */
	private function sync_stop_message( string $code ): string {
		$map = array(
			'connection_pending'    => 'CiviCRM sync was NOT stopped: stopping it is only possible once an Amalfi administrator has confirmed the connection. The webhook secret is unchanged, so sync is still running.',
			'civicrm_not_connected' => 'CiviCRM sync was NOT stopped: CiviCRM is not set up for this campaign in Amalfi, so there was nothing to stop.',
			'unavailable'           => 'CiviCRM sync was NOT stopped: Amalfi could not do it just now. The webhook secret is unchanged, so sync is still running. Ask an Amalfi administrator to stop it, or try again.',
		);
		return $map[ $code ] ?? 'CiviCRM sync was NOT stopped (the webhook secret is unchanged, so sync is still running). Ask an Amalfi administrator to stop it.';
	}

	/* ---- internals ---- */

	private function set_status( string $status ): void {
		$s           = $this->state();
		$s['status'] = $status;
		$this->store->save( $s );
	}

	/** @return array{ok:bool,json:array<mixed>,error:string,message:string} */
	private function call( string $method, string $path, ?string $body ): array {
		$s = $this->state();
		if ( null === $this->enc_key || empty( $s['sealed_key'] ) || empty( $s['connection_id'] ) ) {
			return $this->fail( 'not_connected', 'This site is not connected.' );
		}
		$secret = Key_Store::open( (string) $s['sealed_key'], $this->enc_key );
		if ( null === $secret ) {
			return $this->fail( 'key_unreadable', 'The stored key cannot be read (the site salts or AMALFI_KEY changed). Disconnect and connect again with a new code.' );
		}
		$url   = $s['base_url'] . '/api/v1/wp' . $path;
		$send  = $body ?? '';
		$token = Client_Assertion::token( (string) $s['kid'], $secret, (string) $s['connection_id'], (string) $s['base_url'], $method, $url, $send, ( $this->clock )(), ( $this->jti )() );
		sodium_memzero( $secret );
		$headers = array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' );
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		$res = $this->http->request( $method, $url, $headers, $send );
		if ( 200 !== $res['status'] ) {
			$code = $this->error_code( $res['body'] );
			return $this->fail( $code, $this->error_message( $res, 'call' ) );
		}
		$j = json_decode( $res['body'], true );
		return is_array( $j ) ? array( 'ok' => true, 'json' => $j, 'error' => '', 'message' => '' ) : $this->fail( 'bad_response', 'Amalfi answered in an unexpected form.' );
	}

	/** @return array{ok:bool,json:array<mixed>,error:string,message:string} */
	private function fail( string $error, string $message ): array {
		return array( 'ok' => false, 'json' => array(), 'error' => $error, 'message' => $message );
	}

	private function error_code( string $body ): string {
		$j = json_decode( $body, true );
		return is_array( $j ) && isset( $j['error'] ) && is_string( $j['error'] ) ? $j['error'] : '';
	}

	/** Plain-language message for an error answer. Never includes the response body. */
	private function error_message( array $res, string $what ): string {
		$code = $this->error_code( $res['body'] );
		$map  = array(
			'invalid_code'       => 'Amalfi does not accept that code. It may be wrong, used or older than 15 minutes. Create a new one.',
			'site_mismatch'      => 'The site address does not match the one entered when the code was created.',
			'invalid_pop'        => 'Amalfi could not verify this site\'s key. Try again with a new code.',
			'invalid_request'    => 'Amalfi could not read the request.',
			'rate_limited'       => 'Too many attempts. Wait a little and try again.',
			'invalid_client'     => 'Amalfi does not accept this site\'s credential.',
			'replayed'           => 'Amalfi refused a repeated request. Try again.',
			'connection_pending' => 'Waiting for an Amalfi administrator to confirm the connection.',
			'connection_revoked' => 'This connection was revoked in Amalfi.',
			'unavailable'        => 'Amalfi is not available right now. Try again later.',
			'conflict'           => 'Sync was not set up because another change to the CiviCRM connection happened in Amalfi at the same moment. Nothing was changed on this site. Press Set up sync again.',
			'civicrm_not_connected' => 'CiviCRM is not set up for this campaign in Amalfi yet. An Amalfi administrator needs to add the CiviCRM connection for the campaign in Amalfi first, then try Set up sync again.',
		);
		if ( 0 === $res['status'] ) {
			return 'Could not reach Amalfi.';
		}
		return $map[ $code ] ?? 'Amalfi answered with an error (' . (int) $res['status'] . ').';
	}

	private function json( array $data ): string {
		return json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
	}
}
