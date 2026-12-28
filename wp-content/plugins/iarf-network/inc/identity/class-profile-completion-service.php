<?php
declare( strict_types = 1 );

/** Restricted configured-field completion for an already approved, verified owner. */
final class IARF_Profile_Completion_Service {
	public const MARKER = 'iarf_profile_completion_required';
	/** The memo of the last complete answer, a keyed fingerprint of its inputs (see fingerprint()). */
	public const COMPLETE_MEMO = 'iarf_profile_completion_memo';
	private const MEMO_CONTEXT = 'google_completion_memo_v1';
	public function __construct( private object $catalogue, private object $adapter, private object $validator, private object $values, private ?IARF_Registration_Form_Compiler $compiler = null ) {}

	public function read( int $owner_id, array $required_keys ): array|WP_Error {
		try {
			$gathered = $this->gather( $owner_id, $required_keys );
			return $gathered instanceof WP_Error ? $gathered : $this->evaluate( $owner_id, $gathered );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	/**
	 * A fingerprint of everything a complete answer depends on: the catalogue, the required fields that apply to
	 * this member, and their values. The gate remembers a complete answer against it, so the form is not compiled
	 * again until one of those changes; a profile write, a change of member type or of the catalogue changes it.
	 */
	public function fingerprint( int $owner_id, array $required_keys ): string|WP_Error {
		try {
			$gathered = $this->gather( $owner_id, $required_keys );
			if ( $gathered instanceof WP_Error ) { return $gathered; }
			$memo = $this->memo_of( $owner_id, $gathered );
			return null === $memo ? $this->unavailable() : $memo;
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	/** The owner's answers to the required fields that apply to them. Nothing is compiled or validated here. */
	private function gather( int $owner_id, array $required_keys ): array|WP_Error {
		if ( ! $this->approved( $owner_id ) ) { return $this->forbidden(); }
		$settings = IARF_Google_Identity_Configuration::defaults(); $settings['required_fields'] = $required_keys;
		if ( ! IARF_Google_Identity_Configuration::valid_settings( $settings ) ) { return $this->unavailable(); }
		$snapshot = $this->catalogue->snapshot();
		if ( $snapshot instanceof WP_Error ) { return $snapshot; }
		$fields = []; $answers = []; $items = []; $profile_values = []; $ignored = []; $keys = $required_keys; sort( $keys, SORT_STRING );
		foreach ( $keys as $key ) {
			$field = $snapshot['fields'][ $key ] ?? null;
			// A required field that is archived, hidden or does not apply to this member no longer blocks them; the Google sign-in settings list it for administrators.
			if ( ! is_array( $field ) || ! $this->catalogue->is_applicable( $field, $owner_id ) || ! $this->catalogue->allows_edit( $field, 'profile', $owner_id ) ) { $ignored[] = $key; continue; }
			if ( 'buddypress' !== ( $field['source']['provider'] ?? '' ) ) { return $this->unavailable(); }
			$value = $this->adapter->read_value( $field['source']['field_id'], $owner_id );
			if ( $value instanceof WP_Error ) { return $this->unavailable(); }
			$id = 'completion-' . substr( hash( 'sha256', $key ), 0, 32 );
			$answers[ $id ] = $value; $items[] = [ 'id' => $id, 'kind' => 'profile', 'field_key' => $key, 'required' => true ];
			$profile_values[ $key ] = $value;
			// Applicability was checked against this owner, rather than a prospective account.
			$field['member_types'] = []; $fields[ $key ] = $field;
		}
		$keys = array_values( array_diff( $keys, $ignored ) );
		return [ 'snapshot' => $snapshot, 'fields' => $fields, 'answers' => $answers, 'items' => $items, 'profile_values' => $profile_values, 'keys' => $keys ];
	}

	/** Compiles and validates the gathered answers. The memo is taken from the same inputs as the answer. */
	private function evaluate( int $owner_id, array $gathered ): array|WP_Error {
		$snapshot = $gathered['snapshot']; $fields = $gathered['fields']; $answers = $gathered['answers']; $keys = $gathered['keys'];
		$memo = $this->memo_of( $owner_id, $gathered );
		if ( [] === $keys ) { return [ 'schema' => null, 'answers' => [], 'fields' => [], 'missing' => [], 'context_revision' => hash( 'sha256', 'completion-empty|' . $owner_id . '|' . $snapshot['catalogue_revision'] ), 'catalogue_revision' => $snapshot['catalogue_revision'], 'native_signature' => $snapshot['native_signature'], 'memo' => $memo ]; }
		$account = [];
		foreach ( [ 'username', 'email', 'password', 'confirm_password' ] as $key ) { $account[] = [ 'id' => 'completion-account-' . $key, 'kind' => 'account', 'account_key' => $key ]; }
		$form = [ 'schema_version' => 2, 'form_key' => 'main', 'title' => reset( $fields )['name'], 'description' => '', 'sections' => [ [ 'id' => 'completion-required', 'title' => reset( $fields )['name'], 'description' => '', 'items' => array_merge( $account, $gathered['items'] ) ] ] ];
		$narrow = $snapshot; $narrow['fields'] = $fields;
		$compiler = $this->compiler ?? new IARF_Registration_Form_Compiler();
		$schema = $compiler->compile( $form, $narrow );
		if ( $schema instanceof WP_Error ) { return $schema; }
		$revision = hash( 'sha256', json_encode( [ 'context' => 'google_completion_v1', 'owner' => $owner_id, 'schema' => $schema, 'required_keys' => $keys, 'native_signature' => $snapshot['native_signature'] ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) );
		$checked = $this->validator->validate_values( $fields, $gathered['profile_values'], 'registration', $keys );
		$missing = [];
		if ( $checked instanceof WP_Error ) {
			$data = $checked->get_error_data();
			if ( 'profile_values_invalid' !== $checked->get_error_code() || ! is_array( $data['errors'] ?? null ) ) { return $this->unavailable(); }
			$missing = array_keys( $data['errors'] );
		}
		$schema = ( new IARF_Registration_Context_Compiler() )->public_schema( [ 'schema' => $schema ] );
		return [ 'schema' => $schema, 'answers' => $answers, 'fields' => $fields, 'missing' => $missing, 'context_revision' => $revision, 'catalogue_revision' => $snapshot['catalogue_revision'], 'native_signature' => $snapshot['native_signature'], 'memo' => $memo ];
	}

	/**
	 * A keyed fingerprint of the gathered inputs, or null when no site secret is available to key it. Keyed so that
	 * the stored value, which lives in the member's own record, cannot be checked against guessed profile values.
	 */
	private function memo_of( int $owner_id, array $gathered ): ?string {
		$secret = function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : '';
		if ( '' === $secret ) { return null; }
		$active = [];
		foreach ( $gathered['keys'] as $key ) { $active[ $key ] = $gathered['profile_values'][ $key ]; }
		return hash_hmac( 'sha256', serialize( [ self::MEMO_CONTEXT, $owner_id, $gathered['snapshot']['catalogue_revision'], $gathered['snapshot']['native_signature'], $active ] ), $secret );
	}

	public function complete( int $owner_id, array $required_keys, array $answers, string $revision ): array|WP_Error {
		$context = $this->read( $owner_id, $required_keys );
		if ( $context instanceof WP_Error ) { return $context; }
		if ( ! hash_equals( $context['context_revision'], $revision ) ) { return $this->conflict(); }
		$submitted = [];
		foreach ( $answers as $id => $value ) { if ( ! is_string( $id ) || ! array_key_exists( $id, $context['answers'] ) ) { return $this->invalid(); } }
		foreach ( $context['fields'] as $key => $_field ) { $id = 'completion-' . substr( hash( 'sha256', $key ), 0, 32 ); if ( array_key_exists( $id, $answers ) ) { $submitted[ $key ] = $answers[ $id ]; } }
		$validated = $this->validator->validate_values( $context['fields'], $submitted, 'registration', array_keys( $context['fields'] ) );
		if ( $validated instanceof WP_Error ) { return $validated; }
		$previous = get_current_user_id();
		try {
			wp_set_current_user( $owner_id );
			$result = [] === $validated ? [ 'success' => true ] : $this->values->update_values( $owner_id, $validated, $context['catalogue_revision'], $context['native_signature'] );
		} finally { wp_set_current_user( $previous ); }
		if ( $result instanceof WP_Error ) { return $result; }
		$readback = $this->read( $owner_id, $required_keys );
		if ( $readback instanceof WP_Error || [] !== $readback['missing'] || $context['context_revision'] !== $readback['context_revision'] ) { return $this->unavailable(); }
		delete_user_meta( $owner_id, self::MARKER );
		return '' === get_user_meta( $owner_id, self::MARKER, true ) ? [ 'success' => true ] : $this->unavailable();
	}
	private function approved( int $id ): bool { return $id > 0 && function_exists( 'iarf_user_approval_status' ) && 'approved' === iarf_user_approval_status( $id ) && in_array( get_user_meta( $id, 'iarf_registration_incomplete', true ), [ '', '0' ], true ); }
	private function forbidden(): WP_Error { return new WP_Error( 'google_identity_approval_required', 'Account approval is required.', [ 'status' => 403 ] ); }
	private function invalid(): WP_Error { return new WP_Error( 'profile_values_invalid', 'Profile values are invalid.', [ 'status' => 400, 'errors' => [ 'fields' => 'This field is unavailable.' ] ] ); }
	private function conflict(): WP_Error { return new WP_Error( 'profile_values_conflict', 'Profile fields have changed.', [ 'status' => 409 ] ); }
	private function unavailable(): WP_Error { return new WP_Error( 'google_identity_unavailable', 'Identity service is unavailable.', [ 'status' => 503 ] ); }
}
