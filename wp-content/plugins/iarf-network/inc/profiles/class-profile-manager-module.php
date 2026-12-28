<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the request-local profile-management service bundle on first use.
 *
 * The constructors below only retain collaborators. WordPress, database, and
 * BuddyPress reads happen later inside the domain operations.
 */
final class IARF_Profile_Manager_Module {
	private ?IARF_Registration_Form_Service $form_service = null;
	private ?IARF_Profile_Field_Management_Service $field_service = null;
	private ?IARF_Profile_Field_Catalogue $catalogue = null;
	private ?IARF_BuddyPress_Field_Adapter $adapter = null;
	private ?IARF_Profile_Value_Service $value_service = null;
	private ?IARF_Profile_Projection_Service $projection_service = null;
	private ?IARF_Registration_Answer_Validator $answer_validator = null;
	private ?IARF_Profile_Configuration_Store $configuration_store = null;
	private ?IARF_Profile_Configuration_Importer $importer = null;
	private ?IARF_Directory_Settings_Service $directory_settings = null;
	private ?IARF_Directory_Service $directory_service = null;
	private array $registry = [];
	private array $transformers = [];
	private array $legacy_transformer_keys = [];
	private bool $initialized = false;

	public function forms(): IARF_Registration_Form_Service {
		$this->initialize();
		return $this->form_service;
	}

	public function fields(): IARF_Profile_Field_Management_Service {
		$this->initialize();
		return $this->field_service;
	}

	public function catalogue(): IARF_Profile_Field_Catalogue {
		$this->initialize();
		return $this->catalogue;
	}

	public function configuration(): IARF_Profile_Configuration_Store {
		$this->initialize();
		return $this->configuration_store;
	}

	public function imports(): IARF_Profile_Configuration_Importer {
		$this->initialize();
		if ( null === $this->importer ) {
			$this->importer = new IARF_Profile_Configuration_Importer(
				$this->configuration_store, $this->catalogue,
				new IARF_Registration_Form_Compiler(), $this->registry
			);
		}
		return $this->importer;
	}

	public function directory_settings(): IARF_Directory_Settings_Service {
		$this->initialize();
		return $this->directory_settings ??= new IARF_Directory_Settings_Service(
			$this->configuration_store,
			$this->catalogue,
			// Use the service's native registry reader, including its empty-label fallback.
			null,
			new IARF_Request_Idempotency_Store()
		);
	}

	public function directory(): IARF_Directory_Service {
		$this->initialize();
		return $this->directory_service ??= new IARF_Directory_Service( $this->directory_settings(), $this->catalogue );
	}

	public function values(): IARF_Profile_Value_Service {
		$this->initialize();
		if ( null === $this->value_service ) {
			$this->value_service = new IARF_Profile_Value_Service(
				$this->catalogue,
				$this->adapter,
				new IARF_Profile_Value_Validator( $this->adapter )
			);
		}
		return $this->value_service;
	}

	public function projections(): IARF_Profile_Projection_Service {
		$this->initialize();
		if ( null === $this->projection_service ) {
			$this->projection_service = new IARF_Profile_Projection_Service( $this->catalogue );
		}
		return $this->projection_service;
	}

	public function answers(): IARF_Registration_Answer_Validator {
		$this->initialize();
		if ( null === $this->answer_validator ) {
			$this->answer_validator = new IARF_Registration_Answer_Validator(
				new IARF_Registration_Form_Compiler(),
				new IARF_Profile_Value_Validator( $this->adapter )
			);
		}
		return $this->answer_validator;
	}

	public function registration(): IARF_Registration_Service {
		$this->initialize();
		$stored = $this->configuration_store->read();
		$transformers = $this->transformers;
		$managed = $stored['configuration']['registration']['integrations'] ?? null;
		if ( is_array( $managed ) ) {
			foreach ( $this->legacy_transformer_keys as $key ) unset( $transformers[ $key ] );
			$transformers = IARF_Registration_Integration_Configuration::transformers( $transformers, $managed );
			if ( is_wp_error( $transformers ) ) {
				// Dropping every managed transformer hides a configuration fault; keep it in the log.
				self::log_configuration_fault( $transformers );
				$transformers = [];
			}
			$revision = $stored['revision'];
			foreach ( array_keys( $managed['transforms'] ) as $key ) {
				if ( ! isset( $transformers[ $key ] ) ) continue;
				$transformer = $transformers[ $key ];
				$transformers[ $key ] = static function( array $validated, array $catalogue ) use ( $transformer, $revision ): array|WP_Error {
					if ( ( $catalogue['configuration_revision'] ?? null ) !== $revision ) return new WP_Error( 'registration_configuration_conflict', 'Registration configuration changed.', [ 'status' => 409 ] );
					return $transformer( $validated, $catalogue );
				};
			}
		}
		return new IARF_Registration_Service(
			$this->forms(), $this->answers(), new IARF_Profile_Value_Validator( $this->adapter ),
			$this->adapter, new IARF_Registration_Native_Adapter(),
			new IARF_Registration_Attempt_Store(), $transformers
		);
	}

	public static function install(): true|WP_Error {
		$result = ( new IARF_Registration_Attempt_Store() )->install_schema();
		return is_wp_error( $result ) ? $result : IARF_Registration_Access_Policy::install();
	}

	/** Retain a rejected managed-integration declaration without logging member data. */
	private static function log_configuration_fault( WP_Error $error ): void {
		$data = $error->get_error_data();
		$entry = wp_json_encode( [
			'code' => $error->get_error_code(),
			'state' => 'integration_transformers',
			'path' => is_array( $data ) && is_string( $data['path'] ?? null ) ? $data['path'] : '',
		], JSON_UNESCAPED_SLASHES );
		if ( is_string( $entry ) ) {
			error_log( '[IARF registration] ' . $entry );
		}
	}

	private function initialize(): void {
		if ( $this->initialized ) {
			return;
		}

		$registry = [
			'choice_sources' => [],
			'controls' => [],
			'consents' => [],
		];
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the choice sources, controls, consents and value transformers available to the registration
			 * form. Return the registry as an array; any other value is refused as invalid.
			 */
			$registry = apply_filters( 'iarf_registration_integrations', $registry );
		}
		if ( ! is_array( $registry ) ) {
			throw new RuntimeException( 'The registration integration registry is invalid.' );
		}
		$registered_choice_sources = $registry['choice_sources'] ?? [];
		$choice_sources = new IARF_Profile_Choice_Sources( is_array( $registered_choice_sources ) ? $registered_choice_sources : [] );
		if ( is_array( $registered_choice_sources ) ) {
			$registry['choice_sources'] = array_replace( $registered_choice_sources, IARF_Profile_Choice_Sources::defaults() );
		}
		$transformers = $registry['transformers'] ?? [];
		if ( ! is_array( $transformers ) ) {
			throw new RuntimeException( 'The registration integration registry is invalid.' );
		}
		$this->transformers = $transformers;
		$this->legacy_transformer_keys = $registry['_legacy_preset_keys']['transformers'] ?? [];
		// Callables are runtime collaborators, never part of the portable form registry.
		unset( $registry['transformers'] );
		$this->registry = $registry;

		$configuration_store = new IARF_Profile_Configuration_Store();
		$this->configuration_store = $configuration_store;
		$adapter = new IARF_BuddyPress_Field_Adapter();
		$this->adapter = $adapter;
		$catalogue = new IARF_Profile_Field_Catalogue( $configuration_store, $adapter, $choice_sources, IARF_Registration_Access_Policy::native_required_at_signup() );
		$this->catalogue = $catalogue;
		$compiler = new IARF_Registration_Form_Compiler();
		$snapshot_store = new IARF_Registration_Snapshot_Store();
		$native_commands = new IARF_Profile_Native_Field_Commands();
		$idempotency_store = new IARF_Request_Idempotency_Store();

		$this->form_service = new IARF_Registration_Form_Service(
			$configuration_store,
			$catalogue,
			$compiler,
			$snapshot_store,
			$registry,
			[]
		);
		$this->field_service = new IARF_Profile_Field_Management_Service(
			$configuration_store,
			$catalogue,
			$native_commands,
			$compiler,
			$snapshot_store,
			$idempotency_store,
			null,
			$registry,
			[]
		);
		$this->initialized = true;
	}
}
