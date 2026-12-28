<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-registration-field-visibility.php';

/**
 * Coordinates draft, publication, and restore operations for the inactive form.
 */
final class IARF_Registration_Form_Service {
	private IARF_Profile_Configuration_Store $configuration_store;
	private IARF_Profile_Field_Catalogue $catalogue;
	private IARF_Registration_Form_Compiler $compiler;
	private IARF_Registration_Snapshot_Store $snapshot_store;
	private array $registry;
	private array $base_registry;
	private ?array $managed_integrations = null;
	private array $prospective_member_types;
	private ?string $release = null;
	private const COMPILED_FORM_TRANSIENT = 'iarf_registration_compiled_form_v1';
	private const COMPILED_FORM_LIFETIME = 86400;

	public function __construct(
		IARF_Profile_Configuration_Store $configuration_store,
		IARF_Profile_Field_Catalogue $catalogue,
		IARF_Registration_Form_Compiler $compiler,
		IARF_Registration_Snapshot_Store $snapshot_store,
		array $registry = [],
		array $prospective_member_types = [],
		?string $release = null
	) {
		$this->configuration_store = $configuration_store;
		$this->catalogue = $catalogue;
		$this->compiler = $compiler;
		$this->snapshot_store = $snapshot_store;
		$this->registry = $registry;
		$this->base_registry = $registry;
		$this->prospective_member_types = $prospective_member_types;
		$this->release = $release;
	}

	/** Read saved declarative data, or an explicit migration template for the legacy preset. */
	public function read_integration_configuration(): array|WP_Error {
		$current = $this->read_current();
		if ( is_wp_error( $current ) ) return $current;
		$data = $current['configuration']['registration']['integrations'] ?? null;
		$source = null === $data ? 'empty' : 'managed';
		if ( null === $data && IARF_Profile_Presets::active() ) {
			$template = IARF_Profile_Presets::registration_template( $current['catalogue'] );
			if ( is_wp_error( $template ) ) return $template;
			if ( is_array( $template ) ) {
				$data = $template;
				$source = 'legacy_preset';
			}
		}
		return [ 'configuration_revision' => $current['snapshot']['revision'], 'native_signature' => $current['catalogue']['native_signature'], 'source' => $source, 'integrations' => $data ?? IARF_Registration_Integration_Configuration::empty() ];
	}

	public function preview_integration_configuration( array $integrations, string $configuration_revision, string $native_signature ): array|WP_Error {
		$current = $this->mutation_current( $configuration_revision, $native_signature );
		if ( is_wp_error( $current ) ) return $current;
		$result = $this->integration_preview( $current, $integrations );
		if ( is_wp_error( $result ) ) return $result;
		$fresh = $this->refresh_matches( $current );
		return is_wp_error( $fresh ) ? $fresh : $result;
	}

	public function save_integration_configuration( array $integrations, string $configuration_revision, string $native_signature, string $impact_token ): array|WP_Error {
		$current = $this->mutation_current( $configuration_revision, $native_signature );
		if ( is_wp_error( $current ) ) return $current;
		$preview = $this->integration_preview( $current, $integrations );
		if ( is_wp_error( $preview ) ) return $preview;
		if ( ! $this->valid_revision( $impact_token ) || ! hash_equals( $preview['impact_token'], $impact_token ) ) return $this->conflict_error();
		if ( ! $preview['compatible'] ) return $this->error( 'registration_configuration_invalid', 'Registration integration configuration is invalid.', 400 );
		$fresh = $this->refresh_matches( $current );
		if ( is_wp_error( $fresh ) ) return $fresh;
		$candidate = $current['configuration'];
		$candidate['schema_version'] = max( $candidate['schema_version'], 2 );
		$candidate['registration']['integrations'] = $integrations;
		return $this->commit_candidate( $current, $candidate );
	}

	private function integration_preview( array $current, array $integrations ): array|WP_Error {
		$valid = IARF_Registration_Integration_Configuration::validate_catalogue( $integrations, $current['catalogue'], $this->prospective_member_types );
		if ( is_wp_error( $valid ) ) return $valid;
		$registry = IARF_Registration_Integration_Configuration::registry( $this->base_registry, $integrations );
		if ( is_wp_error( $registry ) ) return $registry;
		$compositions = [ 'draft' => $current['registration']['draft'] ];
		$active = $current['registration']['active_revision'];
		if ( is_string( $active ) ) {
			$snapshot = $this->snapshot_store->read( $active );
			if ( is_wp_error( $snapshot ) || ! is_array( $snapshot ) ) return $this->error( 'registration_unavailable', 'Registration is unavailable.', 503 );
			$compositions['active'] = $snapshot['composition'];
		}
		$errors = [];
		foreach ( $compositions as $kind => $composition ) {
			if ( null === $composition ) continue;
			$after = $this->compile_errors( $composition, $current['catalogue'], $registry, true );
			if ( [] === $after ) continue;
			// A change may not break anything new, and the published form must still compile for
			// visitors. Problems a form already had under a newer strict rule do not block unrelated
			// integration saves; the builder reports those.
			$blocking = array_diff_assoc( $after, $this->compile_errors( $composition, $current['catalogue'], $this->registry, true ) );
			if ( 'active' === $kind ) $blocking += $this->compile_errors( $composition, $current['catalogue'], $registry, false );
			if ( [] !== $blocking ) $errors[ $kind ] = $blocking;
		}
		return [ 'compatible' => [] === $errors, 'errors' => $errors, 'configuration_revision' => $current['snapshot']['revision'], 'native_signature' => $current['catalogue']['native_signature'], 'impact_token' => IARF_Registration_Integration_Configuration::hash( [ 'integrations' => $integrations, 'configuration_revision' => $current['snapshot']['revision'], 'native_signature' => $current['catalogue']['native_signature'] ] ) ];
	}

	/** @return array|WP_Error */
	public function read_admin_state(): array|WP_Error {
		$current = $this->read_current();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$registration = $current['registration'];
		$history_snapshots = $this->snapshot_store->read_many( $registration['history'] );
		if ( is_wp_error( $history_snapshots ) ) {
			return $this->map_snapshot_error( $history_snapshots );
		}

		$active_snapshot = null;
		if ( is_string( $registration['active_revision'] ) ) {
			$active_snapshot = $history_snapshots[ $registration['active_revision'] ] ?? null;
		}
		$active_composition = is_array( $active_snapshot ) ? $active_snapshot['composition'] : null;
		return [
			'configuration_revision' => $current['snapshot']['revision'],
			'native_signature'       => $current['catalogue']['native_signature'],
			'catalogue_revision'     => $current['catalogue']['catalogue_revision'],
			'enabled'                => $registration['enabled'],
			'draft'                  => $registration['draft'],
			'draft_compilation'      => $this->compilation_result( $registration['draft'], $current['catalogue'], false ),
			'active_revision'        => $registration['active_revision'],
			'active_composition'     => $active_composition,
			'active_compilation'     => $this->compilation_result( $active_composition, $current['catalogue'], true ),
			'history'                => $this->history_projection( $registration['history'], $history_snapshots ),
		];
	}

	/** @return array|WP_Error */
	public function read_public_schema(): array|WP_Error {
		$form = $this->read_public_form();
		return is_wp_error( $form ) ? $form : IARF_Registration_Field_Visibility::attach( $form['schema'], $form['catalogue']['fields'], $form['registry']['controls'] ?? [] );
	}

	/**
	 * The compiled public form, read once for a view. The compiled form is kept under a key of everything it is
	 * compiled from, so a change to any of those is seen at the next view.
	 */
	public function read_public_form(): array|WP_Error {
		$current = $this->read_current();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$revision = $this->admitted_revision( $current );
		if ( is_wp_error( $revision ) ) {
			return $revision;
		}
		$key = $this->compiled_form_key( $current, $revision );
		$schema = null === $key ? null : $this->remembered_compiled_form( $key );
		if ( null !== $schema ) {
			// The remembered form still needs its immutable snapshot, as a compile would: a missing row fails the read.
			$snapshot = $this->snapshot_store->read( $revision );
			if ( is_wp_error( $snapshot ) ) {
				return $this->map_snapshot_error( $snapshot );
			}
			if ( null === $snapshot ) {
				return $this->error( 'registration_unavailable', 'Registration is unavailable.', 503 );
			}
		} else {
			$context = $this->read_submission_context( $current );
			if ( is_wp_error( $context ) ) {
				return $context;
			}
			$schema = $context['schema'];
			if ( null !== $key ) {
				$this->remember_compiled_form( $key, $schema );
			}
		}
		return [ 'schema' => $schema, 'catalogue' => $current['catalogue'], 'registry' => $this->registry ];
	}

	/**
	 * The compiled published form, open or closed, for declaring its text.
	 *
	 * Null when no form is published or the published form no longer compiles
	 * (visitors are then shown none); an error only when storage cannot be read.
	 */
	public function read_active_schema(): array|WP_Error|null {
		$current = $this->read_current();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$revision = $current['registration']['active_revision'];
		if ( ! is_string( $revision ) ) {
			return null;
		}
		$snapshot = $this->snapshot_store->read( $revision );
		if ( is_wp_error( $snapshot ) ) {
			return $this->map_snapshot_error( $snapshot );
		}
		if ( null === $snapshot ) {
			return null;
		}
		$compiled = $this->compile_composition( $snapshot['composition'], $current['catalogue'] );
		return is_wp_error( $compiled ) ? null : $compiled;
	}

	/**
	 * Private matching server snapshots for answer admission and submission. A caller that has just read the current
	 * state may pass it in; the matching check still re-reads it, as a submission always has.
	 */
	public function read_submission_context( ?array $current = null ): array|WP_Error {
		if ( null === $current ) {
			$current = $this->read_current();
			if ( is_wp_error( $current ) ) {
				return $current;
			}
		}
		$revision = $this->admitted_revision( $current );
		if ( is_wp_error( $revision ) ) {
			return $revision;
		}
		$snapshot = $this->snapshot_store->read( $revision );
		if ( is_wp_error( $snapshot ) ) {
			return $this->map_snapshot_error( $snapshot );
		}
		if ( null === $snapshot ) {
			return $this->error( 'registration_unavailable', 'Registration is unavailable.', 503 );
		}
		$compiled = $this->compile_composition( $snapshot['composition'], $current['catalogue'] );
		if ( is_wp_error( $compiled ) ) {
			return $this->error( 'registration_unavailable', 'Registration is unavailable.', 503 );
		}
		$outputs = $this->compiler->profile_outputs( $compiled, $current['catalogue'], $this->registry, $this->prospective_member_types );
		if ( is_wp_error( $outputs ) ) {
			return $this->error( 'registration_unavailable', 'Registration is unavailable.', 503 );
		}
		$rechecked = $this->refresh_matches( $current );
		if ( is_wp_error( $rechecked ) ) {
			return $rechecked;
		}
		return [
			'schema' => $compiled,
			'catalogue' => $current['catalogue'],
			'configuration_revision' => $current['snapshot']['revision'],
			'profile_outputs' => $outputs,
			// Private compilation inputs; public reads project only the compiled schema.
			'composition' => $snapshot['composition'],
			'registry' => $this->registry,
			'prospective_member_types' => $this->prospective_member_types,
		];
	}

	/** The active revision of an open registration, else the refusal a visitor sees. */
	private function admitted_revision( array $current ): string|WP_Error {
		if ( ! $current['registration']['enabled'] ) {
			return $this->error( 'registration_closed', 'Registration is closed.', 403 );
		}
		$revision = $current['registration']['active_revision'];
		return is_string( $revision ) ? $revision : $this->error( 'registration_unavailable', 'Registration is unavailable.', 503 );
	}

	/**
	 * The key a compiled form is kept under: each input the compile reads, with the release that runs it. Null when
	 * the release or the transient API is unavailable, in which case nothing is kept.
	 */
	private function compiled_form_key( array $current, string $revision ): ?string {
		$release = $this->release ?? self::plugin_release();
		if ( '' === $release || ! function_exists( 'get_transient' ) || ! function_exists( 'set_transient' ) ) {
			return null;
		}
		try {
			$material = $this->canonicalize( [
				'release'                  => $release,
				'configuration'            => $current['snapshot']['revision'],
				'composition'              => $revision,
				'native_signature'         => $current['catalogue']['native_signature'],
				'catalogue_revision'       => $current['catalogue']['catalogue_revision'],
				'registry'                 => $this->registry,
				'prospective_member_types' => $this->prospective_member_types,
			] );
			return hash( 'sha256', json_encode( $material, JSON_THROW_ON_ERROR ) );
		} catch ( JsonException $error ) {
			return null;
		}
	}

	private function remembered_compiled_form( string $key ): ?array {
		$stored = get_transient( self::COMPILED_FORM_TRANSIENT );
		return is_array( $stored ) && ( $stored['key'] ?? null ) === $key && is_array( $stored['schema'] ?? null ) ? $stored['schema'] : null;
	}

	private function remember_compiled_form( string $key, array $schema ): void {
		set_transient( self::COMPILED_FORM_TRANSIENT, [ 'key' => $key, 'schema' => $schema ], self::COMPILED_FORM_LIFETIME );
	}

	/** The release from the plugin header, which each release changes; '' when the header cannot be read. */
	private static function plugin_release(): string {
		$main = dirname( __DIR__, 2 ) . '/iarf-network.php';
		$header = is_readable( $main ) ? file_get_contents( $main, false, null, 0, 8192 ) : false;
		return is_string( $header ) && 1 === preg_match( '/^\s*\*?\s*Version:\s*(\S+)/m', $header, $match ) ? $match[1] : '';
	}

	/** @return array|WP_Error */
	public function preview_draft( array $composition, string $expected_configuration_revision, string $expected_native_signature ): array|WP_Error {
		$current = $this->mutation_current( $expected_configuration_revision, $expected_native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$result = $this->compilation_result( $composition, $current['catalogue'], false );
		$rechecked = $this->refresh_matches( $current );
		return is_wp_error( $rechecked ) ? $rechecked : $result;
	}

	/**
	 * Preview a form composition and evaluate synthetic, non-account answers.
	 *
	 * @return array|WP_Error
	 */
	public function test_draft( array $composition, array $answers, string $expected_configuration_revision, string $expected_native_signature ): array|WP_Error {
		$current = $this->mutation_current( $expected_configuration_revision, $expected_native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( ! $this->test_answers_are_safe( $composition, $answers ) ) {
			return $this->test_answers_invalid_error();
		}

		$compilation = $this->compilation_result( $composition, $current['catalogue'], false );
		$evaluation = null;
		if ( $compilation['ok'] ) {
			$evaluation = $this->compiler->evaluate( $compilation['schema'], $answers );
		}
		$rechecked = $this->refresh_matches( $current );
		if ( is_wp_error( $rechecked ) ) {
			return $rechecked;
		}
		if ( is_wp_error( $evaluation ) ) {
			return $this->test_answers_invalid_error();
		}

		return [
			'compilation' => $compilation,
			'evaluation'  => $compilation['ok'] ? $evaluation : null,
		];
	}

	/** @return array|WP_Error */
	public function apply_draft_operations( array $operations, string $expected_configuration_revision, string $expected_native_signature ): array|WP_Error {
		$current = $this->mutation_current( $expected_configuration_revision, $expected_native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}

		$composition = $this->current_draft_composition( $current );
		if ( is_wp_error( $composition ) ) {
			return $composition;
		}

		$candidate = IARF_Registration_Draft_Operations::apply( $composition, $operations );
		if ( is_wp_error( $candidate ) ) {
			return $candidate;
		}
		$compiled = $this->compile_composition( $candidate, $current['catalogue'], true );
		if ( is_wp_error( $compiled ) ) {
			return $compiled;
		}

		return $this->save_draft( $candidate, $expected_configuration_revision, $expected_native_signature );
	}

	/**
	 * Apply draft operations and report the compilation without writing anything.
	 *
	 * @return array|WP_Error
	 */
	public function preview_draft_operations( array $operations, string $expected_configuration_revision, string $expected_native_signature ): array|WP_Error {
		$current = $this->mutation_current( $expected_configuration_revision, $expected_native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$composition = $this->current_draft_composition( $current );
		if ( is_wp_error( $composition ) ) {
			return $composition;
		}
		$candidate = IARF_Registration_Draft_Operations::apply( $composition, $operations );
		if ( is_wp_error( $candidate ) ) {
			return $candidate;
		}
		$compilation = $this->compilation_result( $candidate, $current['catalogue'], false );
		$rechecked = $this->refresh_matches( $current );
		if ( is_wp_error( $rechecked ) ) {
			return $rechecked;
		}
		return [
			'ok'          => $compilation['ok'],
			'composition' => $candidate,
			'compilation' => [
				'ok'         => $compilation['ok'],
				'error_code' => $compilation['error_code'],
				'errors'     => $compilation['errors'],
			],
		];
	}

	/** The draft, or the active composition when no draft has been saved yet. */
	private function current_draft_composition( array $current ): array|WP_Error {
		$composition = $current['registration']['draft'];
		if ( is_array( $composition ) ) {
			return $composition;
		}
		$active_revision = $current['registration']['active_revision'];
		if ( ! is_string( $active_revision ) ) {
			return $this->draft_missing_error();
		}
		$snapshot = $this->snapshot_store->read( $active_revision );
		if ( is_wp_error( $snapshot ) ) {
			return $this->map_snapshot_error( $snapshot );
		}
		if ( ! is_array( $snapshot ) || ! is_array( $snapshot['composition'] ?? null ) ) {
			return $this->draft_missing_error();
		}
		return $snapshot['composition'];
	}

	/** @return array|WP_Error */
	public function save_draft( array $composition, string $expected_configuration_revision, string $expected_native_signature ): array|WP_Error {
		$current = $this->mutation_current( $expected_configuration_revision, $expected_native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$compiled = $this->compile_composition( $composition, $current['catalogue'], true );
		if ( is_wp_error( $compiled ) ) {
			return $compiled;
		}

		$candidate = $current['configuration'];
		$candidate['registration']['draft'] = $composition;
		if ( $this->same_value( $current['registration']['draft'], $composition ) ) {
			$rechecked = $this->refresh_matches( $current );
			if ( is_wp_error( $rechecked ) ) {
				return $rechecked;
			}
			return $this->success_state( $current );
		}
		if ( [] !== $this->configuration_store->validate( $candidate ) ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		$rechecked = $this->refresh_matches( $current );
		if ( is_wp_error( $rechecked ) ) {
			return $rechecked;
		}
		return $this->commit_candidate( $current, $candidate );
	}

	/** @return array|WP_Error */
	public function publish( string $expected_configuration_revision, string $expected_native_signature, int $administrator_id ): array|WP_Error {
		$current = $this->mutation_current( $expected_configuration_revision, $expected_native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( $administrator_id <= 0 ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		$composition = $current['registration']['draft'];
		if ( ! is_array( $composition ) ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		$compiled = $this->compile_composition( $composition, $current['catalogue'], true );
		if ( is_wp_error( $compiled ) ) {
			return $compiled;
		}
		$snapshot = $this->snapshot_store->create(
			$composition,
			$current['catalogue']['catalogue_revision'],
			$compiled['revision'],
			$administrator_id
		);
		if ( is_wp_error( $snapshot ) ) {
			return $this->map_snapshot_error( $snapshot );
		}
		$candidate = $current['configuration'];
		$candidate['registration']['active_revision'] = $snapshot['revision'];
		$candidate['registration']['history'] = $this->history_with_front( $snapshot['revision'], $current['registration']['history'] );
		if ( $this->same_value( $candidate, $current['configuration'] ) ) {
			$rechecked = $this->refresh_matches( $current );
			if ( is_wp_error( $rechecked ) ) {
				return $rechecked;
			}
			return $this->success_state( $current );
		}
		if ( [] !== $this->configuration_store->validate( $candidate ) ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		$rechecked = $this->refresh_matches( $current );
		if ( is_wp_error( $rechecked ) ) {
			return $rechecked;
		}
		return $this->commit_candidate( $current, $candidate );
	}

	/** @return array|WP_Error */
	public function restore( string $revision, string $expected_configuration_revision, string $expected_native_signature, int $administrator_id ): array|WP_Error {
		$current = $this->mutation_current( $expected_configuration_revision, $expected_native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( ! $this->valid_revision( $revision ) || $administrator_id <= 0 ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		if ( ! in_array( $revision, $current['registration']['history'], true ) ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		$selected = $this->snapshot_store->read( $revision );
		if ( is_wp_error( $selected ) || null === $selected ) {
			return $this->error( 'registration_storage_unavailable', 'Registration configuration is unavailable.', 503 );
		}
		$composition = $selected['composition'];
		$compiled = $this->compile_composition( $composition, $current['catalogue'] );
		if ( is_wp_error( $compiled ) ) {
			return $this->error( 'registration_unavailable', 'Registration is unavailable.', 503 );
		}
		$snapshot = $this->snapshot_store->create(
			$composition,
			$current['catalogue']['catalogue_revision'],
			$compiled['revision'],
			$administrator_id
		);
		if ( is_wp_error( $snapshot ) ) {
			return $this->map_snapshot_error( $snapshot );
		}
		$candidate = $current['configuration'];
		$candidate['registration']['draft'] = $composition;
		$candidate['registration']['active_revision'] = $snapshot['revision'];
		$candidate['registration']['history'] = $this->history_with_front( $snapshot['revision'], $current['registration']['history'] );
		if ( ! $this->same_value( $candidate, $current['configuration'] ) && [] !== $this->configuration_store->validate( $candidate ) ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		$rechecked = $this->refresh_matches( $current );
		if ( is_wp_error( $rechecked ) ) {
			return $rechecked;
		}
		if ( $this->same_value( $candidate, $current['configuration'] ) ) {
			return $this->success_state( $current );
		}
		return $this->commit_candidate( $current, $candidate );
	}

	/** @return array|WP_Error */
	public function set_enabled( bool $enabled, string $expected_configuration_revision, string $expected_native_signature ): array|WP_Error {
		$current = $this->mutation_current( $expected_configuration_revision, $expected_native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( $enabled && ! $this->active_form_is_valid( $current ) ) {
			return $this->error( 'registration_unavailable', 'Registration is unavailable.', 503 );
		}
		$candidate = $current['configuration'];
		$candidate['registration']['enabled'] = $enabled;
		if ( $this->same_value( $candidate, $current['configuration'] ) ) {
			$rechecked = $this->refresh_matches( $current );
			if ( is_wp_error( $rechecked ) ) {
				return $rechecked;
			}
			return $this->success_state( $current );
		}
		if ( [] !== $this->configuration_store->validate( $candidate ) ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		$rechecked = $this->refresh_matches( $current );
		if ( is_wp_error( $rechecked ) ) {
			return $rechecked;
		}
		return $this->commit_candidate( $current, $candidate );
	}

	private function read_current( ?string $expected_configuration_revision = null, ?string $expected_native_signature = null ): array|WP_Error {
		$before = $this->configuration_store->read();
		if ( empty( $before['ok'] ) ) {
			return $this->configuration_read_error( $before );
		}
		$catalogue = $this->catalogue->snapshot();
		if ( is_wp_error( $catalogue ) ) {
			return $this->catalogue_error( $catalogue );
		}
		$after = $this->configuration_store->read();
		if ( empty( $after['ok'] ) ) {
			return $this->configuration_read_error( $after );
		}
		if ( $before['revision'] !== $after['revision'] || $catalogue['configuration_revision'] !== $before['revision'] ) {
			if ( null !== $expected_configuration_revision && null !== $expected_native_signature && ( $before['revision'] !== $expected_configuration_revision || $after['revision'] !== $expected_configuration_revision || ( $catalogue['native_signature'] ?? null ) !== $expected_native_signature ) ) {
				return $this->conflict_error();
			}
			return $this->error( 'registration_unavailable', 'Registration is unavailable.', 503 );
		}
		if ( ! $this->valid_revision( $before['revision'] ) || ! $this->valid_revision( $catalogue['native_signature'] ?? null ) || ! $this->valid_revision( $catalogue['catalogue_revision'] ?? null ) || ! is_array( $catalogue['fields'] ?? null ) ) {
			return $this->error( 'registration_unavailable', 'Registration is unavailable.', 503 );
		}
		$managed = $before['configuration']['registration']['integrations'] ?? null;
		$registry = null === $managed ? IARF_Registration_Integration_Configuration::runtime_registry( $this->base_registry ) : IARF_Registration_Integration_Configuration::registry( $this->base_registry, $managed );
		if ( is_wp_error( $registry ) ) return $this->error( 'registration_unavailable', 'Registration is unavailable.', 503 );
		$this->managed_integrations = $managed;
		$this->registry = $registry;
		return [
			'snapshot'     => $before,
			'configuration'=> $before['configuration'],
			'catalogue'    => $catalogue,
			'registration' => $this->normalized_registration( $before['configuration'] ),
		];
	}

	private function mutation_current( string $expected_configuration_revision, string $expected_native_signature ): array|WP_Error {
		if ( ! $this->valid_revision( $expected_configuration_revision ) || ! $this->valid_revision( $expected_native_signature ) ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		$current = $this->read_current( $expected_configuration_revision, $expected_native_signature );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( ! hash_equals( $current['snapshot']['revision'], $expected_configuration_revision ) || ! hash_equals( $current['catalogue']['native_signature'], $expected_native_signature ) ) {
			return $this->conflict_error();
		}
		return $current;
	}

	private function refresh_matches( array $current ): true|WP_Error {
		$fresh = $this->read_current( $current['snapshot']['revision'], $current['catalogue']['native_signature'] );
		if ( is_wp_error( $fresh ) ) {
			return $fresh;
		}
		if ( ! hash_equals( $current['snapshot']['revision'], $fresh['snapshot']['revision'] ) || ! hash_equals( $current['catalogue']['native_signature'], $fresh['catalogue']['native_signature'] ) ) {
			return $this->conflict_error();
		}
		return true;
	}

	private function commit_candidate( array $current, array $candidate ): array|WP_Error {
		$write = $this->configuration_store->write( $current['snapshot'], $candidate );
		if ( empty( $write['ok'] ) || ! is_array( $write['snapshot'] ?? null ) || ! is_array( $write['snapshot']['configuration'] ?? null ) ) {
			$status = $write['status'];
			if ( 409 === $status ) {
				return $this->conflict_error();
			}
			if ( 400 === $status ) {
				return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
			}
			$latest = $this->configuration_store->read();
			if ( ! empty( $latest['ok'] ) && $this->same_snapshot( $latest, $current['snapshot'] ) ) {
				return $this->error( 'registration_storage_unavailable', 'Registration configuration is unavailable.', 503 );
			}
			return $this->uncertain_error();
		}
		if ( ! $this->same_configuration( $write['snapshot']['configuration'], $candidate ) ) {
			return $this->uncertain_error();
		}
		$state = $this->read_admin_state();
		if ( is_wp_error( $state ) || $state['configuration_revision'] !== $write['snapshot']['revision'] || $state['native_signature'] !== $current['catalogue']['native_signature'] ) {
			return $this->uncertain_error();
		}
		return [ 'success' => true, 'state' => $state ];
	}

	private function success_state( array $current ): array|WP_Error {
		$state = $this->read_admin_state();
		if ( is_wp_error( $state ) ) {
			return $this->error( 'registration_storage_unavailable', 'Registration configuration is unavailable.', 503 );
		}
		if ( $state['configuration_revision'] !== $current['snapshot']['revision'] || $state['native_signature'] !== $current['catalogue']['native_signature'] ) {
			return $this->conflict_error();
		}
		return [ 'success' => true, 'state' => $state ];
	}

	private function active_form_is_valid( array $current ): bool {
		$revision = $current['registration']['active_revision'];
		if ( ! is_string( $revision ) ) {
			return false;
		}
		$snapshot = $this->snapshot_store->read( $revision );
		if ( is_wp_error( $snapshot ) || null === $snapshot ) {
			return false;
		}
		return ! is_wp_error( $this->compile_composition( $snapshot['composition'], $current['catalogue'] ) );
	}

	private function normalized_registration( array $configuration ): array {
		$registration = $configuration['registration'];
		return [
			'draft'          => $registration['draft'] ?? null,
			'active_revision'=> $registration['active_revision'] ?? null,
			'enabled'        => $registration['enabled'] ?? true,
			'history'        => $registration['history'] ?? [],
		];
	}

	private function compilation_result( $composition, array $catalogue, bool $active ): array {
		if ( ! is_array( $composition ) ) {
			return [ 'ok' => false, 'schema' => null, 'error_code' => 'registration_unavailable', 'errors' => [] ];
		}
		$compiled = $this->compile_composition( $composition, $catalogue, ! $active );
		if ( is_wp_error( $compiled ) ) {
			$errors = [];
			$extra  = [];
			if ( ! $active ) {
				$data = $compiled->get_error_data();
				$errors = is_array( $data ) && is_array( $data['errors'] ?? null ) ? $data['errors'] : [];
				if ( is_array( $data ) && is_array( $data['codes'] ?? null ) ) {
					$extra = [ 'codes' => $data['codes'], 'params' => $data['params'] ?? [] ];
				}
			}
			$error_code = $active ? 'registration_unavailable' : $compiled->get_error_code();
			return [ 'ok' => false, 'schema' => null, 'error_code' => $error_code, 'errors' => $errors ] + $extra;
		}
		return [
			'ok' => true,
			'schema' => $compiled,
			'error_code' => null,
			'errors' => [],
			'field_visibility' => IARF_Registration_Field_Visibility::for_form( $compiled, $catalogue['fields'], $this->registry['controls'] ?? [] ),
		];
	}

	private function test_answers_are_safe( array $composition, array $answers ): bool {
		if ( count( $answers ) > 128 ) {
			return false;
		}
		foreach ( $answers as $item_id => $answer ) {
			if ( ! is_string( $item_id ) || 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,63}\z/D', $item_id ) || ! $this->test_answer_value_is_typed( $answer ) ) {
				return false;
			}
		}
		if ( [] === $answers ) {
			return true;
		}

		$known_items = [];
		$account_items = [];
		$sections = $composition['sections'] ?? null;
		if ( is_array( $sections ) && array_is_list( $sections ) ) {
			$item_count = 0;
			foreach ( array_slice( $sections, 0, 20 ) as $section ) {
				if ( ! is_array( $section ) || ! is_array( $section['items'] ?? null ) || ! array_is_list( $section['items'] ) ) {
					continue;
				}
				foreach ( $section['items'] as $item ) {
					if ( $item_count >= 128 ) {
						break 2;
					}
					++$item_count;
					if ( ! is_array( $item ) || ! is_string( $item['id'] ?? null ) || 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,63}\z/D', $item['id'] ) ) {
						continue;
					}
					$known_items[ $item['id'] ] = true;
					if ( 'account' === ( $item['kind'] ?? null ) ) {
						$account_items[ $item['id'] ] = true;
					}
				}
			}
		}

		foreach ( $answers as $item_id => $_answer ) {
			if ( ! isset( $known_items[ $item_id ] ) || isset( $account_items[ $item_id ] ) ) {
				return false;
			}
		}
		return true;
	}

	private function test_answer_value_is_typed( $answer ): bool {
		if ( is_bool( $answer ) || is_int( $answer ) || is_string( $answer ) ) {
			return true;
		}
		if ( is_float( $answer ) ) {
			return is_finite( $answer );
		}
		if ( ! is_array( $answer ) || ! array_is_list( $answer ) ) {
			return false;
		}
		foreach ( $answer as $value ) {
			if ( ! is_string( $value ) ) {
				return false;
			}
		}
		return true;
	}

	private function test_answers_invalid_error(): WP_Error {
		return $this->error( 'registration_answers_invalid', 'Registration answers are invalid.', 400 );
	}

	private function draft_missing_error(): WP_Error {
		return $this->error( 'registration_draft_missing', 'No registration draft is available.', 409 );
	}

	/** Item-keyed compile errors for one composition under a given registry; empty when it compiles. */
	private function compile_errors( array $composition, array $catalogue, array $registry, bool $strict ): array {
		$compiled = $this->compiler->compile( $composition, $catalogue, $registry, $this->prospective_member_types, $strict );
		if ( ! is_wp_error( $compiled ) ) return [];
		$errors = $compiled->get_error_data()['errors'] ?? null;
		return is_array( $errors ) && [] !== $errors ? $errors : [ 'form' => $compiled->get_error_message() ];
	}

	/** Strict for administrator saves, previews and publication; lenient for the live form and restore. */
	private function compile_composition( array $composition, array $catalogue, bool $strict = false ): array|WP_Error {
		if ( null !== $this->managed_integrations ) {
			$valid = IARF_Registration_Integration_Configuration::validate_catalogue( $this->managed_integrations, $catalogue, $this->prospective_member_types );
			if ( is_wp_error( $valid ) ) return $valid;
		}
		return $this->compiler->compile( $composition, $catalogue, $this->registry, $this->prospective_member_types, $strict );
	}

	private function history_projection( array $revisions, array $snapshots ): array {
		$history = [];
		foreach ( $revisions as $revision ) {
			$snapshot = $snapshots[ $revision ] ?? null;
			$history[] = [
				'revision'    => $revision,
				'status'      => is_array( $snapshot ) ? 'available' : 'missing',
				'published_at'=> is_array( $snapshot ) ? $snapshot['published_at'] : null,
				'published_by'=> is_array( $snapshot ) ? $snapshot['published_by'] : null,
				'published_by_name'=> is_array( $snapshot ) ? $this->publisher_name( $snapshot['published_by'] ?? null ) : null,
			];
		}
		return $history;
	}

	/** Display names are presentation only; an unavailable user leaves the id authoritative. */
	private function publisher_name( $user_id ): ?string {
		if ( ! is_int( $user_id ) || $user_id <= 0 || ! function_exists( 'get_userdata' ) ) {
			return null;
		}
		$user = get_userdata( $user_id );
		if ( ! is_object( $user ) || ! is_string( $user->display_name ?? null ) || '' === trim( $user->display_name ) ) {
			return null;
		}
		return $user->display_name;
	}

	private function history_with_front( string $revision, array $history ): array {
		$updated = [ $revision ];
		foreach ( $history as $existing ) {
			if ( $existing !== $revision ) {
				$updated[] = $existing;
			}
		}
		return array_slice( $updated, 0, 20 );
	}

	private function same_configuration( array $left, array $right ): bool {
		foreach ( [ 'schema_version', 'bindings', 'policies', 'registration' ] as $key ) {
			if ( ! array_key_exists( $key, $left ) || ! array_key_exists( $key, $right ) || ! $this->same_value( $left[ $key ], $right[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	private function same_snapshot( array $left, array $right ): bool {
		if ( ( $left['exists'] ?? null ) !== ( $right['exists'] ?? null ) ) {
			return false;
		}
		if ( empty( $left['exists'] ) ) {
			return null === ( $left['raw'] ?? null ) && null === ( $right['raw'] ?? null );
		}
		return is_string( $left['raw'] ?? null ) && is_string( $right['raw'] ?? null ) && $left['raw'] === $right['raw'];
	}

	private function same_value( $left, $right ): bool {
		return $this->canonicalize( $left ) === $this->canonicalize( $right );
	}

	private function canonicalize( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( array_is_list( $value ) ) {
			return array_map( [ $this, 'canonicalize' ], $value );
		}
		ksort( $value, SORT_STRING );
		$output = [];
		foreach ( $value as $key => $child ) {
			$output[ $key ] = $this->canonicalize( $child );
		}
		return $output;
	}

	private function configuration_read_error( array $read ): WP_Error {
		if ( 400 === ( $read['status'] ?? null ) ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		return $this->error( 'registration_storage_unavailable', 'Registration configuration is unavailable.', 503 );
	}

	private function catalogue_error( WP_Error $error ): WP_Error {
		if ( 'profile_configuration_invalid' === $error->get_error_code() ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		return $this->error( 'registration_unavailable', 'Registration is unavailable.', 503 );
	}

	private function map_snapshot_error( WP_Error $error ): WP_Error {
		if ( 'registration_configuration_invalid' === $error->get_error_code() ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		if ( 'registration_storage_uncertain' === $error->get_error_code() ) {
			return $this->uncertain_error();
		}
		return $this->error( 'registration_storage_unavailable', 'Registration configuration is unavailable.', 503 );
	}

	private function valid_revision( $revision ): bool {
		return is_string( $revision ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $revision );
	}

	private function conflict_error(): WP_Error {
		return $this->error( 'registration_configuration_conflict', 'Registration configuration changed. Reload and try again.', 409 );
	}

	private function uncertain_error(): WP_Error {
		return $this->error( 'registration_storage_uncertain', 'Registration configuration could not be verified after saving.', 503 );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
