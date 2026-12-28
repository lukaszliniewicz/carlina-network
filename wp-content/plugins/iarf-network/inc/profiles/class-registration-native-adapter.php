<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-visibility.php';
require_once __DIR__ . '/class-registration-privacy.php';
require_once __DIR__ . '/class-address-confirmation.php';

/** Keeps account creation on the Native BuddyPress activation path. */
final class IARF_Registration_Native_Adapter {
	/** Consent key a registration form may declare to start the Network digest. */
	public const DIGEST_CONSENT = 'network_digest';
	/** Cadence a ticked digest consent selects; members change it in their settings. */
	public const DIGEST_FREQUENCY = 'weekly';

	private $policy_reader;
	/** Verdicts per stored hash for this request: a sign-up compares its password with the same hash several times. @var array<string,bool> */
	private array $password_verdicts = [];

	/** Optional read collaborator is a fixture seam; construction performs no I/O. */
	public function __construct( ?callable $policy_reader = null ) {
		$this->policy_reader = $policy_reader;
	}

	public function available(): bool {
		return function_exists( 'is_multisite' ) && ! is_multisite()
			&& class_exists( 'BP_Signup' ) && function_exists( 'bp_core_activate_signup' )
			&& function_exists( 'wp_hash_password' ) && function_exists( 'wp_check_password' );
	}

	public function preflight(): true|WP_Error {
		if ( ! $this->available() || ! $this->subscriber_role_is_safe() ) {
			return $this->unavailable();
		}
		$policy = $this->current_policy();
		return is_wp_error( $policy ) ? $policy : true;
	}

	/** Values have already passed the active form and profile validators. */
	public function create_signup( array $account, array $native_values, array $consents, string $attempt_hash, string $schema_revision, bool $confirm_address = false ): int|WP_Error {
		if ( ! $this->available() || ! $this->valid_identity( $account, $attempt_hash, $schema_revision ) || count( $native_values ) > 128 ) {
			return $this->unavailable();
		}
		$policy = $this->current_policy();
		if ( is_wp_error( $policy ) ) {
			return $policy;
		}
		if ( ! $this->subscriber_role_is_safe() ) {
			return $this->unavailable();
		}
		$meta = [
			'sent_date' => '0000-00-00 00:00:00',
			'count_sent' => 0,
			'password' => wp_hash_password( $account['password'] ),
			'iarf_registration_attempt' => $attempt_hash,
			'iarf_registration_schema_revision' => $schema_revision,
			'iarf_registration_consents' => $consents,
			'iarf_registration_recorded_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'iarf_registration_policy' => $policy,
			'iarf_registration_address_check' => $confirm_address,
		];
		foreach ( $consents as $key => $consent ) {
			if ( ! is_string( $key ) || ! is_bool( $consent ) ) {
				return $this->unavailable();
			}
		}
		$levels = IARF_Profile_Visibility::default_levels( array_keys( $native_values ) );
		if ( null === $levels ) {
			return $this->unavailable();
		}
		foreach ( $native_values as $id => $value ) {
			if ( ! is_int( $id ) || $id <= 0 || ( ! is_scalar( $value ) && ! is_array( $value ) ) ) {
				return $this->unavailable();
			}
			$meta[ 'field_' . $id ] = $value;
			if ( isset( $levels[ $id ] ) ) {
				$meta[ 'field_' . $id . '_visibility' ] = $levels[ $id ];
			}
		}
		$meta['profile_field_ids'] = implode( ',', array_keys( $native_values ) );
		// The time a consent was given, and the revision of the form whose text the member accepted.
		$meta['iarf_consent_records'] = [];
		foreach ( $consents as $consent_key => $accepted ) {
			if ( true === $accepted ) {
				$meta['iarf_consent_records'][ $consent_key ] = [
					'accepted_at' => $meta['iarf_registration_recorded_at'],
					'form_revision' => $schema_revision,
				];
			}
		}
		if ( array_key_exists( 'newsletter', $consents ) ) {
			$meta['iarf_newsletter_subscribed'] = $consents['newsletter'];
			$meta['iarf_newsletter_registration_consent'] = [
				'subscribed' => $consents['newsletter'],
				'source' => 'network_registration',
				'recorded_at' => $meta['iarf_registration_recorded_at'],
				'version' => 1,
			];
		}
		try {
			$id = BP_Signup::add( [
				'user_login' => $account['username'],
				'user_email' => $account['email'],
				'activation_key' => wp_generate_password( 32, false ),
				'meta' => $meta,
			] );
			if ( ! is_numeric( $id ) || (int) $id <= 0 ) {
				return $this->incomplete();
			}
			$signup = $this->read_owned_signup( (int) $id, $account, $attempt_hash, $schema_revision );
			if ( is_wp_error( $signup ) || $signup->active || $signup->meta !== $meta ) {
				return $this->incomplete();
			}
			return (int) $id;
		} catch ( Throwable $error ) {
			return $this->incomplete();
		}
	}

	/** Recover identity after a lost post-insert checkpoint, never create again. */
	public function find_owned_signup( array $account, string $attempt_hash, string $schema_revision ): int|null|WP_Error {
		if ( ! $this->available() || ! $this->valid_identity( $account, $attempt_hash, $schema_revision ) ) {
			return $this->unavailable();
		}
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			$wpdb->last_error = '';
			$table = buddypress()->members->table_name_signups;
			$ids = $this->read_signup_ids( $table, $attempt_hash );
			if ( ! $this->native_database_is_clean() || count( $ids ) > 1 ) {
				return $this->incomplete();
			}
			if ( [] === $ids ) {
				return null;
			}
			$id = (int) $ids[0];
			$signup = $this->read_owned_signup( $id, $account, $attempt_hash, $schema_revision );
			return is_wp_error( $signup ) ? $signup : $id;
		} catch ( Throwable $error ) {
			return $this->incomplete();
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Run a Native SELECT and refresh wpdb diagnostics.
	 * @phpstan-impure
	 */
	private function read_signup_ids( string $table, string $attempt_hash ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SELECT signup_id FROM %i WHERE meta LIKE %s ORDER BY signup_id LIMIT 2', $table, '%' . $wpdb->esc_like( $attempt_hash ) . '%' ) );
	}

	private function native_database_is_clean(): bool {
		global $wpdb;
		return is_string( $wpdb->last_error ) && '' === $wpdb->last_error;
	}

	/** @return BP_Signup|WP_Error Private Native data; never project to REST. */
	public function read_owned_signup( int $signup_id, array $account, string $attempt_hash, string $schema_revision ): BP_Signup|WP_Error {
		if ( ! $this->available() || $signup_id <= 0 || ! $this->valid_identity( $account, $attempt_hash, $schema_revision ) ) {
			return $this->unavailable();
		}
		try {
			wp_cache_delete( $signup_id, 'bp_signups' );
			$signup = new BP_Signup( $signup_id );
			if ( (int) $signup->id !== $signup_id
				|| $signup->user_login !== $account['username']
				|| 0 !== strcasecmp( (string) $signup->user_email, $account['email'] )
				|| ( $signup->meta['iarf_registration_attempt'] ?? null ) !== $attempt_hash
				|| ( $signup->meta['iarf_registration_schema_revision'] ?? null ) !== $schema_revision
				|| ! is_string( $signup->meta['password'] ?? null )
				|| '' === $signup->activation_key
			) {
				return $this->incomplete();
			}
			if ( ! $this->password_matches( $account['password'], $signup->meta['password'] ) ) {
				return $this->password_changed();
			}
			if ( is_wp_error( IARF_Registration_Policy::from_signup_meta( $signup->meta ) ) ) {
				return $this->incomplete();
			}
			return $signup;
		} catch ( Throwable $error ) {
			return $this->incomplete();
		}
	}

	public function activate( int $signup_id, array $account, array $consents, string $attempt_hash, string $schema_revision, string $display_name = '' ): int|WP_Error {
		$signup = $this->read_owned_signup( $signup_id, $account, $attempt_hash, $schema_revision );
		if ( is_wp_error( $signup ) ) {
			return $signup;
		}
		$policy = IARF_Registration_Policy::from_signup_meta( $signup->meta );
		if ( is_wp_error( $policy ) ) {
			return $this->incomplete();
		}
		if ( $signup->active ) {
			return $this->owned_account( $signup_id, $account, $attempt_hash, $schema_revision );
		}
		if ( ! $this->subscriber_role_is_safe() ) {
			return $this->incomplete();
		}
		// Native activation must never be allowed to attach to an unrelated account.
		if ( username_exists( $account['username'] ) || email_exists( $account['email'] ) ) {
			return $this->incomplete();
		}
		$address_check = true === ( $signup->meta['iarf_registration_address_check'] ?? false );
		$created_user_id = 0;
		$blocked_welcome = null;
		$pending = static function( $meta, $user, $update, $userdata ) use ( $account, $attempt_hash, $schema_revision, $policy, $address_check, &$created_user_id ) {
			if ( ! $update && $user->user_login === $account['username'] && 0 === strcasecmp( (string) $user->user_email, $account['email'] ) ) {
				$created_user_id = (int) $user->ID;
				// At the front, because these are written in order and the access policy has added a status by now: whoever hears
				// of the approval must see that the sign-up is not finished.
				$meta = [ 'iarf_registration_incomplete' => '1' ] + $meta;
				$meta['iarf_registration_approval_mode'] = $policy['approval_mode'];
				$meta['iarf_approval_status'] = 'manual' === $policy['approval_mode'] ? 'pending' : 'approved';
				$meta['iarf_registration_attempt'] = $attempt_hash;
				$meta['iarf_registration_schema_revision'] = $schema_revision;
			if ( $address_check ) {
				$meta = array_merge( $meta, IARF_Address_Confirmation::pending_meta( $policy['notifications'] ) );
			}
			}
			return $meta;
		};
		$no_admin_mail = static fn() => false;
		$mark_welcome = static function( $email, $type, $to ) use ( &$created_user_id, &$blocked_welcome ) {
			if ( 'core-user-activation' === $type && is_int( $to ) && $to === $created_user_id && $created_user_id > 0 ) {
				$blocked_welcome = $email;
			}
		};
		$hold_welcome = static function( $result, $email ) use ( &$blocked_welcome ) {
			return $email === $blocked_welcome
				? new WP_Error( 'registration_pending', 'The account is pending approval.' ) : $result;
		};
		$hold_wp_welcome = static function( $result, $attributes ) use ( &$blocked_welcome, $account ) {
			if ( null !== $blocked_welcome ) {
				foreach ( (array) ( $attributes['to'] ?? [] ) as $to ) {
					if ( is_string( $to ) && 0 === strcasecmp( trim( $to ), $account['email'] ) ) {
						return true;
					}
				}
			}
			return $result;
		};
		$hold_native_welcome = 'manual' === $policy['approval_mode'] || 'none' === $policy['notifications'] || $address_check;
		$hold_native_admin_mail = in_array( $policy['notifications'], [ 'review', 'none' ], true );
		$root_blog_id = function_exists( 'bp_get_root_blog_id' ) ? (int) bp_get_root_blog_id() : 0;
		$current_blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$root_role_hook = 'blog_option_default_role';
		$root_role = static function( $role, $blog_id ) use ( $root_blog_id ) {
			return $root_blog_id > 0 && (int) $blog_id === $root_blog_id ? 'subscriber' : $role;
		};
		$default_role = static fn( $role ) => 'subscriber';
		add_filter( 'option_default_role', $default_role, PHP_INT_MAX, 1 );
		if ( $root_blog_id > 0 && $current_blog_id > 0 && $root_blog_id !== $current_blog_id ) {
			add_filter( $root_role_hook, $root_role, PHP_INT_MAX, 2 );
		}
		add_filter( 'insert_user_meta', $pending, PHP_INT_MAX, 4 );
		if ( $hold_native_admin_mail ) {
			add_filter( 'bp_core_send_user_registration_admin_notification', $no_admin_mail, PHP_INT_MAX );
		}
		if ( $hold_native_welcome ) {
			add_action( 'bp_send_email', $mark_welcome, PHP_INT_MAX, 3 );
			add_filter( 'bp_email_validate', $hold_welcome, PHP_INT_MAX, 2 );
			add_filter( 'pre_wp_mail', $hold_wp_welcome, PHP_INT_MAX, 2 );
		}
		// Under manual approval the newsletter waits for the administrator; see the approval hook.
		$holds_newsletter = 'manual' === ( $policy['approval_mode'] ?? '' ) || $address_check;
		try {
			// An absent newsletter choice cannot become a provider opt-in through
			// WordPress user callbacks. The existing wrapper preserves other records.
			$result = IARF_BuddyPress_Field_Adapter::with_native_wordpress_setters(
				static fn() => IARF_Registration_Newsletter_Service::activate_signup( $signup->activation_key, [
					'email' => $account['email'],
					'name' => $display_name,
					'subscribed' => ! $holds_newsletter && ( $consents['newsletter'] ?? false ) === true,
					'recorded_at' => $signup->meta['iarf_registration_recorded_at'],
				], $policy['newsletter_integration'] )
			);
			if ( is_wp_error( $result ) || ! is_numeric( $result ) || (int) $result <= 0 ) {
				return $this->incomplete();
			}
			$owned = $this->owned_account( $signup_id, $account, $attempt_hash, $schema_revision );
			if ( ! is_int( $owned ) || (int) $result !== $owned ) {
				return $this->incomplete();
			}
			$this->apply_digest_consent( $owned, $consents );
			$this->record_consents( $owned, $signup->meta['iarf_consent_records'] ?? [] );
			if ( $holds_newsletter && ( $consents['newsletter'] ?? false ) === true ) {
				update_user_meta( $owned, 'iarf_newsletter_intent', [ 'subscribed' => true, 'recorded_at' => $signup->meta['iarf_registration_recorded_at'] ] );
			}
			return $owned;
		} catch ( Throwable $error ) {
			return $this->incomplete();
		} finally {
			remove_filter( 'option_default_role', $default_role, PHP_INT_MAX );
			if ( $root_blog_id > 0 && $current_blog_id > 0 && $root_blog_id !== $current_blog_id ) {
				remove_filter( $root_role_hook, $root_role, PHP_INT_MAX );
			}
			remove_filter( 'insert_user_meta', $pending, PHP_INT_MAX );
			if ( $hold_native_admin_mail ) {
				remove_filter( 'bp_core_send_user_registration_admin_notification', $no_admin_mail, PHP_INT_MAX );
			}
			if ( $hold_native_welcome ) {
				remove_action( 'bp_send_email', $mark_welcome, PHP_INT_MAX );
				remove_filter( 'bp_email_validate', $hold_welcome, PHP_INT_MAX );
				remove_filter( 'pre_wp_mail', $hold_wp_welcome, PHP_INT_MAX );
			}
		}
	}

	/**
	 * Start the Network digest for a new account whose form choice was ticked.
	 *
	 * Only an explicit `true` counts; an absent or unticked choice keeps the
	 * default (no digest). The account already exists, so a failure here is
	 * swallowed: the member can still turn the digest on in their settings.
	 * Digests skip accounts awaiting approval, so nothing is sent before then.
	 */
	private function record_consents( int $user_id, array $records ): void {
		if ( [] !== $records ) {
			update_user_meta( $user_id, 'iarf_consent_records', $records );
		}
	}

	private function apply_digest_consent( int $user_id, array $consents ): void {
		if ( true !== ( $consents[ self::DIGEST_CONSENT ] ?? null )
			|| ! function_exists( 'iarf_notification_get_preferences' )
			|| ! function_exists( 'iarf_notification_apply_preferences_update' )
		) {
			return;
		}
		try {
			$preferences = iarf_notification_get_preferences( $user_id, false );
			$preferences = iarf_notification_apply_preferences_update( $preferences, [ 'network_digest_frequency' => self::DIGEST_FREQUENCY ] );
			update_user_meta( $user_id, defined( 'IARF_NOTIFICATION_PREFERENCES_META_KEY' ) ? IARF_NOTIFICATION_PREFERENCES_META_KEY : 'iarf_notification_prefs', $preferences );
		} catch ( Throwable $error ) {
			return;
		}
	}

	/** Read-only recovery checks. Credentials and approval are never reset. */
	public function owned_account( int $signup_id, array $account, string $attempt_hash, string $schema_revision ): int|WP_Error {
		$signup = $this->read_owned_signup( $signup_id, $account, $attempt_hash, $schema_revision );
		if ( is_wp_error( $signup ) || ! $signup->active ) {
			return $this->incomplete();
		}
		$policy = IARF_Registration_Policy::from_signup_meta( $signup->meta );
		if ( is_wp_error( $policy ) ) {
			return $this->incomplete();
		}
		try {
			$user = get_user_by( 'login', $account['username'] );
			$approval_mode = $user ? get_user_meta( $user->ID, 'iarf_registration_approval_mode', true ) : '';
			$has_policy_snapshot = array_key_exists( 'iarf_registration_policy', $signup->meta );
			$has_new_mode_marker = in_array( $approval_mode, [ 'manual', 'automatic' ], true );
			$expected_status = IARF_Address_Confirmation::expected_status( $policy['approval_mode'], true === ( $signup->meta['iarf_registration_address_check'] ?? false ) );
			if ( ! $user || (int) $user->ID <= 0 || $user->user_login !== $account['username']
				|| 0 !== strcasecmp( $user->user_email, $account['email'] )
				|| get_user_meta( $user->ID, 'iarf_registration_attempt', true ) !== $attempt_hash
				|| get_user_meta( $user->ID, 'iarf_registration_schema_revision', true ) !== $schema_revision
				|| get_user_meta( $user->ID, 'iarf_approval_status', true ) !== $expected_status
				|| ( ( $has_policy_snapshot || $has_new_mode_marker ) && $approval_mode !== $policy['approval_mode'] )
				|| ( ( $has_policy_snapshot || $has_new_mode_marker ) && ( ! $this->subscriber_role_is_safe() || ! $this->user_has_safe_subscriber_role( $user ) ) )
			) {
				return $this->incomplete();
			}
			if ( ! $this->password_matches( $account['password'], $user->user_pass ) ) {
				return $this->password_changed();
			}
			return (int) $user->ID;
		} catch ( Throwable $error ) {
			return $this->incomplete();
		}
	}

	/**
	 * Drop the password and answers of a completed account; its consent record and policy stay.
	 * The account exists by now, so a fault here is returned, never thrown: the daily clean-up tries again.
	 */
	public function strip_completed_signup( int $signup_id, string $attempt_hash, string $schema_revision ): true|WP_Error {
		if ( ! $this->available() ) {
			return $this->unavailable();
		}
		try {
			return ( new IARF_Registration_Privacy() )->strip_completed( $signup_id, $attempt_hash, $schema_revision );
		} catch ( Throwable $error ) {
			return $this->incomplete();
		}
	}

	/** Return the recorded policy only for an active signup owned by this journal key. */
	public function recorded_policy_for_signup( int $signup_id, string $attempt_hash, string $schema_revision ): array|WP_Error {
		if ( ! $this->available() || $signup_id <= 0
			|| 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $attempt_hash )
			|| 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $schema_revision )
		) {
			return $this->incomplete();
		}
		try {
			wp_cache_delete( $signup_id, 'bp_signups' );
			$signup = new BP_Signup( $signup_id );
			if ( (int) $signup->id !== $signup_id || ! $signup->active
				|| ( $signup->meta['iarf_registration_attempt'] ?? null ) !== $attempt_hash
				|| ( $signup->meta['iarf_registration_schema_revision'] ?? null ) !== $schema_revision
			) {
				return $this->incomplete();
			}
			$policy = IARF_Registration_Policy::from_signup_meta( $signup->meta );
			return is_wp_error( $policy ) ? $this->incomplete() : $policy;
		} catch ( Throwable $error ) {
			return $this->incomplete();
		}
	}

	public function approval_mode_for_user( int $user_id ): ?string {
		if ( $user_id <= 0 ) {
			return null;
		}
		try {
			$mode = get_user_meta( $user_id, 'iarf_registration_approval_mode', true );
			return is_string( $mode ) && in_array( $mode, [ 'manual', 'automatic' ], true ) ? $mode : null;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/** One verification per stored hash in a request. The password cannot change within one request, and each check costs a full hash. */
	private function password_matches( string $password, string $stored_hash ): bool {
		$key = hash( 'sha256', $stored_hash . "\0" . $password );
		if ( ! isset( $this->password_verdicts[ $key ] ) ) {
			$this->password_verdicts[ $key ] = wp_check_password( $password, $stored_hash );
		}
		return $this->password_verdicts[ $key ];
	}

	/** The approval mode a sign-up made now would get; the taken-address answer repeats it. */
	public function current_approval_mode(): string|WP_Error {
	$policy = $this->current_policy();
	return is_wp_error( $policy ) ? $policy : (string) $policy['approval_mode'];
}

	private function current_policy(): array|WP_Error {
		if ( ! is_callable( $this->policy_reader ) ) {
			return IARF_Registration_Policy::read();
		}
		try {
			$policy = ( $this->policy_reader )();
			return is_wp_error( $policy ) ? $this->unavailable() : IARF_Registration_Policy::validate( $policy );
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
	}

	private function subscriber_role_is_safe(): bool {
		if ( ! function_exists( 'get_role' ) ) { return false; }
		try {
			$role = get_role( 'subscriber' );
			return null !== $role && $this->subscriber_capabilities_are_safe( $role->capabilities );
		} catch ( Throwable $error ) { return false; }
	}

	/** Validate role data without trusting WordPress's declared capability types. */
	private function subscriber_capabilities_are_safe( mixed $capabilities ): bool {
		if ( ! is_array( $capabilities ) || true !== ( $capabilities['read'] ?? null ) ) { return false; }
		$allowed = [ 'read', 'level_0' ];
		foreach ( $capabilities as $capability => $granted ) {
			if ( ! is_string( $capability ) || ! is_bool( $granted ) || ( true === $granted && ! in_array( $capability, $allowed, true ) ) ) { return false; }
		}
		foreach ( $this->privileged_capabilities() as $capability ) {
			if ( true === ( $capabilities[ $capability ] ?? false ) ) { return false; }
		}
		return true;
	}

	private function user_has_safe_subscriber_role( object $user ): bool {
		$roles = $user->roles ?? null;
		$capabilities = $user->allcaps ?? null;
		if ( ! is_array( $roles ) || [ 'subscriber' ] !== array_values( $roles ) || ! is_array( $capabilities ) ) {
			return false;
		}
		foreach ( $this->privileged_capabilities() as $capability ) {
			if ( ! empty( $capabilities[ $capability ] ) ) {
				return false;
			}
		}
		return true;
	}

	private function privileged_capabilities(): array {
		return [
			'manage_options', 'edit_users', 'promote_users', 'create_users', 'delete_users',
			'activate_plugins', 'install_plugins', 'update_plugins', 'edit_plugins',
			'edit_others_posts', 'publish_posts', 'manage_network', 'manage_network_users',
		];
	}

	private function valid_identity( array $account, string $attempt_hash, string $schema_revision ): bool {
		return 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $attempt_hash )
			&& 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $schema_revision )
			&& is_string( $account['username'] ?? null ) && '' !== $account['username']
			&& is_string( $account['email'] ?? null ) && '' !== $account['email']
			&& is_string( $account['password'] ?? null ) && '' !== $account['password'];
	}

	private function unavailable(): WP_Error {
		return new WP_Error( 'registration_native_unavailable', 'Registration is unavailable. Please try again.', [ 'status' => 503 ] );
	}

	/** A different password under a journal key still in progress is a changed request, not a failed account. */
	private function password_changed(): WP_Error {
		return new WP_Error( 'registration_attempt_conflict', 'This registration request has changed. Reload the form before trying again.', [ 'status' => 409 ] );
	}

	private function incomplete(): WP_Error {
		return new WP_Error( 'registration_incomplete', 'Registration did not finish. Your account is not ready to use. Please contact the site administrator before trying again.', [ 'status' => 409 ] );
	}
}
