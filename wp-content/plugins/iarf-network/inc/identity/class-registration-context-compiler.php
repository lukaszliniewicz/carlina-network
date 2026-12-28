<?php
declare( strict_types = 1 );

/** Derives one federated V2 context from fresh, private published-form inputs. */
final class IARF_Registration_Context_Compiler {
	public function __construct( private ?IARF_Registration_Form_Compiler $compiler = null ) {}

	public function compile( array $local, array $required_keys ): array|WP_Error {
		try {
			$settings = IARF_Google_Identity_Configuration::defaults(); $settings['required_fields'] = $required_keys;
			if ( ! IARF_Google_Identity_Configuration::valid_settings( $settings ) || ! is_array( $local['composition'] ?? null ) || ! is_array( $local['catalogue'] ?? null ) || ! is_array( $local['registry'] ?? null ) || ! is_array( $local['prospective_member_types'] ?? null ) ) { return $this->unavailable(); }
			$form = $this->federated_form( $local, $required_keys );
			$compiler = $this->compiler ?? new IARF_Registration_Form_Compiler();
			$schema = $compiler->compile( $form, $local['catalogue'], $local['registry'], $local['prospective_member_types'] );
			if ( $schema instanceof WP_Error ) { return $schema; }
			$outputs = $compiler->profile_outputs( $schema, $local['catalogue'], $local['registry'], $local['prospective_member_types'] );
			if ( $outputs instanceof WP_Error ) { return $outputs; }
			$keys = $required_keys; sort( $keys, SORT_STRING );
			$revision = hash( 'sha256', json_encode( [ 'context' => 'google_federated_v1', 'schema' => $schema, 'required_keys' => $keys ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) );
			$local['schema'] = $schema; $local['profile_outputs'] = $outputs;
			$local['context_revision'] = $revision; $local['required_keys'] = $keys;
			return $local;
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	/** The published form with every required key asked for: required where the form asks, added where it does not. */
	public function federated_form( array $local, array $required_keys ): array {
		$form = $local['composition']; $form['schema_version'] = 2;
		$remaining = array_fill_keys( $required_keys, true ); $ids = [];
		foreach ( $form['sections'] as &$section ) {
			$ids[ $section['id'] ] = true;
			foreach ( $section['items'] as &$item ) {
				$ids[ $item['id'] ] = true;
				if ( 'profile' === $item['kind'] && isset( $remaining[ $item['field_key'] ] ) ) {
					$item['required'] = true;
					unset( $item['when'], $item['required_when'], $remaining[ $item['field_key'] ] );
				}
				// A field the form already fills through an integration (the membership question writes
				// organisation and chapter) stays with it: the form compiler requires such a control, and a
				// second field for the same key would conflict with its outputs.
				$outputs = 'control' === $item['kind'] && is_string( $item['control_key'] ?? null ) ? ( $local['registry']['controls'][ $item['control_key'] ]['profile_outputs'] ?? null ) : null;
				foreach ( is_array( $outputs ) ? $outputs : [] as $output ) {
					if ( is_string( $output ) ) { unset( $remaining[ $output ] ); }
				}
			}
			unset( $item );
		}
		unset( $section );
		if ( [] !== $remaining ) {
			$section_id = $this->id( 'identity-required-section', $ids ); $ids[ $section_id ] = true;
			$section = [ 'id' => $section_id, 'title' => $form['title'], 'description' => '', 'items' => [] ];
			foreach ( array_keys( $remaining ) as $key ) {
				$id = $this->id( 'identity-' . substr( hash( 'sha256', $key ), 0, 32 ), $ids ); $ids[ $id ] = true;
				$section['items'][] = [ 'id' => $id, 'kind' => 'profile', 'field_key' => $key, 'required' => true ];
			}
			$form['sections'][] = $section;
		}
		return $form;
	}

	/** Profile/control/consent projection only. Never submit this projection to a validator. */
	public function public_schema( array $context ): array {
		$schema = $context['schema'];
		foreach ( $schema['sections'] as &$section ) { $section['items'] = array_values( array_filter( $section['items'], static fn( array $item ): bool => 'account' !== $item['kind'] ) ); }
		unset( $section );
		$schema['sections'] = array_values( array_filter( $schema['sections'], static fn( array $section ): bool => [] !== $section['items'] ) );
		return $schema;
	}

	/** Add only trusted server account values by compiled IDs; reject client account IDs. */
	public function account_answers( array $context, array $answers, array $server_account ): array|WP_Error {
		$keys = array_keys( $server_account ); sort( $keys );
		if ( $keys !== [ 'email', 'password', 'username' ] || ! is_string( $server_account['email'] ) || ! is_string( $server_account['password'] ) || ! is_string( $server_account['username'] ) ) { return $this->invalid(); }
		$items = []; $account = [];
		foreach ( $context['schema']['sections'] as $section ) { foreach ( $section['items'] as $item ) { $items[ $item['id'] ] = $item; if ( 'account' === $item['kind'] ) { $account[ $item['key'] ] = $item['id']; } } }
		foreach ( $answers as $id => $_value ) { if ( ! is_string( $id ) || ! isset( $items[ $id ] ) || 'account' === $items[ $id ]['kind'] ) { return $this->invalid(); } }
		foreach ( [ 'username', 'email', 'password', 'confirm_password' ] as $key ) { if ( ! isset( $account[ $key ] ) ) { return $this->unavailable(); } $answers[ $account[ $key ] ] = $server_account[ 'confirm_password' === $key ? 'password' : $key ]; }
		return $answers;
	}
	private function id( string $base, array $ids ): string { $id = $base; $index = 0; while ( isset( $ids[ $id ] ) ) { $id = $base . '-' . ++$index; } return $id; }
	private function invalid(): WP_Error { return new WP_Error( 'registration_request_invalid', 'This registration request is invalid.', [ 'status' => 400 ] ); }
	private function unavailable(): WP_Error { return new WP_Error( 'registration_unavailable', 'Registration is unavailable.', [ 'status' => 503 ] ); }
}
