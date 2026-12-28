<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the effective member-directory composition.
 *
 * Configuration, catalogue and Native revisions are read as one consistent
 * snapshot. This service deliberately has no dependency on registration state.
 */
final class IARF_Directory_Settings_Service {
	private $configuration_store;
	private $catalogue;
	private $member_types_reader;
	private $idempotency_store;

	/**
	 * Collaborators are injectable so settings behavior can be exercised without
	 * booting WordPress or BuddyPress.
	 */
	public function __construct( $configuration_store, $catalogue, $member_types_reader, $idempotency_store ) {
		$this->configuration_store = $configuration_store;
		$this->catalogue = $catalogue;
		$this->member_types_reader = $member_types_reader;
		$this->idempotency_store = $idempotency_store;
	}

	/**
	 * Return the stable configuration/catalogue context used by runtime callers.
	 *
	 * @return array|WP_Error
	 */
	public function current(): array|WP_Error {
		return $this->read_current();
	}

	/** @return array|WP_Error */
	public function read_admin_state(): array|WP_Error {
		$current = $this->read_current();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		return $this->admin_state_from_current( $current );
	}

	/**
	 * Validate and compile a synthetic directory layout without writing state or
	 * reading member values.
	 *
	 * @return array|WP_Error
	 */
	public function preview( array $composition, string $configuration_revision, string $native_signature ): array|WP_Error {
		$current = $this->mutation_current( $configuration_revision, $native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}

		$preview = $this->preview_from_current( $current, $composition );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		$fresh = $this->refresh_matches( $current );
		return is_wp_error( $fresh ) ? $fresh : $preview;
	}

	/**
	 * Persist one directory composition using the profile configuration store's
	 * single-option compare-and-swap and an actor-scoped idempotency claim.
	 *
	 * @return array|WP_Error
	 */
	public function save( array $composition, string $configuration_revision, string $native_signature, string $impact_token, int $actor_id, string $idempotency_key ): array|WP_Error {
		$key = IARF_Request_Idempotency_Store::validate_key( $idempotency_key );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		if ( $actor_id <= 0 || '' === $key ) {
			return $this->error( 'directory_idempotency_required', 'A valid actor and idempotency key are required.', 400 );
		}
		if ( ! is_object( $this->idempotency_store ) || ! method_exists( $this->idempotency_store, 'claim' ) ) {
			return $this->unavailable_error();
		}

		$payload = [
			'composition'          => $composition,
			'configuration_revision' => $configuration_revision,
			'native_signature'     => $native_signature,
			'impact_token'          => $impact_token,
		];
		$claim = $this->idempotency_store->claim( $actor_id, 'PUT:/iarf/v1/admin/directory', $key, $payload );
		if ( is_wp_error( $claim ) ) {
			return $claim;
		}
		if ( ! is_object( $claim ) || ! method_exists( $claim, 'is_fresh' ) ) {
			return $this->error( 'directory_idempotency_unavailable', 'The directory update could not be safely claimed.', 503 );
		}
		if ( ! $claim->is_fresh() ) {
			if ( ! method_exists( $this->idempotency_store, 'replay' ) ) {
				return $this->error( 'directory_idempotency_unavailable', 'The original directory update response is unavailable.', 503 );
			}
			$replay = $this->idempotency_store->replay( $claim );
			if ( ! is_array( $replay ) ) {
				return $this->error( 'directory_idempotency_unavailable', 'The original directory update response is unavailable.', 503 );
			}
			unset( $replay['idempotency_replay'], $replay['idempotency_checkpoint'] );
			$replay['replayed'] = true;
			return $replay;
		}

		$current = $this->mutation_current( $configuration_revision, $native_signature );
		if ( is_wp_error( $current ) ) {
			return $this->release_before_write( $claim, $current );
		}

		$preview = $this->preview_from_current( $current, $composition, true );
		if ( is_wp_error( $preview ) ) {
			return $this->release_before_write( $claim, $preview );
		}
		if ( ! hash_equals( $preview['impact_token'], $impact_token ) ) {
			return $this->release_before_write( $claim, $this->conflict_error() );
		}
		if ( ! $preview['compatible'] ) {
			return $this->release_before_write( $claim, $this->error( 'directory_configuration_invalid', 'Directory configuration is invalid.', 400 ) );
		}

		if ( ! is_object( $this->configuration_store ) || ! method_exists( $this->configuration_store, 'validate' ) || ! method_exists( $this->configuration_store, 'write' ) ) {
			return $this->release_before_write( $claim, $this->unavailable_error() );
		}

		$candidate = $current['snapshot']['configuration'];
		$candidate['schema_version'] = 3;
		$candidate['directory'] = $composition;
		if ( [] !== $this->configuration_store->validate( $candidate ) ) {
			return $this->release_before_write( $claim, $this->error( 'directory_configuration_invalid', 'Directory configuration is invalid.', 400 ) );
		}

		// Recheck the config revision and Native signature immediately before CAS.
		$fresh = $this->refresh_matches( $current );
		if ( is_wp_error( $fresh ) ) {
			return $this->release_before_write( $claim, $fresh );
		}

		$write = $this->configuration_store->write( $current['snapshot'], $candidate );
		if ( is_wp_error( $write ) || ! is_array( $write ) || empty( $write['ok'] ) || ! is_array( $write['snapshot'] ?? null ) || ! is_array( $write['snapshot']['configuration'] ?? null ) ) {
			return $this->handle_write_failure( $claim, $current, $write );
		}
		if ( ! $this->same_configuration( $write['snapshot']['configuration'], $candidate ) ) {
			return $this->mark_uncertain( $claim );
		}

		$final = $this->read_current();
		if (
			is_wp_error( $final )
			|| ! hash_equals( (string) ( $write['snapshot']['revision'] ?? '' ), (string) ( $final['snapshot']['revision'] ?? '' ) )
			|| ! hash_equals( $native_signature, (string) ( $final['catalogue']['native_signature'] ?? '' ) )
			|| ! $this->same_configuration( $final['snapshot']['configuration'] ?? [], $candidate )
		) {
			return $this->mark_uncertain( $claim );
		}

		$state = $this->admin_state_from_current( $final );
		if ( is_wp_error( $state ) ) {
			return $this->mark_uncertain( $claim );
		}
		$response = array_merge( $state, [ 'success' => true ] );
		if ( ! method_exists( $this->idempotency_store, 'complete' ) || true !== $this->idempotency_store->complete( $claim, $response, 200 ) ) {
			// A checkpoint can make a known saved result replayable. Never release a
			// claim after the configuration write may have happened.
			$checkpointed = method_exists( $this->idempotency_store, 'checkpoint' )
				&& true === $this->idempotency_store->checkpoint( $claim, $response, 200 );
			$completed = $checkpointed
				&& true === $this->idempotency_store->complete( $claim, $response, 200 );
			if ( ! $completed ) {
				return $this->mark_uncertain( $claim );
			}
		}
		return $response;
	}

	/** @return array|WP_Error */
	private function read_current( ?string $expected_configuration_revision = null, ?string $expected_native_signature = null ): array|WP_Error {
		if ( ! is_object( $this->configuration_store ) || ! method_exists( $this->configuration_store, 'read' ) || ! is_object( $this->catalogue ) || ! method_exists( $this->catalogue, 'snapshot' ) ) {
			return $this->unavailable_error();
		}

		$before = $this->configuration_store->read();
		if ( ! is_array( $before ) || empty( $before['ok'] ) || ! is_array( $before['configuration'] ?? null ) || ! is_string( $before['revision'] ?? null ) ) {
			return $this->configuration_read_error( $before );
		}
		$catalogue = $this->catalogue->snapshot();
		if ( is_wp_error( $catalogue ) ) {
			return $this->catalogue_error( $catalogue );
		}
		if ( ! is_array( $catalogue ) ) {
			return $this->unavailable_error();
		}
		$after = $this->configuration_store->read();
		if ( ! is_array( $after ) || empty( $after['ok'] ) || ! is_array( $after['configuration'] ?? null ) || ! is_string( $after['revision'] ?? null ) ) {
			return $this->configuration_read_error( $after );
		}

		$consistent = hash_equals( $before['revision'], $after['revision'] )
			&& hash_equals( $before['revision'], (string) ( $catalogue['configuration_revision'] ?? '' ) );
		if ( ! $consistent ) {
			if ( null !== $expected_configuration_revision && null !== $expected_native_signature && (
				! hash_equals( $expected_configuration_revision, $before['revision'] )
				|| ! hash_equals( $expected_configuration_revision, $after['revision'] )
				|| ! hash_equals( $expected_native_signature, (string) ( $catalogue['native_signature'] ?? '' ) )
			) ) {
				return $this->conflict_error();
			}
			return $this->unavailable_error();
		}
		if (
			! $this->valid_revision( $before['revision'] )
			|| ! $this->valid_revision( $catalogue['native_signature'] ?? null )
			|| ! $this->valid_revision( $catalogue['catalogue_revision'] ?? null )
			|| ! is_array( $catalogue['fields'] ?? null )
		) {
			return $this->unavailable_error();
		}

		$member_types = $this->read_member_types();
		if ( is_wp_error( $member_types ) ) {
			return $member_types;
		}

		$configuration = $after['configuration'];
		if ( array_key_exists( 'directory', $configuration ) ) {
			if ( ! is_array( $configuration['directory'] ) ) {
				return $this->configuration_invalid_error();
			}
			$composition = $configuration['directory'];
			$source = 'configured';
		} elseif ( IARF_Profile_Presets::active() ) {
			try {
				$composition = IARF_Profile_Presets::directory_composition( $catalogue, $member_types );
			} catch ( Throwable $error ) {
				return $this->unavailable_error();
			}
			if ( null === $composition ) {
				return $this->unavailable_error();
			}
			$source = 'iarf_preset';
		} else {
			if ( ! class_exists( 'IARF_Directory_Configuration' ) ) {
				return $this->unavailable_error();
			}
			$composition = IARF_Directory_Configuration::empty();
			$source = 'default';
		}

		return [
			'snapshot'     => $after,
			'catalogue'    => $catalogue,
			'composition'  => $composition,
			'source'       => $source,
			'member_types' => $member_types,
		];
	}

	private function read_member_types(): array|WP_Error {
		$reader = $this->member_types_reader;
		try {
			if ( is_callable( $reader ) ) {
				$types = $reader();
			} elseif ( is_array( $reader ) ) {
				$types = $reader;
			} elseif ( is_object( $reader ) ) {
				$method = null;
				foreach ( [ 'read', 'snapshot', 'member_types', 'get_member_types' ] as $candidate ) {
					if ( method_exists( $reader, $candidate ) ) {
						$method = $candidate;
						break;
					}
				}
				$types = null === $method ? null : $reader->{$method}();
			} else {
				$types = $this->wordpress_member_types();
			}
		} catch ( Throwable $error ) {
			return $this->unavailable_error();
		}
		if ( is_wp_error( $types ) ) {
			return $types;
		}
		if ( ! is_array( $types ) || ! array_is_list( $types ) ) {
			return $this->unavailable_error();
		}
		$seen = [];
		foreach ( $types as $type ) {
			if ( ! is_array( $type ) || ! is_string( $type['id'] ?? null ) || '' === $type['id'] || ! is_string( $type['label'] ?? null ) || '' === $type['label'] || isset( $seen[ $type['id'] ] ) ) {
				return $this->unavailable_error();
			}
			$seen[ $type['id'] ] = true;
		}
		return $types;
	}

	private function wordpress_member_types(): array|WP_Error {
		if ( ! function_exists( 'bp_get_member_types' ) ) {
			return $this->unavailable_error();
		}
		try {
			$types = bp_get_member_types( [], 'objects' );
		} catch ( Throwable $error ) {
			return $this->unavailable_error();
		}
		if ( ! is_array( $types ) ) {
			return $this->unavailable_error();
		}
		$registry = [];
		foreach ( $types as $slug => $type ) {
			if ( ! is_string( $slug ) || '' === $slug || ! is_object( $type ) || ( $type->name ?? null ) !== $slug ) {
				return $this->unavailable_error();
			}
			$labels = $type->labels ?? null;
			$singular = is_array( $labels ) ? ( $labels['singular_name'] ?? null ) : ( is_object( $labels ) ? ( $labels->singular_name ?? null ) : null );
			$registry[] = [ 'id' => $slug, 'label' => is_string( $singular ) && '' !== $singular ? $singular : $slug ];
		}
		return $registry;
	}


	private function mutation_current( string $expected_configuration_revision, string $expected_native_signature ): array|WP_Error {
		if ( ! $this->valid_revision( $expected_configuration_revision ) || ! $this->valid_revision( $expected_native_signature ) ) {
			return $this->error( 'directory_configuration_invalid', 'Directory configuration revisions are invalid.', 400 );
		}
		$current = $this->read_current( $expected_configuration_revision, $expected_native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if (
			! hash_equals( $current['snapshot']['revision'], $expected_configuration_revision )
			|| ! hash_equals( $current['catalogue']['native_signature'], $expected_native_signature )
		) {
			return $this->conflict_error();
		}
		return $current;
	}

	private function refresh_matches( array $current ): true|WP_Error {
		$fresh = $this->read_current( $current['snapshot']['revision'], $current['catalogue']['native_signature'] );
		if ( is_wp_error( $fresh ) ) {
			return $fresh;
		}
		if (
			! hash_equals( $current['snapshot']['revision'], $fresh['snapshot']['revision'] )
			|| ! hash_equals( $current['catalogue']['native_signature'], $fresh['catalogue']['native_signature'] )
		) {
			return $this->conflict_error();
		}
		return true;
	}

	private function preview_from_current( array $current, array $composition, ?bool $logged_in = null ): array|WP_Error {
		if ( ! class_exists( 'IARF_Directory_Configuration' ) ) {
			return $this->unavailable_error();
		}
		$errors = IARF_Directory_Configuration::validate( $composition );
		$catalogue_errors = IARF_Directory_Configuration::validate_catalogue( $composition, $current['catalogue'], $current['member_types'] );
		$errors = array_merge( $errors, $catalogue_errors );
		$schema = null;
		if ( [] === $errors ) {
			if ( ! class_exists( 'IARF_Directory_Schema' ) ) {
				return $this->unavailable_error();
			}
			if ( null === $logged_in ) {
				$logged_in = function_exists( 'get_current_user_id' ) && (int) get_current_user_id() > 0;
			}
			try {
				$compiled = IARF_Directory_Schema::compile( $composition, $current['catalogue'], $current['member_types'], $logged_in );
			} catch ( Throwable $error ) {
				return $this->unavailable_error();
			}
			if ( is_wp_error( $compiled ) ) {
				$data = $compiled->get_error_data();
				$compile_errors = is_array( $data ) && is_array( $data['errors'] ?? null ) ? $data['errors'] : [];
				$errors = array_merge( $errors, $compile_errors );
				if ( [] === $errors ) {
					$errors['schema'] = 'directory_schema_incompatible';
				}
			} else {
				$schema = $compiled;
			}
		}

		$impact_token = $this->impact_token( $composition, $current['snapshot']['revision'], $current['catalogue']['native_signature'] );
		if ( null === $impact_token ) {
			$errors['composition'] = 'directory_configuration_invalid';
		}
		return [
			'compatible'            => [] === $errors,
			'errors'                => $errors,
			'schema'                => [] === $errors ? $schema : null,
			'configuration_revision' => $current['snapshot']['revision'],
			'native_signature'      => $current['catalogue']['native_signature'],
			'impact_token'           => $impact_token ?? '',
		];
	}

	private function impact_token( array $composition, string $configuration_revision, string $native_signature ): ?string {
		$canonical = $this->canonicalize( [
			'composition'           => $composition,
			'configuration_revision' => $configuration_revision,
			'native_signature'      => $native_signature,
		] );
		$json = json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) ? hash( 'sha256', $json ) : null;
	}

	private function canonicalize( array $value ): array {
		if ( array_is_list( $value ) ) {
			return array_map( function( $item ) {
				return is_array( $item ) ? $this->canonicalize( $item ) : $item;
			}, $value );
		}
		ksort( $value, SORT_STRING );
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[ $key ] = $this->canonicalize( $item );
			}
		}
		return $value;
	}

	private function admin_state_from_current( array $current ): array|WP_Error {
		$eligibility = $this->eligibility( $current['catalogue']['fields'] );
		if ( is_wp_error( $eligibility ) ) {
			return $eligibility;
		}
		return [
			'configuration_revision' => $current['snapshot']['revision'],
			'native_signature'      => $current['catalogue']['native_signature'],
			'catalogue_revision'    => $current['catalogue']['catalogue_revision'],
			'source'                => $current['source'],
			'composition'           => $current['composition'],
			'eligibility'           => $eligibility,
		];
	}

	private function eligibility( array $fields ): array|WP_Error {
		if ( ! class_exists( 'IARF_Directory_Configuration' ) ) {
			return $this->unavailable_error();
		}
		$output = [];
		foreach ( $fields as $field_key => $field ) {
			if ( ! is_string( $field_key ) || ! is_array( $field ) ) {
				return $this->unavailable_error();
			}
			$filter = IARF_Directory_Configuration::filter_eligible( $field );
			$detail = IARF_Directory_Configuration::detail_eligible( $field );
			$reason = $filter || $detail ? null : $this->eligibility_reason( $field_key, $field );
			$output[] = [
				'field_key' => $field_key,
				'filter'    => (bool) $filter,
				'detail'    => $detail,
				'reason'    => $reason,
			];
		}
		return $output;
	}

	private function eligibility_reason( string $field_key, array $field ): string {
		if ( str_starts_with( $field_key, 'buddypress.' ) || ! preg_match( '/\A[a-z][a-z0-9_.-]{0,127}\z/D', $field_key ) ) {
			return 'field_unbound';
		}
		if ( 'buddypress' !== ( $field['source']['provider'] ?? null ) || ! is_int( $field['source']['field_id'] ?? null ) || $field['source']['field_id'] <= 0 ) {
			return 'field_unbound';
		}
		$policy = $field['policy'] ?? null;
		if ( ! is_array( $policy ) || true !== ( $policy['enabled'] ?? null ) ) {
			return 'field_disabled';
		}
		if ( true === ( $policy['archived'] ?? null ) ) {
			return 'field_archived';
		}
		$visibility = $field['visibility']['default_visibility'] ?? null;
		if ( ! in_array( $visibility, [ 'public', 'loggedin' ], true ) ) {
			return 'visibility_restricted';
		}
		if ( [] !== ( $field['member_types'] ?? null ) ) {
			return 'member_type_restricted';
		}
		$kinds = [ 'text', 'textarea', 'phone', 'url', 'number', 'date', 'single_choice', 'multi_choice' ];
		if ( ! in_array( $field['kind'] ?? null, $kinds, true ) ) {
			return 'field_type_unsupported';
		}
		return 'field_projection_unsupported';
	}

	private function handle_write_failure( $claim, array $current, $write ): WP_Error {
		$status = is_array( $write ) ? (int) ( $write['status'] ?? 503 ) : 503;
		if ( 409 === $status ) {
			return $this->release_before_write( $claim, $this->conflict_error() );
		}
		if ( 400 === $status ) {
			return $this->release_before_write( $claim, $this->error( 'directory_configuration_invalid', 'Directory configuration is invalid.', 400 ) );
		}
		$latest = $this->configuration_store->read();
		if ( is_array( $latest ) && ! empty( $latest['ok'] ) && $this->same_snapshot( $latest, $current['snapshot'] ) ) {
			return $this->release_before_write( $claim, $this->error( 'directory_storage_unavailable', 'Directory configuration could not be saved.', 503 ) );
		}
		return $this->mark_uncertain( $claim );
	}

	private function release_before_write( $claim, WP_Error $result ): WP_Error {
		$released = false;
		if ( is_object( $this->idempotency_store ) && method_exists( $this->idempotency_store, 'release_without_effects' ) ) {
			$released = true === $this->idempotency_store->release_without_effects( $claim );
		} elseif ( is_object( $this->idempotency_store ) && method_exists( $this->idempotency_store, 'release' ) ) {
			$released = true === $this->idempotency_store->release( $claim );
		}
		return $released ? $result : $this->error( 'directory_idempotency_unavailable', 'The directory update could not be safely finalized.', 503 );
	}

	private function mark_uncertain( $claim ): WP_Error {
		if ( is_object( $this->idempotency_store ) && method_exists( $this->idempotency_store, 'mark_ambiguous' ) ) {
			$this->idempotency_store->mark_ambiguous( $claim );
		}
		return $this->uncertain_error();
	}

	private function same_configuration( array $left, array $right ): bool {
		$left_json = json_encode( $this->canonicalize( $left ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		$right_json = json_encode( $this->canonicalize( $right ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $left_json ) && is_string( $right_json ) && hash_equals( $left_json, $right_json );
	}

	private function same_snapshot( array $left, array $right ): bool {
		return ! empty( $left['ok'] ) && ! empty( $right['ok'] )
			&& is_string( $left['revision'] ?? null )
			&& is_string( $right['revision'] ?? null )
			&& hash_equals( $left['revision'], $right['revision'] );
	}

	private function configuration_read_error( $read ): WP_Error {
		$status = is_array( $read ) ? (int) ( $read['status'] ?? 503 ) : 503;
		return 400 === $status ? $this->configuration_invalid_error() : $this->unavailable_error();
	}

	private function catalogue_error( WP_Error $error ): WP_Error {
		return 'profile_configuration_invalid' === $error->get_error_code() ? $this->configuration_invalid_error() : $this->unavailable_error();
	}

	private function configuration_invalid_error(): WP_Error {
		return $this->error( 'directory_configuration_invalid', 'Directory configuration is invalid.', 400 );
	}

	private function conflict_error(): WP_Error {
		return $this->error( 'directory_configuration_conflict', 'Directory settings changed. Reload and preview again.', 409 );
	}

	private function unavailable_error(): WP_Error {
		return $this->error( 'directory_settings_unavailable', 'Directory settings are unavailable.', 503 );
	}

	private function uncertain_error(): WP_Error {
		return $this->error( 'directory_settings_uncertain', 'The directory update could not be verified after saving.', 503 );
	}

	private function valid_revision( $revision ): bool {
		return is_string( $revision ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $revision );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
