<?php
/**
 * Wires the plugin into WordPress: options, admin menu, settings and status pages, actions.
 *
 * Every page and action requires `manage_options` and every form carries a nonce, except the
 * Phase 2 hand-off: its links are for holders of `amalfi_handoff` (roles the site administrator
 * picks; none by default), and its click handler checks the person, a nonce, the capability and,
 * on multisite, membership of the site (Handoff_Handler).
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	const OPTION_SETTINGS = 'amalfi_connect_settings';
	const TRANSIENT_FEAT  = 'amalfi_connect_features';
	const CAP             = 'manage_options';
	const SLUG            = 'amalfi-connect';
	const NONCE           = 'amalfi_connect_action';
	/** Phase 2: Amalfi's /connection answer (hand-off switch, clock), cached 5 minutes. */
	const TRANSIENT_HANDOFF = 'amalfi_connect_handoff';
	/** Phase 2: the roles the administrator chose for amalfi_handoff (re-applied on activation). */
	const OPTION_HANDOFF_ROLES = 'amalfi_connect_handoff_roles';
	const CRON_REVOKE          = 'amalfi_connect_retry_revocations';

	private static ?Plugin $instance = null;
	/** @var array<int,bool> sites whose revocation queue grew in this request */
	private array $revocation_sites = array();

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Activation does not call out to anyone: it only records defaults. The admin connects on purpose. */
	public static function activate(): void {
		if ( false === get_option( self::OPTION_SETTINGS, false ) ) {
			add_option( self::OPTION_SETTINGS, array( 'base_url' => Settings_Validator::DEFAULT_BASE_URL ), '', false );
		}
		// amalfi_handoff goes only to the roles an administrator chose (none until they do). Applied
		// even when none are chosen, so a role given the capability some other way while the plugin
		// was inactive loses it again.
		$chosen = get_option( self::OPTION_HANDOFF_ROLES, array() );
		self::apply_handoff_roles( is_array( $chosen ) ? $chosen : array() );
		if ( ! wp_next_scheduled( self::CRON_REVOKE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_REVOKE );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_REVOKE );
	}

	public function boot(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		foreach ( array( 'connect', 'refresh', 'install', 'sync', 'rotate', 'disconnect' ) as $a ) {
			add_action( 'admin_post_amalfi_connect_' . $a, array( $this, 'handle_' . $a ) );
		}
		add_action( 'admin_notices', array( $this, 'key_warnings' ) );

		// Phase 2: the click handler, on the SITE's own address (home_url), never wp-admin: Amalfi
		// checks the form's Origin against the connected site, and the admin address may be on
		// another host (www and apex, a separate admin host, a domain-mapped subsite).
		add_action( 'init', array( $this, 'maybe_handle_handoff' ), 99 );
		add_action( 'admin_post_amalfi_connect_roles', array( $this, 'handle_roles' ) );
		add_action( 'admin_post_amalfi_connect_revoke_retry', array( $this, 'handle_revoke_retry' ) );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 80 );
		add_shortcode( 'amalfi_link', array( $this, 'shortcode' ) );

		// Phase 2: revoke a person's Amalfination link when they stop being someone who may be handed off.
		$hooks = new Revocation_Hooks( new Wp_Revocation_Environment( $this ) );
		foreach ( Revocation_Hooks::HOOKS as $hook => $spec ) {
			add_action( $hook, array( $hooks, $spec[0] ), $spec[1], $spec[2] );
		}
		add_action( 'shutdown', array( $this, 'flush_revocations_at_shutdown' ) );
		add_action( self::CRON_REVOKE, array( $this, 'cron_revocations' ) );
		add_action(
			'admin_init',
			static function () {
				if ( ! wp_next_scheduled( self::CRON_REVOKE ) ) {
					wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_REVOKE );
				}
			}
		);
	}

	/* ---- collaborators ---- */

	/** The key that protects the stored private key, or null with no usable material (design 4.2). */
	public static function enc_key(): ?string {
		return Key_Store::derive_key(
			defined( 'AMALFI_KEY' ) ? (string) AMALFI_KEY : null,
			defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : '',
			defined( 'SECURE_AUTH_KEY' ) ? (string) SECURE_AUTH_KEY : ''
		);
	}

	public static function manager(): Connection_Manager {
		return new Connection_Manager( new Wp_Transport(), new Option_State_Store(), self::enc_key() );
	}

	public static function queue(): Revocation_Queue {
		return new Revocation_Queue( new Option_Row_Store( Revocation_Queue::PREFIX ) );
	}

	public static function audit(): Handoff_Audit {
		return new Handoff_Audit( new Option_Row_Store( Handoff_Audit::PREFIX ), self::queue() );
	}

	/** @return array<string,mixed> the user's own capabilities entry on the current site. */
	public static function user_caps_here( int $user_id ): array {
		global $wpdb;
		$caps = get_user_meta( $user_id, $wpdb->get_blog_prefix() . 'capabilities', true );
		return is_array( $caps ) ? $caps : array();
	}

	/** @return array<string,mixed> the current site's stored roles. */
	public static function roles_here(): array {
		global $wpdb;
		$roles = get_option( $wpdb->get_blog_prefix() . 'user_roles', array() );
		return is_array( $roles ) ? $roles : array();
	}

	/**
	 * May this user be handed off from the current site (Handoff_Capability::allowed): exists, a
	 * member on multisite, and holds amalfi_handoff from their OWN roles and capabilities. Not
	 * current_user_can(): a super admin passes that on every site, and filters can add it on the fly.
	 */
	public static function user_allowed( int $user_id ): bool {
		$exists = $user_id > 0 && false !== get_userdata( $user_id );
		return Handoff_Capability::allowed(
			$exists,
			is_multisite(),
			$exists && is_multisite() && is_user_member_of_blog( $user_id, get_current_blog_id() ),
			$exists ? self::user_caps_here( $user_id ) : array(),
			self::roles_here()
		);
	}

	public static function current_user_holds(): bool {
		return is_user_logged_in() && self::user_allowed( (int) get_current_user_id() );
	}

	/** The click handler's address: the site's front page with the page key and a nonce. */
	public static function handoff_endpoint(): string {
		return home_url( '/' );
	}

	/** @return array{base_url:string} */
	public function settings(): array {
		$s = get_option( self::OPTION_SETTINGS, array() );
		return array( 'base_url' => (string) ( is_array( $s ) ? ( $s['base_url'] ?? Settings_Validator::DEFAULT_BASE_URL ) : Settings_Validator::DEFAULT_BASE_URL ) );
	}

	/** @return array<int, array{key:string,label:string,page:string}> */
	public function features(): array {
		$m = self::manager();
		if ( 'active' !== $m->status() ) {
			return array();
		}
		$cached = get_transient( self::TRANSIENT_FEAT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$r        = $m->features();
		$features = $r->ok ? (array) $r->data['features'] : array();
		set_transient( self::TRANSIENT_FEAT, $features, ( $r->ok ? 5 : 1 ) * MINUTE_IN_SECONDS );
		return $features;
	}

	/** @return array<int, array{key:string,label:string,page:string}> the Amalfi pages this site links to now. */
	public function menu_items(): array {
		return Menu_Builder::items( self::manager()->status(), $this->features() );
	}

	/**
	 * Phase 2: Amalfi's /connection answer, cached 5 minutes (1 after a failure). `enabled` is true
	 * only when Amalfi said so; on any failure the Phase 1 link is used.
	 *
	 * @return array{enabled:bool,known:bool,server_time:?int,clock_skew:?int}
	 */
	public function handoff_info(): array {
		$none = array(
			'enabled'     => false,
			'known'       => false,
			'server_time' => null,
			'clock_skew'  => null,
		);
		$m = self::manager();
		if ( 'active' !== $m->status() ) {
			return $none;
		}
		$cached = get_transient( self::TRANSIENT_HANDOFF );
		if ( is_array( $cached ) && isset( $cached['enabled'], $cached['known'] ) ) {
			return array_merge( $none, $cached );
		}
		$r    = $m->refresh();
		$info = $r->ok ? array(
			'enabled'     => true === ( $r->data['handoff_enabled'] ?? null ),
			'known'       => true,
			'server_time' => $r->data['server_time'] ?? null,
			'clock_skew'  => $r->data['clock_skew'] ?? null,
		) : $none;
		set_transient( self::TRANSIENT_HANDOFF, $info, ( $r->ok ? 5 : 1 ) * MINUTE_IN_SECONDS );
		return $info;
	}

	/**
	 * Links for the current person: through the click handler for holders of amalfi_handoff, the
	 * Phase 1 link otherwise. No token is made here (Handoff_Links cannot sign).
	 *
	 * @return array<int, array{label:string,page:string,href:string,handoff:bool}>
	 */
	public function links_for_current_user(): array {
		$s = self::manager()->state();
		if ( empty( $s['connection_id'] ) || empty( $s['base_url'] ) ) {
			return array();
		}
		return Handoff_Links::links(
			$this->menu_items(),
			(string) $s['base_url'],
			(string) $s['connection_id'],
			self::handoff_endpoint(),
			self::current_user_holds(),
			'wp_create_nonce'
		);
	}

	/* ---- menu ---- */

	public function register_menu(): void {
		$manager = current_user_can( self::CAP );
		$holder  = self::current_user_holds();
		if ( $manager ) {
			add_menu_page( 'AmalfiNation', 'AmalfiNation', self::CAP, self::SLUG, array( $this, 'render_status' ), 'dashicons-megaphone', 58 );
			add_submenu_page( self::SLUG, 'AmalfiNation status', 'Status', self::CAP, self::SLUG, array( $this, 'render_status' ) );
			add_submenu_page( self::SLUG, 'AmalfiNation settings', 'Settings', self::CAP, self::SLUG . '-settings', array( $this, 'render_settings' ) );
		} elseif ( $holder ) {
			add_menu_page( 'AmalfiNation', 'AmalfiNation', Handoff_Capability::CAP, self::SLUG . '-links', array( $this, 'render_links' ), 'dashicons-megaphone', 58 );
			// The heading's own first item, so WordPress keeps the heading on the links page instead of
			// re-pointing it at the first hand-off link.
			add_submenu_page( self::SLUG . '-links', 'AmalfiNation', 'Links', Handoff_Capability::CAP, self::SLUG . '-links', array( $this, 'render_links' ) );
		} else {
			return;
		}
		$parent = $manager ? self::SLUG : self::SLUG . '-links';

		if ( $holder ) {
			// Each item is the site's own address with the page key and a nonce: the token is made on
			// the click. Added as a plain link entry (label escaped: WordPress prints it as given).
			global $submenu;
			foreach ( $this->links_for_current_user() as $link ) {
				$submenu[ $parent ][] = array( esc_html( $link['label'] ) . ' ↗', $manager ? self::CAP : Handoff_Capability::CAP, esc_url( $link['href'] ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
			return;
		}

		$m     = self::manager();
		$items = Menu_Builder::items( $m->status(), $this->features() );
		foreach ( $items as $item ) {
			$hook = add_submenu_page( self::SLUG, esc_html( $item['label'] ), esc_html( $item['label'] ) . ' ↗', self::CAP, self::SLUG . '-open-' . $item['page'], '__return_null' );
			if ( $hook ) {
				$page = $item['page'];
				add_action(
					'load-' . $hook,
					function () use ( $page ) {
						$this->open_amalfi( $page );
					}
				);
			}
		}
	}

	/** Send the browser to a whole Amalfi page. The URL comes from the stored, validated connection. */
	private function open_amalfi( string $page ): void {
		$this->guard();
		$s = self::manager()->state();
		if ( empty( $s['connection_id'] ) || empty( $s['base_url'] ) || 1 !== preg_match( Menu_Builder::PAGE_KEY, $page ) ) {
			wp_die( esc_html__( 'Not connected.', 'amalfi-connect' ), 400 );
		}
		// Phase 1 link (people without amalfi_handoff). Holders go through Handoff_Handler instead.
		$url = Menu_Builder::open_url( (string) $s['base_url'], (string) $s['connection_id'], $page );
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external Amalfi host, set by an administrator and validated as https.
		wp_redirect( esc_url_raw( $url ) );
		exit;
	}

	/* ---- warnings ---- */

	public function key_warnings(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, self::SLUG ) ) {
			return;
		}
		if ( ! defined( 'AMALFI_KEY' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( 'AMALFI_KEY is not set in wp-config.php. The connection key is protected with this site\'s salts instead. Add a long random AMALFI_KEY (see the plugin README) so a change of salts does not break the connection.' ) . '</p></div>';
		}
		if ( ( new Civi_Sync() )->available() && ! defined( 'CIVICRM_CRED_KEYS' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( 'CIVICRM_CRED_KEYS is not set in civicrm.settings.php. CiviCRM will store the sync secret as plain text in its database. Add credential keys before turning sync on.' ) . '</p></div>';
		}
	}

	/* ---- pages ---- */

	public function render_status(): void {
		$this->guard();
		$m      = self::manager();
		$s      = $m->state();
		$status = $m->status();
		$civi   = new Civi_Sync();
		$notice = isset( $_GET['amalfi_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['amalfi_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.

		echo '<div class="wrap"><h1>AmalfiNation status</h1>';
		if ( '' !== $notice ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		echo '<table class="widefat striped" style="max-width:720px"><tbody>';
		$this->row( 'Campaign', ! empty( $s['division_name'] ) ? (string) $s['division_name'] : 'Not connected' );
		$this->row( 'Amalfi address', $this->settings()['base_url'] );
		$labels = array(
			'none'    => 'Not connected',
			'pending' => 'Waiting for an Amalfi administrator to confirm',
			'active'  => 'Connected',
			'revoked' => 'Revoked in Amalfi',
		);
		$this->row( 'Connection', $labels[ $status ] ?? $status );
		if ( in_array( $status, array( 'pending', 'active' ), true ) ) {
			$this->row( 'Key words', (string) ( $s['fingerprint'] ?? '' ) );
		}
		if ( ! $civi->available() ) {
			$this->row( 'CiviCRM', 'Not found on this site. Sync needs CiviCRM in the same WordPress.' );
		} else {
			$this->row( 'CiviCRM extension', $civi->extension_status() );
			$target = $civi->describe_target();
			if ( null !== $target ) {
				$this->row( 'CiviCRM sends to', $target );
			}
			$h = $civi->health();
			$this->row( 'Sync queue', null === $h['pending'] ? 'Unknown' : sprintf( '%d waiting, %d failed', $h['pending'], $h['failed'] ) );
			$this->row( 'Sync job last ran', $this->job_time( $h ) );
		}
		$items = Menu_Builder::items( $status, $this->features() );
		$this->row( 'Menu links shown', $items ? implode( ', ', wp_list_pluck( $items, 'label' ) ) : 'None (not connected, or no features switched on)' );
		$warnings = $this->handoff_rows( $status );
		echo '</tbody></table>';
		foreach ( $warnings as $w ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $w ) . '</p></div>';
		}
		if ( 'pending' === $status ) {
			echo '<p>An Amalfi administrator of the campaign must now confirm this website in Amalfi (Settings, WordPress connection) by <strong>typing the six key words above</strong>. Give them the words only if you expect this connection. Then press <strong>Check connection</strong>.</p>';
		}
		echo '<p>';
		if ( in_array( $status, array( 'pending', 'active' ), true ) ) {
			$this->action_form( 'amalfi_connect_refresh', 'Check connection' );
		}
		if ( self::queue()->pending() ) {
			$this->action_form( 'amalfi_connect_revoke_retry', 'Send waiting link revocations now' );
		}
		echo '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-settings' ) ) . '">Settings</a></p></div>';
	}

	/** @param array{job_last_run:?string,job_last_run_epoch:?int} $h */
	private function job_time( array $h ): string {
		if ( null !== $h['job_last_run_epoch'] ) {
			return Civi_Sync::local_time( $h['job_last_run_epoch'], wp_timezone() );
		}
		// Text without a zone: say so rather than guess one.
		return null !== $h['job_last_run'] ? $h['job_last_run'] . ' (server time)' : 'Unknown or never';
	}

	private function row( string $label, string $value ): void {
		echo '<tr><th scope="row" style="width:220px">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
	}

	public function render_settings(): void {
		$this->guard();
		$m      = self::manager();
		$status = $m->status();
		$civi   = new Civi_Sync();
		$errs   = get_transient( 'amalfi_connect_errors_' . get_current_user_id() );
		delete_transient( 'amalfi_connect_errors_' . get_current_user_id() );

		echo '<div class="wrap"><h1>AmalfiNation settings</h1>';
		if ( is_array( $errs ) ) {
			foreach ( $errs as $e ) {
				echo '<div class="notice notice-error"><p>' . esc_html( (string) $e ) . '</p></div>';
			}
		}
		if ( 'none' === $status || 'revoked' === $status ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="amalfi_connect_connect" />';
			wp_nonce_field( self::NONCE, '_amalfi_nonce' );
			echo '<table class="form-table" role="presentation"><tbody>';
			echo '<tr><th scope="row"><label for="amalfi-code">Connection code</label></th><td><input id="amalfi-code" name="code" type="text" autocomplete="off" class="regular-text code" placeholder="AMC-..." /><p class="description">An Amalfi administrator creates this in Amalfi (Settings, WordPress connection). It works once and expires after 15 minutes.</p></td></tr>';
			echo '<tr><th scope="row"><label for="amalfi-base">Amalfi address</label></th><td><input id="amalfi-base" name="base_url" type="url" class="regular-text code" value="' . esc_attr( $this->settings()['base_url'] ) . '" /><p class="description">Leave as is unless Amalfination told you otherwise. https only.</p></td></tr>';
			echo '</tbody></table>';
			submit_button( 'Connect to Amalfi' );
			echo '</form>';
		} else {
			echo '<p>Connected to ' . esc_html( (string) ( $m->state()['division_name'] ?? '' ) ) . '.</p>';
		}

		if ( 'active' === $status ) {
			echo '<h2>CiviCRM sync</h2>';
			if ( $civi->available() ) {
				$this->action_form( 'amalfi_connect_install', 'Install the CiviCRM extension' );
				$this->action_form( 'amalfi_connect_sync', 'Set up sync (issues a new secret)' );
			} else {
				echo '<p>CiviCRM was not found in this WordPress, so sync cannot be set up here.</p>';
			}
			echo '<h2>Connection</h2>';
			$this->action_form( 'amalfi_connect_rotate', 'Rotate key' );
			$this->disconnect_form( $civi->available() );
		} elseif ( 'pending' === $status ) {
			echo '<p>Waiting for an Amalfi administrator to confirm. Key words to type in Amalfi: <strong>' . esc_html( (string) ( $m->state()['fingerprint'] ?? '' ) ) . '</strong></p>';
			$this->disconnect_form( false );
		}
		$this->handoff_roles_form();
		echo '</div>';
	}

	private function disconnect_form( bool $offer_stop_sync ): void {
		echo '<form method="post" style="margin-top:1em" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="amalfi_connect_disconnect" />';
		wp_nonce_field( self::NONCE, '_amalfi_nonce' );
		if ( $offer_stop_sync ) {
			echo '<label><input type="checkbox" name="stop_sync" value="1" /> Also stop CiviCRM sync (replaces the webhook secret in Amalfi)</label><br />';
		}
		submit_button( 'Disconnect', 'delete', 'submit', false );
		echo '</form>';
	}

	private function action_form( string $action, string $label ): void {
		echo '<form method="post" style="display:inline-block;margin-right:1em" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		wp_nonce_field( self::NONCE, '_amalfi_nonce' );
		submit_button( $label, 'secondary', 'submit', false );
		echo '</form>';
	}

	/* ---- Phase 2: one-click hand-off ---- */

	/** Status rows for the hand-off. @return string[] warnings to show under the table. */
	private function handoff_rows( string $status ): array {
		$chosen = $this->handoff_roles_now();
		$this->row( 'Roles allowed one-click sign-in', $chosen ? implode( ', ', $chosen ) : 'None chosen (Settings)' );
		$warnings = array();
		if ( is_multisite() && ! self::network_active() ) {
			$warnings[] = 'This plugin is not network-activated. On a multisite network, a user deleted or changed from the network admin while the plugin is not loaded there is not reported to Amalfi at once; the hourly check on this site catches it later. Network-activate the plugin so revocations happen straight away.';
		}
		if ( 'active' === $status ) {
			$info = $this->handoff_info();
			if ( ! $info['known'] ) {
				$this->row( 'One-click sign-in', 'Unknown: Amalfi could not be asked just now. Links use the ordinary Amalfi sign-in.' );
			} else {
				$this->row( 'One-click sign-in', $info['enabled'] ? 'On (switched on in Amalfi for this website)' : 'Off in Amalfi. Links use the ordinary Amalfi sign-in. A campaign Admin can switch it on in Amalfi.' );
			}
			if ( null !== $info['clock_skew'] ) {
				$warning = Handoff_Status::clock_warning( (int) $info['clock_skew'] );
				$this->row( 'Clock', '' === $warning ? 'In step with Amalfi' : sprintf( 'Off by %d seconds', abs( (int) $info['clock_skew'] ) ) );
				if ( '' !== $warning ) {
					$warnings[] = $warning;
				}
			}
		}
		$waiting = self::queue()->pending();
		if ( $waiting ) {
			$errors = array_unique( array_filter( wp_list_pluck( $waiting, 'error' ) ) );
			$this->row(
				'Link revocations waiting',
				sprintf(
					'%d WordPress user(s) whose Amalfi link could not be revoked yet; retried every hour.%s',
					count( $waiting ),
					$errors ? ' Last error: ' . implode( ', ', $errors ) . '.' : ''
				)
			);
			if ( in_array( 'not_connected', $errors, true ) ) {
				$warnings[] = 'Some Amalfi links could not be revoked because this site was disconnected without Amalfi confirming it. Ask an Amalfi administrator of the campaign to disconnect this website in Amalfi (that revokes every link), then these entries clear when the site connects again or the plugin is uninstalled.';
			}
		} else {
			$this->row( 'Link revocations waiting', 'None' );
		}
		return $warnings;
	}

	private static function network_active(): bool {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active_for_network( plugin_basename( AMALFI_CONNECT_FILE ) );
	}

	/** @return string[] roles that hold amalfi_handoff now. */
	private function handoff_roles_now(): array {
		$out = array();
		foreach ( wp_roles()->roles as $role => $def ) {
			if ( ! empty( $def['capabilities'][ Handoff_Capability::CAP ] ) ) {
				$out[] = (string) $role;
			}
		}
		return $out;
	}

	/** Give amalfi_handoff to exactly these roles (taking it from the rest fires the revocations). */
	private static function apply_handoff_roles( array $chosen ): void {
		$plan = Handoff_Capability::plan( $chosen, wp_roles()->roles );
		foreach ( $plan['add'] as $role ) {
			$r = get_role( $role );
			if ( $r ) {
				$r->add_cap( Handoff_Capability::CAP );
			}
		}
		foreach ( $plan['remove'] as $role ) {
			$r = get_role( $role );
			if ( $r ) {
				$r->remove_cap( Handoff_Capability::CAP );
			}
		}
	}

	private function handoff_roles_form(): void {
		$now = array_flip( $this->handoff_roles_now() );
		echo '<h2>One-click sign-in to Amalfi</h2>';
		echo '<p>People in the roles you tick see the Amalfi links (admin menu, toolbar, and the <code>[amalfi_link page="..."]</code> shortcode). When a campaign Admin has switched one-click sign-in on in Amalfi, a click opens the page already signed in (after a one-time link with Google or Microsoft on each browser); otherwise it opens the ordinary Amalfi sign-in. Nobody is ticked until you choose. Unticking a role, removing someone from the site or deleting them revokes their Amalfi link.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="amalfi_connect_roles" />';
		wp_nonce_field( self::NONCE, '_amalfi_nonce' );
		echo '<fieldset>';
		foreach ( wp_roles()->roles as $role => $def ) {
			echo '<label style="display:block"><input type="checkbox" name="handoff_roles[]" value="' . esc_attr( (string) $role ) . '"' . checked( isset( $now[ $role ] ), true, false ) . ' /> ' . esc_html( translate_user_role( (string) ( $def['name'] ?? $role ) ) ) . '</label>';
		}
		echo '</fieldset>';
		submit_button( 'Save one-click sign-in roles', 'secondary' );
		echo '</form>';
	}

	public function handle_roles(): void {
		$this->guard_post();
		$posted = isset( $_POST['handoff_roles'] ) && is_array( $_POST['handoff_roles'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['handoff_roles'] ) ) : array();
		$known  = array_keys( wp_roles()->roles );
		$chosen = array_values( array_intersect( $posted, $known ) );
		update_option( self::OPTION_HANDOFF_ROLES, $chosen, false );
		self::apply_handoff_roles( $chosen );
		$this->back( self::SLUG . '-settings' );
	}

	public function handle_revoke_retry(): void {
		$this->guard_post();
		$r = $this->flush_revocations();
		$this->back( self::SLUG, sprintf( 'Link revocations: %d sent, %d done, %d still waiting.', $r['sent'], $r['done'], $r['kept'] ) );
	}

	/**
	 * Front-end requests carrying ?amalfi_handoff=<page>: the click. Served from home_url(), so the
	 * page that posts the token has the connected site's own origin.
	 */
	public function maybe_handle_handoff(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the handler verifies the nonce.
		if ( is_admin() || ! isset( $_GET[ Handoff_Handler::PAGE_PARAM ] ) ) {
			return;
		}
		$this->handle_handoff();
	}

	/** The click: Handoff_Handler decides; the token is made only here. */
	public function handle_handoff(): void {
		$handler = new Handoff_Handler(
			new Wp_Handoff_Environment( $this ),
			static function ( int $user_id, string $login, string $page, string $site ): Connection_Result {
				$r = self::manager()->handoff_form( $user_id, $login, $page, $site );
				if ( $r->ok ) {
					// Remember who was handed off, so the hourly audit can re-check them.
					self::audit()->record( $user_id );
				}
				return $r;
			}
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the handler verifies the nonce.
		$query = wp_unslash( $_GET );
		$res   = $handler->handle( is_array( $query ) ? $query : array() );
		status_header( $res->status );
		foreach ( $res->headers as $name => $value ) {
			if ( 'Location' === $name ) {
				$value = esc_url_raw( $value ); // the stored, https-validated Amalfi address.
			}
			header( $name . ': ' . str_replace( array( "\r", "\n" ), '', $value ), true );
		}
		echo $res->body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped by Handoff_Handler.
		exit;
	}

	/** The holder's own page (people without manage_options): just the links. */
	public function render_links(): void {
		if ( ! self::current_user_holds() ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'amalfi-connect' ), 403 );
		}
		echo '<div class="wrap"><h1>AmalfiNation</h1>';
		$links = $this->links_for_current_user();
		if ( ! $links ) {
			echo '<p>No Amalfi pages are available from this website right now.</p></div>';
			return;
		}
		echo '<ul>';
		foreach ( $links as $link ) {
			echo '<li><a style="display:block;min-height:24px;padding:8px 0" href="' . esc_url( $link['href'] ) . '">' . esc_html( $link['label'] ) . ' ↗</a></li>';
		}
		echo '</ul></div>';
	}

	private function may_see_links(): bool {
		return is_user_logged_in() && ( self::current_user_holds() || current_user_can( self::CAP ) );
	}

	/** Toolbar node with the links, for people who never open wp-admin. */
	public function admin_bar( $bar ): void {
		if ( ! is_object( $bar ) || ! $this->may_see_links() ) {
			return;
		}
		$links = $this->links_for_current_user();
		if ( ! $links ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'amalfi-connect',
				'title' => esc_html( 'AmalfiNation' ),
				'href'  => false,
			)
		);
		foreach ( $links as $link ) {
			$bar->add_node(
				array(
					'id'     => 'amalfi-connect-' . $link['page'],
					'parent' => 'amalfi-connect',
					'title'  => esc_html( $link['label'] ),
					'href'   => esc_url( $link['href'] ),
				)
			);
		}
	}

	/**
	 * [amalfi_link page="doorknocking"]Door knocking[/amalfi_link]: a link for signed-in people
	 * who may use it, nothing for anyone else. The link carries a nonce, never a token.
	 *
	 * @param mixed $atts
	 */
	public function shortcode( $atts, $content = null ): string {
		if ( ! $this->may_see_links() ) {
			return '';
		}
		$atts = shortcode_atts( array( 'page' => '' ), is_array( $atts ) ? $atts : array(), 'amalfi_link' );
		foreach ( $this->links_for_current_user() as $link ) {
			if ( $link['page'] === $atts['page'] ) {
				$text = is_string( $content ) && '' !== trim( $content ) ? wp_strip_all_tags( $content ) : $link['label'];
				return '<a class="amalfi-connect-link" href="' . esc_url( $link['href'] ) . '">' . esc_html( $text ) . '</a>';
			}
		}
		return '';
	}

	/** Revocation_Hooks queued someone on this site: send at the end of the request. */
	public function revocations_touched( int $site_id ): void {
		$this->revocation_sites[ $site_id ] = true;
	}

	public function flush_revocations_at_shutdown(): void {
		foreach ( array_keys( $this->revocation_sites ) as $site_id ) {
			$switched = is_multisite() && (int) $site_id !== (int) get_current_blog_id();
			if ( $switched ) {
				switch_to_blog( (int) $site_id );
			}
			try {
				$this->flush_revocations( Revocation_Queue::AT_SHUTDOWN, 5.0 );
			} catch ( \Throwable $e ) {
				// Kept in the queue; cron retries and the status page shows it.
				unset( $e );
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
		$this->revocation_sites = array();
	}

	/**
	 * Hourly (WordPress passes no useful argument to a cron action): re-check everyone handed off
	 * from this site, then drain the queue until it is empty or the time budget is spent.
	 */
	public function cron_revocations(): void {
		if ( 'active' === self::manager()->status() ) {
			self::audit()->run( array( self::class, 'user_allowed' ) );
		}
		$this->flush_revocations();
	}

	/** @return array{sent:int,done:int,kept:int} */
	public function flush_revocations( int $limit = PHP_INT_MAX, float $budget = Revocation_Queue::BUDGET_SECONDS ): array {
		$queue = self::queue();
		if ( ! $queue->pending() ) {
			return array(
				'sent' => 0,
				'done' => 0,
				'kept' => 0,
			);
		}
		$m = self::manager();
		return $queue->flush(
			static function ( int $user_id ) use ( $m ): Connection_Result {
				return $m->revoke_link( $user_id );
			},
			$limit,
			$budget
		);
	}

	/* ---- actions ---- */

	private function guard(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'amalfi-connect' ), 403 );
		}
	}

	private function guard_post(): void {
		$this->guard();
		check_admin_referer( self::NONCE, '_amalfi_nonce' );
	}

	private function back( string $page, string $notice = '' ): void {
		$args = array( 'page' => $page );
		if ( '' !== $notice ) {
			$args['amalfi_notice'] = $notice;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private function fail_back( string $page, string $message ): void {
		set_transient( 'amalfi_connect_errors_' . get_current_user_id(), array( $message ), MINUTE_IN_SECONDS );
		$this->back( $page );
	}

	public function handle_connect(): void {
		$this->guard_post();
		$base = Settings_Validator::normalise_base_url( isset( $_POST['base_url'] ) ? sanitize_text_field( wp_unslash( $_POST['base_url'] ) ) : '' );
		if ( null === $base ) {
			$this->fail_back( self::SLUG . '-settings', 'The Amalfi address must be an https address with no path, user name or password.' );
		}
		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		update_option( self::OPTION_SETTINGS, array( 'base_url' => $base ), false );
		delete_transient( self::TRANSIENT_FEAT );
		delete_transient( self::TRANSIENT_HANDOFF );
		$r = self::manager()->connect(
			$base,
			$code,
			home_url(),
			array(
				'plugin'    => AMALFI_CONNECT_VERSION,
				'wordpress' => get_bloginfo( 'version' ),
				'civicrm'   => $this->civicrm_version(),
			)
		);
		if ( ! $r->ok ) {
			$this->fail_back( self::SLUG . '-settings', $r->message );
		}
		$this->back( self::SLUG, $r->message );
	}

	private function civicrm_version(): string {
		return ( new Civi_Sync() )->available() && class_exists( '\CRM_Utils_System' ) ? (string) \CRM_Utils_System::version() : '';
	}

	public function handle_refresh(): void {
		$this->guard_post();
		delete_transient( self::TRANSIENT_FEAT );
		delete_transient( self::TRANSIENT_HANDOFF );
		$r = self::manager()->refresh();
		$m = self::manager();
		if ( $m->needs_rotation() ) {
			$m->rotate();
		}
		$this->back( self::SLUG, $r->message );
	}

	public function handle_install(): void {
		$this->guard_post();
		$r = ( new Civi_Sync() )->install_extension();
		$this->back( self::SLUG, $r['message'] );
	}

	/** Ask Amalfi for a new webhook secret and give it straight to the CiviCRM extension. */
	public function handle_sync(): void {
		$this->guard_post();
		$civi = new Civi_Sync();
		if ( ! $civi->available() || 'installed' !== $civi->extension_status() ) {
			$this->back( self::SLUG, 'Install the CiviCRM extension first.' );
		}
		$r = self::manager()->sync_secret();
		if ( ! $r->ok ) {
			$this->back( self::SLUG, $r->message );
		}
		$cfg = $civi->configure( (string) $r->data['webhook_url'], (string) $r->data['secret'] );
		unset( $r );
		$this->back( self::SLUG, $cfg['message'] );
	}

	public function handle_rotate(): void {
		$this->guard_post();
		$r = self::manager()->rotate();
		$this->back( self::SLUG, $r->message );
	}

	public function handle_disconnect(): void {
		$this->guard_post();
		$stop = ! empty( $_POST['stop_sync'] );
		$r    = self::manager()->disconnect( $stop );
		delete_transient( self::TRANSIENT_FEAT );
		delete_transient( self::TRANSIENT_HANDOFF );
		if ( ! empty( $r->data['server_confirmed'] ) ) {
			// Amalfi confirmed: the disconnect revoked every link of the connection there.
			self::queue()->clear();
			self::audit()->forget_all();
		}
		// Otherwise the waiting revocations stay, and the status page says Amalfi was never told.
		$msg  = $r->message;
		if ( $stop ) {
			// Best effort, and whatever Amalfi said: stop the extension sending from this side too.
			try {
				$off  = ( new Civi_Sync() )->stop_sending();
				$msg .= ' ' . $off['message'];
			} catch ( \Throwable $e ) {
				$msg .= ' Could not switch the CiviCRM extension off: do it in CiviCRM (Administer > System Settings > Amalfination Webhook).';
			}
		}
		$this->back( self::SLUG, $msg );
	}
}
