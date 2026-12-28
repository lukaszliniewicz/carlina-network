<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/security/client-address.php';
require_once __DIR__ . '/class-registration-access-policy.php';
require_once __DIR__ . '/class-address-confirmation.php';

/** Coordinates one validated, journaled, pending Native account registration. */
final class IARF_Registration_Service {
	/** New sign-ups one client address may start in one window. A shared Wi-Fi at a workshop is one address. */
	const ADDRESS_BURST          = 10;
	const ADDRESS_WINDOW_SECONDS = 600;

	public function __construct(
		private IARF_Registration_Form_Service $forms,
		private IARF_Registration_Answer_Validator $answers,
		private IARF_Profile_Value_Validator $validator,
		private IARF_BuddyPress_Field_Adapter $adapter,
		private IARF_Registration_Native_Adapter $native,
		private IARF_Registration_Attempt_Store $attempts,
		private array $transformers = []
	) {}

	/** @param array<string,string> $challenge What the fields of an anti-spam tool in the form held. */
	public function submit( array $answers, string $schema_revision, string $key, ?string $account_locale = null, array $challenge = [] ): array|WP_Error {
		return $this->submit_context( $answers, $schema_revision, $key, null, $account_locale, $challenge );
	}

	/** INTERNAL: authenticated identity state supplies account values, never a REST envelope. */
	public function submit_federated( array $answers, string $contextRevision, string $key, array $serverAccount, array $requiredKeys, ?string $account_locale = null ): array|WP_Error {
		return $this->submit_context( $answers, $contextRevision, $key, [ 'server_account' => $serverAccount, 'required_keys' => $requiredKeys ], $account_locale );
	}

	private function submit_context( array $answers, string $schema_revision, string $key, ?array $trusted_context, ?string $account_locale = null, array $challenge = [] ): array|WP_Error {
		if ( 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $schema_revision )
			|| 1 !== preg_match( '/\A[A-Za-z0-9_.:-]{16,128}\z/D', $key )
			|| count( $answers ) > 128 || get_current_user_id() > 0
		) {
			return $this->error( 'registration_request_invalid', 'This registration request is invalid.', 400 );
		}
		$compiled_context = null;
		if ( null !== $trusted_context ) {
			require_once dirname( __DIR__ ) . '/identity/class-google-identity-configuration.php';
			require_once dirname( __DIR__ ) . '/identity/class-registration-context-compiler.php';
			$local = $this->forms->read_submission_context();
			if ( is_wp_error( $local ) ) { return $local; }
			$compiler = new IARF_Registration_Context_Compiler();
			$compiled_context = $compiler->compile( $local, $trusted_context['required_keys'] );
			if ( is_wp_error( $compiled_context ) ) { return $compiled_context; }
			if ( ! hash_equals( $compiled_context['context_revision'], $schema_revision ) ) { return $this->conflict(); }
			$answers = $compiler->account_answers( $compiled_context, $answers, $trusted_context['server_account'] );
			if ( is_wp_error( $answers ) ) { return $answers; }
		}
		try {
			$salt = wp_salt( 'auth' );
			if ( strlen( $salt ) < 32 ) {
				return $this->unavailable();
			}
			$form = $compiled_context ?? $this->forms->read_submission_context();
			if ( is_wp_error( $form ) ) {
				return $form;
			}
			// The password and its repeat stay out of the fingerprint: recovery checks the password on its own.
			// Journals written before that change hashed them too, so their fingerprint still has to replay.
			$payload_hash = $this->payload_hash( $schema_revision, $this->answers_without_passwords( $answers, $form['schema'] ), $account_locale, $salt );
			$legacy_payload_hash = $this->payload_hash( $schema_revision, $answers, $account_locale, $salt );
			if ( null === $payload_hash || null === $legacy_payload_hash ) {
				return $this->unavailable();
			}
			$attempt_hash = hash_hmac( 'sha256', 'registration|' . $key, $salt );
			$acquired = $this->attempts->acquire( $attempt_hash );
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
		$pending_notice = null;
		$owner_notice = null;
		if ( is_wp_error( $acquired ) ) {
			// Failed acquisition readback may still retain this instance's lock.
			$this->attempts->release();
			return $acquired;
		}
		try {
			$result = $this->run( $answers, $schema_revision, $attempt_hash, $payload_hash, $legacy_payload_hash, $compiled_context, $account_locale, $pending_notice, $owner_notice, $challenge );
		} catch ( Throwable $error ) {
			$result = $this->unavailable();
			$pending_notice = null;
			$owner_notice = null;
		} finally {
			$released = $this->attempts->release();
		}
		if ( is_wp_error( $released ) ) {
			return $this->unavailable();
		}
		// The registration mail goes out once the locks are free, so a slow mail does not hold another sign-up.
		if ( null !== $pending_notice && is_array( $result ) ) {
			$result['email_sent'] = $this->notify_pending_once( $pending_notice );
		}
		if ( null !== $owner_notice ) {
			$this->notify_address_owner( $owner_notice );
		}
		return $result;
	}

	/**
	 * The answer of an installed anti-spam tool, or null when the sign-up may go on.
	 *
	 * A sign-up that has passed is not asked about again when the same request is repeated. Its one-time token is
	 * used up by then, and only a taken address, which leaves no journal row, would be asked about twice: the
	 * refusal would tell a stranger that the address has an account.
	 *
	 * @param array<string,string> $challenge
	 */
	private function refused_by_check( array $challenge, array $account, string $request ): ?WP_Error {
		$passed = 'iarf_registration_passed_' . substr( hash( 'sha256', $request ), 0, 40 );
		if ( ! has_filter( 'iarf_registration_check' ) || get_transient( $passed ) ) {
			return null;
		}
		/**
		 * Lets a CAPTCHA or another anti-spam tool refuse a sign-up made with the public form. Return true to let it
		 * pass, or a WP_Error whose message tells the person what to do; any other value refuses it as well.
		 */
		$verdict = apply_filters(
			'iarf_registration_check',
			true,
			$challenge,
			[ 'username' => $account['username'], 'email' => $account['email'] ],
			iarf_client_address()
		);
		if ( true === $verdict ) {
			set_transient( $passed, 1, HOUR_IN_SECONDS );
			return null;
		}
		$message = $verdict instanceof WP_Error ? trim( wp_strip_all_tags( $verdict->get_error_message() ) ) : '';
		return $this->error( 'registration_refused', '' !== $message ? $message : __( 'This sign-up could not be accepted. Please try again.', 'iarf-network' ), 400 );
	}

	private function run( array $answers, string $schema_revision, string $attempt_hash, string $payload_hash, string $legacy_payload_hash, ?array $trusted_context = null, ?string $account_locale = null, ?int &$pending_notice = null, ?int &$owner_notice = null, array $challenge = [] ): array|WP_Error {
		$record = $this->attempts->read( $attempt_hash );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		if ( null !== $record ) {
			if ( ! $this->journal_matches( $record['payload_hash'], $payload_hash, $legacy_payload_hash ) || $record['schema_revision'] !== $schema_revision ) {
				return $this->conflict();
			}
			if ( 'completed' === $record['state'] ) {
				$policy = $this->native->recorded_policy_for_signup( $record['signup_id'], $attempt_hash, $schema_revision );
				if ( is_wp_error( $policy ) ) {
					return $this->incomplete();
				}
				$this->store_account_locale( (int) $record['user_id'], $account_locale );
				if ( IARF_Address_Confirmation::awaiting( (int) $record['user_id'] )
					|| ( 'manual' === $policy['approval_mode'] && 'review' === $policy['notifications']
						&& 'pending' === get_user_meta( $record['user_id'], 'iarf_approval_status', true ) ) ) {
					$pending_notice = (int) $record['user_id'];
				}
				return $this->sign_up_success( (int) $record['user_id'], $policy );
			}
			if ( 'ambiguous' === $record['state'] ) {
				return $this->incomplete();
			}
		}
		$context = $trusted_context ?? $this->forms->read_submission_context();
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		if ( ( $context['context_revision'] ?? $context['schema']['revision'] ) !== $schema_revision ) {
			return $this->conflict();
		}
		$preflight = $this->native->preflight();
		if ( is_wp_error( $preflight ) ) {
			$this->log_failure( $preflight, is_array( $record ) ? $record['state'] : 'unclaimed', $attempt_hash, is_array( $record ) ? $record['signup_id'] : 0, is_array( $record ) ? $record['user_id'] : 0 );
			return $preflight;
		}
		$validated = $this->answers->validate( $context['schema'], $context['catalogue'], $answers );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		$profiles = $this->transform_profiles( $validated, $context );
		if ( is_wp_error( $profiles ) ) {
			$this->log_failure( $profiles, is_array( $record ) ? $record['state'] : 'unclaimed', $attempt_hash, is_array( $record ) ? $record['signup_id'] : 0, is_array( $record ) ? $record['user_id'] : 0 );
			return $profiles;
		}
		$native_values = [];
		$display_name = '';
		foreach ( $profiles as $field_key => $value ) {
			$field = $context['catalogue']['fields'][ $field_key ];
			$native_value = $this->adapter->prepare_native_value( $field['source']['field_id'], $value );
			if ( is_wp_error( $native_value ) ) {
				$this->log_failure( $native_value, is_array( $record ) ? $record['state'] : 'unclaimed', $attempt_hash, is_array( $record ) ? $record['signup_id'] : 0, is_array( $record ) ? $record['user_id'] : 0 );
				return $native_value;
			}
			$native_values[ $field['source']['field_id'] ] = $native_value;
			if ( 'display_name' === $field['semantic_role'] && is_string( $value ) ) {
				$display_name = $value;
			}
		}
		// Taken for the user name and the address before either is checked, and held until the account exists.
		$identity = $this->attempts->acquire_identity( $validated['account']['username'], $validated['account']['email'] );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		// A sign-up made while the address check is on waits for its link. One that Google has proven does not.
		$confirm_address = null === $trusted_context && IARF_Registration_Access_Policy::confirms_email();
		if ( null === $record ) {
			// Counted before the answer, so a probe for a taken address is limited like any other sign-up.
			$limited = iarf_rate_limit_identity(
				'registration',
				iarf_rate_limit_address( iarf_client_address() ),
				self::ADDRESS_BURST,
				self::ADDRESS_WINDOW_SECONDS
			);
			if ( $limited instanceof WP_Error ) {
				return $this->error( 'rate_limited', __( 'Too many registration attempts. Wait ten minutes, then try again.', 'iarf-network' ), 429 );
			}
			// Asked once the answers are complete, so that a typing mistake uses up no one-time token, and before
			// the taken names are told. A sign-up that Google has proven is not asked.
			$refused = null === $trusted_context ? $this->refused_by_check( $challenge, $validated['account'], $attempt_hash . '|' . $payload_hash ) : null;
			if ( null !== $refused ) {
				return $refused;
			}
			if ( username_exists( $validated['account']['username'] ) ) {
				return $this->error( 'registration_account_unavailable', __( 'This username or email is already in use. Sign in instead, or use another username or email address.', 'iarf-network' ), 400 );
			}
			$owner_id = email_exists( $validated['account']['email'] );
			if ( $owner_id && ! $confirm_address ) {
				return $this->error( 'registration_account_unavailable', __( 'This username or email is already in use. Sign in instead, or use another username or email address.', 'iarf-network' ), 400 );
			}
			if ( $owner_id ) {
				return $this->taken_address_answer( $validated['account'], (int) $owner_id, $owner_notice );
			}
			$claim = $this->attempts->claim( $attempt_hash, $payload_hash, $schema_revision );
			if ( is_wp_error( $claim ) ) {
				return $claim;
			}
			$record = $claim['record'];
		}
		if ( ! $this->context_matches( $context ) ) {
			return $this->conflict();
		}
		$created_intent_here = false;
		if ( 'claimed' === $record['state'] ) {
			if ( username_exists( $validated['account']['username'] ) || email_exists( $validated['account']['email'] ) ) {
				return $this->error( 'registration_account_unavailable', __( 'This username or email is already in use. Sign in instead, or use another username or email address.', 'iarf-network' ), 400 );
			}
			$record = $this->attempts->checkpoint( $record, 'signup_intent' );
			if ( is_wp_error( $record ) ) {
				return $record;
			}
			$created_intent_here = true;
		}
		if ( 'signup_intent' === $record['state'] ) {
			$signup_id = $created_intent_here
				? $this->native->create_signup( $validated['account'], $native_values, $validated['consents'], $attempt_hash, $schema_revision, $confirm_address )
				: $this->native->find_owned_signup( $validated['account'], $attempt_hash, $schema_revision );
			if ( is_wp_error( $signup_id ) ) {
				if ( 'registration_attempt_conflict' === $signup_id->get_error_code() ) {
					return $this->conflict();
				}
				$this->log_failure( $signup_id, 'signup_intent', $attempt_hash );
				if ( $created_intent_here && in_array( $signup_id->get_error_code(), [ 'registration_native_unavailable', 'registration_policy_unavailable' ], true ) ) {
					$restored = $this->attempts->checkpoint( $record, 'claimed', 0, 0 );
					if ( is_wp_error( $restored ) ) {
						$this->log_failure( $restored, 'signup_intent', $attempt_hash );
						return $restored;
					}
					if ( 'claimed' !== ( $restored['state'] ?? null ) || 0 !== ( $restored['signup_id'] ?? null ) || 0 !== ( $restored['user_id'] ?? null )
						|| ( $record['key_hash'] ?? null ) !== ( $restored['key_hash'] ?? null )
						|| ( $record['payload_hash'] ?? null ) !== ( $restored['payload_hash'] ?? null )
						|| ( $record['schema_revision'] ?? null ) !== ( $restored['schema_revision'] ?? null )
					) {
						$failure = $this->unavailable();
						$this->log_failure( $failure, 'signup_intent', $attempt_hash );
						return $failure;
					}
					return $signup_id;
				}
				return $this->mark_incomplete( $record );
			}
			if ( ! is_int( $signup_id ) || $signup_id <= 0 ) {
				$this->log_failure( $this->incomplete(), 'signup_intent', $attempt_hash );
				return $this->mark_incomplete( $record );
			}
			$record = $this->attempts->checkpoint( $record, 'signup_created', $signup_id );
			if ( is_wp_error( $record ) ) {
				return $record;
			}
		}
		if ( 'signup_created' === $record['state'] ) {
			if ( ! $this->context_matches( $context ) ) {
				return $this->conflict();
			}
			$record = $this->attempts->checkpoint( $record, 'activation_intent' );
			if ( is_wp_error( $record ) ) {
				return $record;
			}
		}
		$may_write_profiles = false;
		if ( 'activation_intent' === $record['state'] ) {
			$signup = $this->native->read_owned_signup( $record['signup_id'], $validated['account'], $attempt_hash, $schema_revision );
			if ( is_wp_error( $signup ) ) {
				if ( 'registration_attempt_conflict' === $signup->get_error_code() ) {
					return $this->conflict();
				}
				$this->log_failure( $signup, 'activation_intent', $attempt_hash, $record['signup_id'] );
				return $this->mark_incomplete( $record );
			}
			$was_active = $signup->active;
			$user_id = $this->native->activate( $record['signup_id'], $validated['account'], $validated['consents'], $attempt_hash, $schema_revision, $display_name );
			if ( is_wp_error( $user_id ) ) {
				$this->log_failure( $user_id, 'activation_intent', $attempt_hash, $record['signup_id'] );
				return $this->mark_incomplete( $record );
			}
			$record = $this->attempts->checkpoint( $record, 'activated', null, $user_id );
			if ( is_wp_error( $record ) ) {
				return $record;
			}
			// Recovery verifies an existing account; it cannot overwrite later edits.
			$may_write_profiles = ! $was_active;
		}
		if ( 'activated' === $record['state'] ) {
			$user_id = $this->native->owned_account( $record['signup_id'], $validated['account'], $attempt_hash, $schema_revision );
			if ( is_wp_error( $user_id ) ) {
				if ( 'registration_attempt_conflict' === $user_id->get_error_code() ) {
					return $this->conflict();
				}
				$this->log_failure( $user_id, 'activated', $attempt_hash, $record['signup_id'], $record['user_id'] );
				return $this->mark_incomplete( $record );
			}
			if ( $user_id !== $record['user_id'] || ! $this->context_matches( $context ) ) {
				$this->log_failure( $this->incomplete(), 'activated', $attempt_hash, $record['signup_id'], $record['user_id'] );
				return $this->mark_incomplete( $record );
			}
			if ( ! $this->store_profiles( $user_id, $profiles, $context['catalogue'], $may_write_profiles ) ) {
				$this->log_failure( $this->incomplete(), 'activated', $attempt_hash, $record['signup_id'], $user_id );
				return $this->mark_incomplete( $record );
			}
			$record = $this->attempts->checkpoint( $record, 'profiles_saved' );
			if ( is_wp_error( $record ) ) {
				return $record;
			}
		}
		if ( 'profiles_saved' !== $record['state'] ) {
			return $this->incomplete();
		}
		$user_id = $record['user_id'];
		if ( get_user_meta( $user_id, 'iarf_registration_attempt', true ) !== $attempt_hash
			|| get_user_meta( $user_id, 'iarf_registration_schema_revision', true ) !== $schema_revision
		) {
			return $this->mark_incomplete( $record );
		}
		$policy = $this->native->recorded_policy_for_signup( $record['signup_id'], $attempt_hash, $schema_revision );
		if ( is_wp_error( $policy ) ) {
			$this->log_failure( $policy, 'profiles_saved', $attempt_hash, $record['signup_id'], $user_id );
			return $this->mark_incomplete( $record );
		}
		update_user_meta( $user_id, 'iarf_registration_incomplete', '0' );
		if ( get_user_meta( $user_id, 'iarf_registration_incomplete', true ) !== '0' ) {
			$this->log_failure( $this->incomplete(), 'profiles_saved', $attempt_hash, $record['signup_id'], $user_id );
			return $this->incomplete();
		}
		$completed = $this->attempts->checkpoint( $record, 'completed' );
		if ( is_wp_error( $completed ) ) {
			return $completed;
		}
		// Stored under every approval policy, before the received mail where one is sent.
		// Automatic approval's Native welcome stays in the site language; this store governs later mail.
		$this->store_account_locale( $user_id, $account_locale );
		if ( IARF_Address_Confirmation::awaiting( $user_id ) || ( 'manual' === $policy['approval_mode'] && 'review' === $policy['notifications'] ) ) {
			$pending_notice = $user_id;
		}
		$stripped = $this->native->strip_completed_signup( $record['signup_id'], $attempt_hash, $schema_revision );
		if ( is_wp_error( $stripped ) ) {
			$this->log_failure( $stripped, 'completed', $attempt_hash, $record['signup_id'], $user_id );
		}
		return $this->sign_up_success( $user_id, $policy );
	}

	private function transform_profiles( array $validated, array $context ): array|WP_Error {
		$profiles = $validated['profiles'];
		$outputs = $context['profile_outputs'];
		$required = [];
		foreach ( $this->transformers as $control_key => $_transformer ) {
			if ( array_key_exists( $control_key, $validated['controls'] ) && ! array_key_exists( $control_key, $outputs ) ) {
				return $this->unavailable();
			}
		}
		foreach ( $outputs as $control_key => $expected_keys ) {
			$transformer = $this->transformers[ $control_key ] ?? null;
			if ( ! array_key_exists( $control_key, $validated['controls'] ) || ! is_callable( $transformer ) ) {
				return $this->unavailable();
			}
			$result = $transformer( $validated, $context['catalogue'] );
			if ( is_wp_error( $result ) ) {
				// Keep the user message; retain the cause when the refusal is a
				// configuration fault rather than a rejected answer.
				if ( 'registration_values_invalid' !== $result->get_error_code() ) {
					$this->log_configuration_fault( $result, $control_key );
				}
				$id = $this->item_id( $context['schema'], 'control', $control_key );
				return new WP_Error( 'registration_values_invalid', 'Check the highlighted registration fields.', [ 'status' => 400, 'errors' => [ $id => 'Check the selected options for this field.' ] ] );
			}
			if ( ! is_array( $result ) || count( $result ) !== count( $expected_keys )
				|| array_diff( array_keys( $result ), $expected_keys ) || array_diff( $expected_keys, array_keys( $result ) ) ) {
				return $this->unavailable();
			}
			foreach ( $result as $key => $value ) {
				if ( array_key_exists( $key, $profiles ) ) {
					return $this->unavailable();
				}
				$profiles[ $key ] = $value;
				if ( true === $context['catalogue']['fields'][ $key ]['native_required'] ) {
					$required[] = $key;
				}
			}
		}
		$normalized = $this->validator->validate_values( $context['catalogue']['fields'], $profiles, 'registration', $required );
		return is_wp_error( $normalized ) || $normalized !== $profiles ? $this->unavailable() : $normalized;
	}

	private function store_profiles( int $user_id, array $profiles, array $catalogue, bool $may_write ): bool {
		foreach ( $profiles as $key => $value ) {
			$field = $catalogue['fields'][ $key ];
			$id = $field['source']['field_id'];
			$current = $this->adapter->read_value( $id, $user_id );
			if ( is_wp_error( $current ) || false === $current ) {
				return false;
			}
			if ( IARF_Profile_Value_Service::stored_value_matches( $field['kind'], $current, $value ) ) {
				continue;
			}
			if ( ! $may_write || true !== $this->adapter->write_value( $id, $user_id, $value, $field['native_required'] ) ) {
				return false;
			}
			$current = $this->adapter->read_value( $id, $user_id );
			if ( is_wp_error( $current ) || false === $current || ! IARF_Profile_Value_Service::stored_value_matches( $field['kind'], $current, $value ) ) {
				return false;
			}
		}
		return true;
	}

	/** @phpstan-impure */
	private function context_matches( array $context ): bool {
		$current = $this->forms->read_submission_context();
		if ( isset( $context['context_revision'] ) && ! is_wp_error( $current ) ) {
			$current = ( new IARF_Registration_Context_Compiler() )->compile( $current, $context['required_keys'] );
			if ( is_wp_error( $current ) || $context['context_revision'] !== $current['context_revision'] ) { return false; }
		}
		return ! is_wp_error( $current ) && $context['schema']['revision'] === $current['schema']['revision']
			&& $context['configuration_revision'] === $current['configuration_revision']
			&& $context['catalogue']['native_signature'] === $current['catalogue']['native_signature'];
	}

	/**
	 * Store the sign-up language as the account locale, before the
	 * registration-received mail. An absent choice stores nothing, and
	 * an existing choice is never overwritten: recovery and replay
	 * re-run this for the same request, and the member may since have
	 * changed their language under Profile.
	 */
	private function store_account_locale( int $user_id, ?string $account_locale ): void {
		if ( null === $account_locale || '' !== (string) get_user_meta( $user_id, 'locale', true ) ) {
			return;
		}
		update_user_meta( $user_id, 'locale', $account_locale );
	}

	private function notify_pending_once( int $user_id ): bool {
	if ( IARF_Address_Confirmation::awaiting( $user_id ) ) {
		return $this->send_address_link( $user_id );
	}
		$outcomes = [];
		foreach ( [
			'iarf_registration_pending_notice' => 'iarf_send_pending_email',
			'iarf_registration_admin_notice' => 'iarf_send_registration_admin_email',
		] as $meta => $sender ) {
			try {
				$sent = true === $sender( $user_id );
				update_user_meta( $user_id, $meta, $sent ? 'sent' : 'failed' );
			} catch ( Throwable $error ) {
				$sent = false;
			}
			$outcomes[ $meta ] = $sent;
			if ( ! $sent ) {
				$this->log_failure( new WP_Error( $meta . '_failed' ), 'completed', '', 0, $user_id );
			}
		}
		// The reviewers' copies follow the administrator's notice, each delivered and retried on its own.
		if ( function_exists( 'iarf_send_sign_up_reviewer_emails' ) ) {
			iarf_send_sign_up_reviewer_emails( $user_id );
		}
		return $outcomes['iarf_registration_pending_notice'];
	}

	private function mark_incomplete( array $record ): WP_Error {
		$result = $this->attempts->checkpoint( $record, 'ambiguous' );
		return is_wp_error( $result ) ? $result : $this->incomplete();
	}

	private function log_failure( WP_Error $error, string $state, string $key_hash, int $signup_id = 0, int $user_id = 0 ): void {
		$entry = wp_json_encode( [
			'code' => $error->get_error_code(),
			'state' => $state,
			'signup_id' => max( 0, $signup_id ),
			'user_id' => max( 0, $user_id ),
			'key_hash' => substr( $key_hash, 0, 12 ),
		], JSON_UNESCAPED_SLASHES );
		if ( is_string( $entry ) ) {
			error_log( '[IARF registration] ' . $entry );
		}
	}

	/** Keep the original integration fault without recording any submitted answer. */
	private function log_configuration_fault( WP_Error $error, string $control_key ): void {
		$entry = wp_json_encode( [
			'code' => $error->get_error_code(),
			'state' => 'transform',
			'control_key' => $control_key,
			'data' => $error->get_error_data(),
		], JSON_UNESCAPED_SLASHES );
		if ( is_string( $entry ) ) {
			error_log( '[IARF registration] ' . $entry );
		}
	}

	private function item_id( array $schema, string $kind, string $key ): string {
		foreach ( $schema['sections'] as $section ) {
			foreach ( $section['items'] as $item ) {
				if ( $item['kind'] === $kind && $item['key'] === $key ) {
					return $item['id'];
				}
			}
		}
		return 'answers';
	}

	/** Journal rows written before the password left the fingerprint still replay with the old one. */
	private function journal_matches( string $stored, string $payload_hash, string $legacy_payload_hash ): bool {
		return hash_equals( $stored, $payload_hash ) || hash_equals( $stored, $legacy_payload_hash );
	}

	private function payload_hash( string $schema_revision, array $answers, ?string $account_locale, string $salt ): ?string {
		// The locale joins the payload only when one was chosen, so
		// a no-language request hashes exactly as before TR-52b1
		// and a pre-deploy attempt still replays.
		$payload = [ 'schema_revision' => $schema_revision, 'answers' => $answers ];
		if ( null !== $account_locale ) {
			$payload['account_locale'] = $account_locale;
		}
		$json = wp_json_encode( $this->canonical( $payload ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) ? hash_hmac( 'sha256', $json, $salt ) : null;
	}

	/** Answers to this form's password items, which never enter the fingerprint. */
	private function answers_without_passwords( array $answers, array $schema ): array {
		$password_items = [];
		foreach ( $schema['sections'] as $section ) {
			foreach ( $section['items'] as $item ) {
				if ( 'account' === $item['kind'] && in_array( $item['key'], [ 'password', 'confirm_password' ], true ) ) {
					$password_items[ $item['id'] ] = true;
				}
			}
		}
		return array_diff_key( $answers, $password_items );
	}

	private function canonical( array $value ): array {
		foreach ( $value as $key => $child ) {
			if ( is_array( $child ) ) {
				$value[ $key ] = $this->canonical( $child );
			}
		}
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		return $value;
	}

	/** The answer for a waiting address: the same words for a new address and for one a neighbour already holds. */
	private function sign_up_success( int $user_id, array $policy ): array {
		$approval_mode = $this->success_approval_mode( $user_id, $policy );
		if ( ! IARF_Address_Confirmation::awaiting( $user_id ) ) {
			return $this->success( $approval_mode );
		}
		$user = get_userdata( $user_id );
		return $this->waiting_answer( $user ? (string) $user->user_email : '', $approval_mode );
	}

	/** The answer while an address waits for its link. */
	private function waiting_answer( string $email, string $approval_mode ): array {
		return [
			'success' => true,
			'message' => sprintf( __( 'We have sent an e-mail to %s. Open the link in it to confirm your address.', 'iarf-network' ), $email ),
			'approval_mode' => $approval_mode,
			'address_confirmation' => true,
		];
	}

	/**
	 * A taken address answers exactly as a new one does while the check is on, so the form does not reveal who has an account.
	 * The owner hears about it after the locks are released. The password is hashed as a new account's would be, so both answers take about as long.
	 */
	private function taken_address_answer( array $account, int $owner_id, ?int &$owner_notice ): array|WP_Error {
		wp_hash_password( (string) $account['password'] );
		$approval_mode = $this->native->current_approval_mode();
		if ( is_wp_error( $approval_mode ) ) {
			return $approval_mode;
		}
		$owner_notice = $owner_id;
		$answer = $this->waiting_answer( (string) $account['email'], $approval_mode );
		$answer['email_sent'] = true;
		return $answer;
	}

	private function notify_address_owner( int $owner_id ): void {
		$owner = get_userdata( $owner_id );
		if ( ! $owner ) {
			return;
		}
		try {
			IARF_Address_Confirmation::notify_owner_of_address( $owner );
		} catch ( Throwable $error ) {
			$this->log_failure( new WP_Error( 'registration_address_notice_failed' ), 'completed', '', 0, $owner_id );
		}
	}

	private function send_address_link( int $user_id ): bool {
		$user  = get_userdata( $user_id );
		$token = $user ? IARF_Address_Confirmation::issue_link( $user_id ) : null;
		if ( ! $user || is_wp_error( $token ) ) {
			$this->log_failure( new WP_Error( 'registration_address_link_failed' ), 'completed', '', 0, $user_id );
			return false;
		}
		try {
			$sent = IARF_Address_Confirmation::send_link( $user, $token );
		} catch ( Throwable $error ) {
			$sent = false;
		}
		if ( ! $sent ) {
			$this->log_failure( new WP_Error( 'registration_address_link_failed' ), 'completed', '', 0, $user_id );
		}
		return $sent;
	}

	private function success( string $approval_mode, ?bool $email_sent = null ): array {
		$result = [ 'success' => true, 'message' => 'Account created successfully!', 'approval_mode' => $approval_mode ];
		if ( null !== $email_sent ) $result['email_sent'] = $email_sent;
		return $result;
	}

	private function success_approval_mode( int $user_id, array $recorded_policy ): string {
		$actual = $this->native->approval_mode_for_user( $user_id );
		return is_string( $actual ) ? $actual : $recorded_policy['approval_mode'];
	}

	private function unavailable(): WP_Error {
		return $this->error( 'registration_unavailable', 'Registration is unavailable. Please try again.', 503 );
	}

	private function conflict(): WP_Error {
		return $this->error( 'registration_attempt_conflict', 'This registration request has changed. Reload the form before trying again.', 409 );
	}

	private function incomplete(): WP_Error {
		return $this->error( 'registration_incomplete', 'Registration did not finish. Your account is not ready to use. Please contact the site administrator before trying again.', 409 );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
