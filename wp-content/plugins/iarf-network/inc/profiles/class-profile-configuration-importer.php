<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/directory/class-directory-configuration.php';

/**
 * Exports portable profile configuration bundles and imports them as closed
 * registration drafts without changing Native definitions or member data.
 */
final class IARF_Profile_Configuration_Importer {
	private IARF_Profile_Configuration_Store $store;
	private IARF_Profile_Field_Catalogue $catalogue;
	private IARF_Registration_Form_Compiler $compiler;
	private array $registry;
	private ?object $database;
	private ?array $member_types;

	/**
	 * Retain collaborators only; construction performs no storage or Native I/O.
	 *
	 * @param IARF_Profile_Configuration_Store $store Configuration Store.
	 * @param IARF_Profile_Field_Catalogue $catalogue Native field catalogue.
	 * @param IARF_Registration_Form_Compiler $compiler Registration compiler.
	 * @param array $registry Trusted integration registry.
	 * @param object|null $database Optional wpdb-shaped database.
	 * @param array|null $member_types Optional current member-type registry.
	 */
	public function __construct(
		IARF_Profile_Configuration_Store $store,
		IARF_Profile_Field_Catalogue $catalogue,
		IARF_Registration_Form_Compiler $compiler,
		array $registry = [],
		?object $database = null,
		?array $member_types = null
	) {
		$this->store = $store;
		$this->catalogue = $catalogue;
		$this->compiler = $compiler;
		$this->registry = $registry;
		$this->database = $database;
		$this->member_types = $member_types;
	}

	/**
	 * Export the current valid draft as an ID-independent bundle.
	 *
	 * @return array|WP_Error
	 */
	public function export( string $configuration_revision, string $native_signature ): array|WP_Error {
		if ( ! $this->valid_expected_revisions( $configuration_revision, $native_signature ) ) {
			return $this->invalid_error();
		}

		$current = $this->read_current_state( $configuration_revision, $native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}

		$draft = $current['configuration']['registration']['draft'] ?? null;
		$directory_only = null === $draft && array_key_exists( 'directory', $current['configuration'] );
		if ( ! is_array( $draft ) && ! $directory_only ) {
			return $this->error( 'profile_configuration_import_invalid', 'Profile configuration cannot be exported.', 400 );
		}
		if ( ! $directory_only ) {
			$compiled = $this->compile_current_draft( $current );
			if ( is_wp_error( $compiled ) ) {
				return $compiled;
			}
		}
		$bundle = IARF_Profile_Configuration_Codec::export( $current['configuration'], $current['catalogue'], $draft, $this->current_member_types() );
		if ( is_wp_error( $bundle ) ) {
			return $bundle;
		}

		$rechecked = $this->read_current_state( $configuration_revision, $native_signature );
		if ( is_wp_error( $rechecked ) ) {
			return $rechecked;
		}
		if ( ! $this->same_base_state( $current, $rechecked ) ) {
			return $this->conflict_error();
		}

		return [
			'configuration_revision' => $current['snapshot']['revision'],
			'native_signature'       => $current['catalogue']['native_signature'],
			'catalogue_revision'     => $current['catalogue']['catalogue_revision'],
			'bundle'                 => $bundle,
		];
	}

	/**
	 * Validate an import without opening a transaction or causing side effects.
	 *
	 * @return array|WP_Error
	 */
	public function preview_import( array $bundle, array $field_map, string $configuration_revision, string $native_signature ): array|WP_Error {
		if ( ! $this->valid_expected_revisions( $configuration_revision, $native_signature ) ) {
			return $this->invalid_error();
		}

		$current = $this->read_current_state( $configuration_revision, $native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}

		$preview = $this->build_preview( $current, $bundle, $field_map );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
		$rechecked = $this->read_current_state( $configuration_revision, $native_signature );
		if ( is_wp_error( $rechecked ) ) {
			return $rechecked;
		}
		if ( ! $this->same_base_state( $current, $rechecked ) ) {
			return $this->conflict_error();
		}

		return $preview;
	}

	/**
	 * Import a portable bundle as an inactive draft under checked Native and
	 * configuration locks.
	 *
	 * @return array|WP_Error
	 */
	public function apply_import( array $bundle, array $field_map, string $configuration_revision, string $native_signature, string $impact_token ): array|WP_Error {
		if ( ! $this->valid_expected_revisions( $configuration_revision, $native_signature ) ) {
			return $this->invalid_error();
		}

		$current = $this->read_current_state( $configuration_revision, $native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}

		$preview = $this->build_preview( $current, $bundle, $field_map );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
		if ( $this->registration_is_open( $current['configuration'] ) ) {
			return $this->conflict_error();
		}
		if ( ! $this->token_matches( $preview['impact_token'], $impact_token ) ) {
			return $this->conflict_error();
		}

		$database = $this->database();
		if ( null === $database ) {
			return $this->unavailable_error();
		}
		$tables = $this->definition_tables( $database );
		if ( is_wp_error( $tables ) || ! $this->tables_are_transactional( $database, $tables ) || ! class_exists( 'IARF_Database_Transaction_Control' ) ) {
			return $this->unavailable_error();
		}

		$transaction = new IARF_Database_Transaction_Control( $database );
		$initial_state = $transaction->transaction_state();
		if ( false !== $initial_state ) {
			return $this->unavailable_error();
		}

		$owned = false;
		try {
			[ $started, $state ] = $transaction->run_control_and_observe( 'START TRANSACTION' );
			$owned = true === $state;
			if ( ! $started || ! $owned ) {
				if ( $owned ) {
					return $this->rollback_failure( $transaction, $owned, $this->unavailable_error() );
				}
				return null === $state ? $this->uncertain_error() : $this->unavailable_error();
			}

			if ( ! $this->lock_definition_tables( $database, $tables ) ) {
				return $this->rollback_failure( $transaction, $owned, $this->unavailable_error() );
			}

			$locked = $this->read_current_state( $configuration_revision, $native_signature );
			if ( is_wp_error( $locked ) ) {
				return $this->rollback_failure( $transaction, $owned, $locked );
			}
			if ( $this->registration_is_open( $locked['configuration'] ) ) {
				return $this->rollback_failure( $transaction, $owned, $this->conflict_error() );
			}

			$locked_preview = $this->build_preview( $locked, $bundle, $field_map );
			if ( is_wp_error( $locked_preview ) ) {
				return $this->rollback_failure( $transaction, $owned, $locked_preview );
			}
			if ( ! $this->token_matches( $locked_preview['impact_token'], $impact_token ) || ! $this->same_base_state( $current, $locked ) ) {
				return $this->rollback_failure( $transaction, $owned, $this->conflict_error() );
			}

			$write = $this->store->write( $locked['snapshot'], $locked_preview['candidate_configuration'] );
			if ( empty( $write['ok'] ) || ! is_array( $write['snapshot'] ) ) {
				$error = 409 === $write['status'] ? $this->conflict_error() : $this->unavailable_error();
				return $this->rollback_failure( $transaction, $owned, $error );
			}

			$before_commit = $this->read_current_state( null, $native_signature );
			if ( is_wp_error( $before_commit ) || ! $this->same_configuration( $locked_preview['candidate_configuration'], $before_commit['configuration'] ?? [] ) || ! hash_equals( $native_signature, $before_commit['catalogue']['native_signature'] ?? '' ) ) {
				return $this->rollback_failure( $transaction, $owned, $this->unavailable_error() );
			}
			$before_commit_compiled = null;
			if ( is_array( $before_commit['configuration']['registration']['draft'] ?? null ) ) {
				$before_commit_compiled = $this->compile_current_draft( $before_commit );
				if ( is_wp_error( $before_commit_compiled ) ) {
					return $this->rollback_failure( $transaction, $owned, $this->unavailable_error() );
				}
			}

			[ $committed, $commit_state ] = $transaction->run_control_and_observe( 'COMMIT AND NO CHAIN NO RELEASE' );
			if ( ! $committed || false !== $commit_state ) {
				$owned = true === $commit_state;
				if ( $owned ) {
					$this->rollback_failure( $transaction, $owned, $this->uncertain_error() );
				}
				return $this->uncertain_error();
			}
			$owned = false;

			$after_commit = $this->read_current_state( null, $native_signature );
			if ( is_wp_error( $after_commit ) || ! $this->same_configuration( $locked_preview['candidate_configuration'], $after_commit['configuration'] ?? [] ) || ! hash_equals( $native_signature, $after_commit['catalogue']['native_signature'] ?? '' ) ) {
				return $this->uncertain_error();
			}
			$compiled = null;
			if ( is_array( $after_commit['configuration']['registration']['draft'] ?? null ) ) {
				$compiled = $this->compile_current_draft( $after_commit );
				if ( is_wp_error( $compiled ) ) {
					return $this->uncertain_error();
				}
			}

			return [
				'success'               => true,
				'configuration_revision' => $after_commit['snapshot']['revision'],
				'native_signature'       => $after_commit['catalogue']['native_signature'],
				'catalogue_revision'     => $after_commit['catalogue']['catalogue_revision'],
				'compiled_revision'      => is_array( $compiled ) ? $compiled['revision'] : null,
				'registration_enabled'   => false,
			];
		} catch ( Throwable $error ) {
			return $owned ? $this->rollback_failure( $transaction, $owned, $this->unavailable_error() ) : $this->uncertain_error();
		}
	}

	/** @return array|WP_Error */
	private function read_current_state( ?string $expected_configuration_revision, ?string $expected_native_signature ): array|WP_Error {
		try {
			$before = $this->store->read();
			if ( empty( $before['ok'] ) || ! is_array( $before['configuration'] ?? null ) || ! is_string( $before['revision'] ?? null ) ) {
				return $this->unavailable_error();
			}
			$catalogue = $this->catalogue->snapshot();
			if ( is_wp_error( $catalogue ) ) {
				return $catalogue;
			}
			$after = $this->store->read();
			if ( empty( $after['ok'] ) || ! is_array( $after['configuration'] ?? null ) || ! is_string( $after['revision'] ?? null ) ) {
				return $this->unavailable_error();
			}
			if ( $before['revision'] !== $after['revision'] || $before['raw'] !== $after['raw'] || $catalogue['configuration_revision'] !== $after['revision'] || ! is_string( $catalogue['native_signature'] ?? null ) || ! is_string( $catalogue['catalogue_revision'] ?? null ) || ! is_array( $catalogue['fields'] ?? null ) ) {
				return $this->conflict_error();
			}
			if ( ( null !== $expected_configuration_revision && ! hash_equals( $expected_configuration_revision, $after['revision'] ) ) || ( null !== $expected_native_signature && ! hash_equals( $expected_native_signature, $catalogue['native_signature'] ) ) ) {
				return $this->conflict_error();
			}

			return [ 'snapshot' => $after, 'configuration' => $after['configuration'], 'catalogue' => $catalogue ];
		} catch ( Throwable $error ) {
			return $this->unavailable_error();
		}
	}

	/** @return array|WP_Error */
	private function build_preview( array $current, array $bundle, array $field_map ): array|WP_Error {
		$member_types = $this->current_member_types();
		$candidate = IARF_Profile_Configuration_Codec::bind( $bundle, $field_map, $current['catalogue'], $current['configuration'], $member_types );
		if ( is_wp_error( $candidate ) ) {
			return $candidate;
		}
		$registration_form = $bundle['registration_form'] ?? null;
		if ( ( null !== $registration_form && ! is_array( $registration_form ) ) || ! is_array( $candidate['registration'] ?? null ) ) {
			return $this->invalid_error();
		}
		// A directory-only bundle carries no form: the site's draft stays as it is, and registration stays closed.
		if ( null !== $registration_form ) {
			$candidate['registration']['draft'] = $registration_form;
		}
		$candidate['registration']['enabled'] = false;
		if ( [] !== $this->store->validate( $candidate ) ) {
			return $this->invalid_error();
		}

		$native = $this->native_input_from_catalogue( $current['catalogue'] );
		if ( is_wp_error( $native ) ) {
			return $native;
		}
		$candidate_catalogue = $this->catalogue->project_configuration( $candidate, $native, $current['snapshot']['revision'] );
		if ( is_wp_error( $candidate_catalogue ) ) {
			return $candidate_catalogue;
		}
		$issue = $candidate_catalogue['issues'][0] ?? null;
		if ( is_array( $issue ) ) {
			return 'missing' === $issue['reason']
				? $this->error( 'profile_configuration_binding_missing', 'A configured profile field is unavailable.', 400 )
				: $this->error( 'profile_configuration_incompatible', 'Profile field configuration is incompatible with its native type.', 400 );
		}
		if ( array_key_exists( 'directory', $candidate ) ) {
			if ( null === $member_types && [] !== ( $candidate['directory']['member_types'] ?? [] ) ) {
				return $this->error( 'profile_configuration_bundle_incompatible', 'Profile configuration bundle is incompatible.', 400 );
			}
			$directory_errors = IARF_Directory_Configuration::validate_catalogue( $candidate['directory'], $candidate_catalogue, $member_types ?? [] );
			if ( [] !== $directory_errors ) {
				return $this->error( 'profile_configuration_bundle_incompatible', 'Profile configuration bundle is incompatible.', 400 );
			}
		}
		$registry = isset( $candidate['registration']['integrations'] ) ? IARF_Registration_Integration_Configuration::registry( $this->registry, $candidate['registration']['integrations'] ) : $this->registry;
		if ( is_wp_error( $registry ) ) return $registry;
		if ( isset( $candidate['registration']['integrations'] ) ) {
			$valid = IARF_Registration_Integration_Configuration::validate_catalogue( $candidate['registration']['integrations'], $candidate_catalogue );
			if ( is_wp_error( $valid ) ) return $valid;
		}
		$compiled = null;
		if ( is_array( $registration_form ) ) {
			$compiled = $this->compiler->compile( $registration_form, $candidate_catalogue, $registry );
			if ( is_wp_error( $compiled ) ) {
				return $compiled;
		}
		}
		$token = $this->impact_token( $bundle, $field_map, $current['snapshot']['revision'], $current['catalogue']['native_signature'] );
		if ( null === $token ) {
			return $this->invalid_error();
		}

		return [
			'base_configuration_revision' => $current['snapshot']['revision'],
			'base_native_signature'       => $current['catalogue']['native_signature'],
			'candidate_configuration'     => $candidate,
			'candidate_catalogue'         => $candidate_catalogue,
			'compiled_schema'             => $compiled,
			'impact_token'                => $token,
		];
	}

	private function native_input_from_catalogue( array $catalogue ): array|WP_Error {
		$fields = $catalogue['fields'] ?? null;
		$signature = $catalogue['native_signature'] ?? null;
		if ( ! is_array( $fields ) || ! is_string( $signature ) ) {
			return $this->unavailable_error();
		}
		$native_fields = [];
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || ! is_array( $field['source'] ?? null ) || 'buddypress' !== ( $field['source']['provider'] ?? null ) || ! is_int( $field['source']['field_id'] ?? null ) ) {
				return $this->unavailable_error();
			}
			unset( $field['field_key'], $field['semantic_role'], $field['policy'] );
			$native_fields[] = $field;
		}
		return [ 'fields' => $native_fields, 'native_signature' => $signature ];
	}

	private function impact_token( array $bundle, array $field_map, string $configuration_revision, string $native_signature ): ?string {
		$material = new stdClass();
		$material->bundle = $this->canonicalize( $bundle );
		$material->field_map = $this->canonicalize( $field_map );
		$material->configuration_revision = $configuration_revision;
		$material->native_signature = $native_signature;
		$json = json_encode( $material, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) ? hash( 'sha256', $json ) : null;
	}

	/** Convert associative maps to sorted objects while preserving list order. */
	private function canonicalize( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( [] === $value || array_is_list( $value ) ) {
			return array_map( [ $this, 'canonicalize' ], $value );
		}
		$keys = array_keys( $value );
		sort( $keys, SORT_STRING );
		$output = new stdClass();
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) ) {
				return null;
			}
			$output->{$key} = $this->canonicalize( $value[ $key ] );
		}
		return $output;
	}

	private function token_matches( string $expected, string $actual ): bool {
		return 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $actual ) && hash_equals( $expected, $actual );
	}

	private function same_base_state( array $left, array $right ): bool {
		return ( $left['snapshot']['revision'] ?? null ) === ( $right['snapshot']['revision'] ?? null )
			&& ( $left['snapshot']['raw'] ?? null ) === ( $right['snapshot']['raw'] ?? null )
			&& ( $left['catalogue']['native_signature'] ?? null ) === ( $right['catalogue']['native_signature'] ?? null )
			&& ( $left['catalogue']['catalogue_revision'] ?? null ) === ( $right['catalogue']['catalogue_revision'] ?? null );
	}

	private function same_configuration( array $left, array $right ): bool {
		return $this->same_value( $left, $right );
	}

	private function same_value( $left, $right ): bool {
		if ( ! is_array( $left ) || ! is_array( $right ) ) {
			return $left === $right;
		}
		if ( array_is_list( $left ) && array_is_list( $right ) ) {
			if ( count( $left ) !== count( $right ) ) {
				return false;
			}
			foreach ( $left as $index => $value ) {
				if ( ! $this->same_value( $value, $right[ $index ] ) ) {
					return false;
				}
			}
			return true;
		}
		if ( count( $left ) !== count( $right ) ) {
			return false;
		}
		$left_keys = array_keys( $left );
		$right_keys = array_keys( $right );
		sort( $left_keys, SORT_STRING );
		sort( $right_keys, SORT_STRING );
		if ( $left_keys !== $right_keys ) {
			return false;
		}
		foreach ( $left_keys as $key ) {
			if ( ! $this->same_value( $left[ $key ], $right[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	private function compile_current_draft( array $current ): array|WP_Error {
		$draft = $current['configuration']['registration']['draft'] ?? null;
		if ( ! is_array( $draft ) ) {
			return $this->invalid_error();
		}
		$registry = isset( $current['configuration']['registration']['integrations'] ) ? IARF_Registration_Integration_Configuration::registry( $this->registry, $current['configuration']['registration']['integrations'] ) : $this->registry;
		if ( is_wp_error( $registry ) ) return $registry;
		return $this->compiler->compile( $draft, $current['catalogue'], $registry );
	}

	private function registration_is_open( array $configuration ): bool {
		$registration = $configuration['registration'] ?? null;
		return is_array( $registration ) && true === ( $registration['enabled'] ?? true ) && is_string( $registration['active_revision'] ?? null );
	}

	/** Return the injected or current Native member-type registry when available. */
	private function current_member_types(): ?array {
		if ( null !== $this->member_types ) {
			return $this->member_types;
		}
		if ( ! function_exists( 'bp_get_member_types' ) ) {
			return null;
		}
		try {
			$types = bp_get_member_types( [], 'objects' );
		} catch ( Throwable $error ) {
			return null;
		}
		if ( ! is_array( $types ) ) {
			return null;
		}
		$output = [];
		foreach ( $types as $key => $type ) {
			if ( ! is_string( $key ) || '' === $key || ! is_object( $type ) || ! is_string( $type->name ?? null ) || '' === $type->name || $key !== $type->name ) {
				return null;
			}
			$labels = $type->labels ?? null;
			$singular_name = is_array( $labels ) ? ( $labels['singular_name'] ?? null ) : ( is_object( $labels ) ? ( $labels->singular_name ?? null ) : null );
			$output[] = [ 'id' => $key, 'label' => is_string( $singular_name ) && '' !== $singular_name ? $singular_name : $key ];
		}
		return $output;
	}

	private function valid_expected_revisions( string $configuration_revision, string $native_signature ): bool {
		return 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $configuration_revision )
			&& 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $native_signature );
	}

	private function database(): ?object {
		$database = $this->database;
		if ( null === $database ) {
			$database = $GLOBALS['wpdb'] ?? null;
		}
		if ( ! is_object( $database ) || ! isset( $database->options ) ) {
			return null;
		}
		foreach ( [ 'prepare', 'query', 'get_var', 'get_row', 'get_results', 'suppress_errors' ] as $method ) {
			if ( ! method_exists( $database, $method ) ) {
				return null;
			}
		}
		if ( ! property_exists( $database, 'last_error' ) ) {
			return null;
		}
		return $database;
	}

	/** @return array|WP_Error */
	private function definition_tables( object $database ): array|WP_Error {
		$bp = $GLOBALS['bp'] ?? null;
		if ( function_exists( 'buddypress' ) ) {
			try {
				$candidate = buddypress();
				if ( is_object( $candidate ) ) {
					$bp = $candidate;
				}
			} catch ( Throwable $error ) {
				return $this->unavailable_error();
			}
		}
		$profile = is_object( $bp ) ? ( $bp->profile ?? null ) : null;
		$groups = is_object( $profile ) ? ( $profile->table_name_groups ?? null ) : null;
		$fields = is_object( $profile ) ? ( $profile->table_name_fields ?? null ) : null;
		$metadata = is_object( $profile ) ? ( $profile->table_name_meta ?? null ) : null;
		$options = $database->options ?? null;
		$tables = [ $groups, $fields, $metadata, $options ];
		foreach ( $tables as $table ) {
			if ( ! is_string( $table ) || ! preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) {
				return $this->unavailable_error();
			}
		}
		return $tables;
	}

	private function tables_are_transactional( object $database, array $tables ): bool {
		foreach ( $tables as $table ) {
			$database->last_error = '';
			try {
				$query = $database->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s LIMIT 1', $table );
				$engine = is_string( $query ) ? $database->get_var( $query ) : null;
			} catch ( Throwable $error ) {
				return false;
			}
			if ( ! $this->has_clean_error( $database ) || 'InnoDB' !== $engine ) {
				return false;
			}
		}
		return true;
	}

	private function lock_definition_tables( object $database, array $tables ): bool {
		[ $groups, $fields, $metadata, $options ] = $tables;
		foreach ( [ $groups, $fields, $metadata ] as $table ) {
			$database->last_error = '';
			try {
				$query = $database->prepare( 'SELECT id FROM %i ORDER BY id ASC LIMIT 20001 FOR UPDATE', $table );
				$rows = is_string( $query ) ? $database->get_results( $query ) : false;
			} catch ( Throwable $error ) {
				return false;
			}
			if ( ! is_array( $rows ) || count( $rows ) > 20000 || ! $this->has_clean_error( $database ) ) {
				return false;
			}
			$previous_id = 0;
			foreach ( $rows as $row ) {
				$id = $this->strict_positive_integer( is_object( $row ) ? ( $row->id ?? null ) : null );
				if ( null === $id || $id <= $previous_id ) {
					return false;
				}
				$previous_id = $id;
			}
		}

		$database->last_error = '';
		try {
			$query = $database->prepare( 'SELECT option_name FROM %i WHERE option_name = %s ORDER BY option_name ASC LIMIT 2 FOR UPDATE', $options, IARF_Profile_Configuration_Store::OPTION );
			$rows = is_string( $query ) ? $database->get_results( $query ) : false;
		} catch ( Throwable $error ) {
			return false;
		}
		if ( ! is_array( $rows ) || count( $rows ) > 1 || ! $this->has_clean_error( $database ) ) {
			return false;
		}
		return [] === $rows || ( 1 === count( $rows ) && is_object( $rows[0] ) && IARF_Profile_Configuration_Store::OPTION === ( $rows[0]->option_name ?? null ) );
	}

	private function strict_positive_integer( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : null;
		}
		if ( ! is_string( $value ) || ! preg_match( '/\A[1-9][0-9]*\z/D', $value ) ) {
			return null;
		}
		$integer = filter_var( $value, FILTER_VALIDATE_INT );
		return is_int( $integer ) && $integer > 0 ? $integer : null;
	}

	private function has_clean_error( object $database ): bool {
		return is_string( $database->last_error ?? null ) && '' === $database->last_error;
	}

	private function rollback_failure( IARF_Database_Transaction_Control $transaction, bool &$owned, WP_Error $error ): WP_Error {
		if ( ! $owned || true !== $transaction->transaction_state() ) {
			$owned = false;
			return $this->uncertain_error();
		}
		[ $rolled_back, $state ] = $transaction->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
		$owned = false;
		return $rolled_back && false === $state ? $error : $this->uncertain_error();
	}

	private function unavailable_error(): WP_Error {
		return $this->error( 'profile_configuration_import_unavailable', 'Profile configuration import is unavailable.', 503 );
	}

	private function uncertain_error(): WP_Error {
		return $this->error( 'profile_configuration_import_uncertain', 'Profile configuration import could not be confirmed. Read the current configuration before retrying.', 503 );
	}

	private function conflict_error(): WP_Error {
		return $this->error( 'profile_configuration_import_conflict', 'Profile configuration changed or the import is no longer valid. Refresh and retry.', 409 );
	}

	private function invalid_error(): WP_Error {
		return $this->error( 'profile_configuration_import_invalid', 'Profile configuration bundle is invalid.', 400 );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
