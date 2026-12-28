<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../mcp/class-profile-request-schemas.php';
require_once dirname( __DIR__ ) . '/profiles/class-profile-label-localiser.php';
require_once dirname( __DIR__ ) . '/profiles/class-registration-field-visibility.php';

/**
 * REST boundary for profile-field administration and registration settings.
 */
final class IARF_Profile_Manager_Controller {
	private const NAMESPACE = 'iarf/v1';
	private const MAX_BODY_BYTES = 524288;
	private const FIELD_KEY_PATTERN = '/\A[a-z][a-z0-9_.-]{1,127}\z/D';
	private const HASH_PATTERN = '/\A[a-f0-9]{64}\z/D';

	/** @var callable|null */
	private $module_factory;
	/** @var object|null */
	private $module;
	private ?IARF_Profile_Label_Localiser $localiser;

	/**
	 * @param callable|null                     $module_factory Optional factory used by isolated fixtures.
	 * @param IARF_Profile_Label_Localiser|null $localiser      Registration text in the reader's language; the request's when null.
	 */
	public function __construct( $module_factory = null, ?IARF_Profile_Label_Localiser $localiser = null ) {
		$this->module_factory = $module_factory;
		$this->localiser = $localiser;
	}

	/** Register routes only; services are constructed lazily after admission. */
	public function register_routes(): void {
		$admin = [ 'permission_callback' => [ $this, 'authorize_admin' ] ];
		register_rest_route( self::NAMESPACE, '/registration-schema', [
			'methods' => 'GET',
			'callback' => [ $this, 'registration_schema' ],
			'permission_callback' => '__return_true',
		] );
		register_rest_route( self::NAMESPACE, '/admin/profile-fields', [
			[ 'methods' => 'GET', 'callback' => [ $this, 'read_profile_fields' ] ] + $admin,
			[ 'methods' => 'POST', 'callback' => [ $this, 'create_profile_field' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'create_field' ) ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})', [
			[ 'methods' => 'GET', 'callback' => [ $this, 'read_profile_field' ] ] + $admin,
			[ 'methods' => 'PUT', 'callback' => [ $this, 'update_profile_field' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'update_field' ) ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})/preview', [
			[ 'methods' => 'POST', 'callback' => [ $this, 'preview_profile_field' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'preview_field' ) ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/registration-form', [
			[ 'methods' => 'GET', 'callback' => [ $this, 'read_registration_form' ] ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/registration-form/preview', [
			[ 'methods' => 'POST', 'callback' => [ $this, 'preview_registration_form' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'preview_form' ) ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/registration-form/test', [
			[ 'methods' => 'POST', 'callback' => [ $this, 'test_registration_form' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'test_form' ) ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/registration-form/operations', [
			[ 'methods' => 'PATCH', 'callback' => [ $this, 'apply_registration_form_operations' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'draft_operations' ) ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/registration-form/operations/preview', [
			[ 'methods' => 'POST', 'callback' => [ $this, 'preview_registration_form_operations' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'preview_draft_operations' ) ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/registration-form/draft', [
			[ 'methods' => 'PUT', 'callback' => [ $this, 'save_registration_form_draft' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'save_draft' ) ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/registration-form/publish', [
			[ 'methods' => 'POST', 'callback' => [ $this, 'publish_registration_form' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'publish' ) ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/registration-form/restore', [
			[ 'methods' => 'POST', 'callback' => [ $this, 'restore_registration_form' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'restore' ) ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/registration-form/enabled', [
			[ 'methods' => 'POST', 'callback' => [ $this, 'set_registration_enabled' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'set_enabled' ) ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/registration-integrations', [
			[ 'methods' => 'GET', 'callback' => [ $this, 'read_registration_integrations' ] ] + $admin,
			[ 'methods' => 'PUT', 'callback' => [ $this, 'save_registration_integrations' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'save_integrations' ) ] + $admin,
		] );
		register_rest_route( self::NAMESPACE, '/admin/registration-integrations/preview', [
			[ 'methods' => 'POST', 'callback' => [ $this, 'preview_registration_integrations' ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'preview_integrations' ) ] + $admin,
		] );
	}

	/** @return true|WP_Error */
	public function authorize_admin() {
		return $this->admin_actor() > 0
			? true
			: $this->error( 'profile_management_forbidden', 'Profile management requires administrator access.', 403 );
	}

	public function registration_schema( $request ) {
		$response = $this->registration_schema_response( $request );
		if ( $response instanceof WP_REST_Response && is_array( $response->get_data() ) && $response->get_status() < 300 ) {
			$data = $response->get_data();
			$data['privacy_policy_url'] = get_privacy_policy_url();
			$response->set_data( $data );
		}
		return $response;
	}

	private function registration_schema_response( $request ) {
		$body = $this->request_body( $request, [] );
		if ( is_wp_error( $body ) ) {
			return $this->respond( $body );
		}
		$localiser = $this->localiser ?? $this->page_localiser( $request );
		if ( ! $localiser->active() ) {
			return $this->invoke_service( 'forms', 'read_public_schema', [], 200 );
		}
		// Only the form's text follows the reader; ids, values and the revision stay as published.
		try {
			$form = $this->module()->forms()->read_public_form();
			if ( is_wp_error( $form ) ) {
				return $this->respond( $form );
			}
			if ( ! is_array( $form['schema'] ?? null ) || ! is_array( $form['catalogue'] ?? null ) ) {
				throw new RuntimeException( 'The registration context is invalid.' );
			}
			return $this->respond( IARF_Registration_Field_Visibility::attach( $localiser->registration_schema( $form['schema'], $form['catalogue'] ), $form['catalogue']['fields'], $form['registry']['controls'] ?? [] ) );
		} catch ( Throwable $error ) {
			return $this->respond( $this->unavailable() );
		}
	}

	/**
	 * The labels for a registration read: the language the page names, else the request's.
	 *
	 * A language-prefixed page sends `lang`, because REST carries no prefix; a
	 * language that is not launched reads English. Without `lang` the reader's
	 * own locale decides, as it does for a member.
	 */
	private function page_localiser( $request ): IARF_Profile_Label_Localiser {
		$language = is_object( $request ) && is_callable( [ $request, 'get_param' ] ) ? $request->get_param( 'lang' ) : null;
		return is_string( $language ) && '' !== $language
			? IARF_Profile_Label_Localiser::for_language( substr( $language, 0, 35 ) )
			: IARF_Profile_Label_Localiser::for_request();
	}

	public function read_profile_fields( $request ) {
		return $this->admin_call( $request, [], function( $module ) {
			return $module->fields()->read_admin_state();
		} );
	}

	public function create_profile_field( $request ) {
		return $this->admin_call( $request, [ 'definition', 'policy', 'configuration_revision', 'native_signature' ], function( $module, array $body, int $actor_id, string $key ) {
			$input = [ 'definition' => $body['definition'], 'policy' => $body['policy'] ];
			if ( array_key_exists( 'semantic_role', $body ) ) {
				$input['semantic_role'] = $body['semantic_role'];
			}
			return $module->fields()->create_field(
				$input,
				$body['configuration_revision'],
				$body['native_signature'],
				$actor_id,
				$key
			);
		}, true, 201, 'field-create', false, false, [ 'semantic_role' ] );
	}

	public function read_profile_field( $request ) {
		return $this->admin_call( $request, [], function( $module, array $body, int $actor_id, string $key, string $field_key ) {
			return $module->fields()->read_field( $field_key );
		}, false, 200, '', true );
	}

	public function preview_profile_field( $request ) {
		return $this->admin_call( $request, [ 'definition', 'policy', 'configuration_revision', 'native_signature' ], function( $module, array $body, int $actor_id, string $key, string $field_key ) {
			$patch = [ 'definition' => $body['definition'], 'policy' => $body['policy'] ];
			if ( array_key_exists( 'semantic_role', $body ) ) {
				$patch['semantic_role'] = $body['semantic_role'];
			}
			return $module->fields()->preview_update(
				$field_key,
				$patch,
				$body['configuration_revision'],
				$body['native_signature']
			);
		}, true, 200, '', true, true, [ 'semantic_role' ] );
	}

	public function update_profile_field( $request ) {
		return $this->admin_call( $request, [ 'definition', 'policy', 'configuration_revision', 'native_signature', 'impact_token' ], function( $module, array $body, int $actor_id, string $key, string $field_key ) {
			$patch = [ 'definition' => $body['definition'], 'policy' => $body['policy'] ];
			if ( array_key_exists( 'semantic_role', $body ) ) {
				$patch['semantic_role'] = $body['semantic_role'];
			}
			return $module->fields()->update_field(
				$field_key,
				$patch,
				$body['configuration_revision'],
				$body['native_signature'],
				$body['impact_token'],
				$actor_id,
				$key
			);
		}, true, 200, 'field-update', true, true, [ 'semantic_role' ] );
	}

	public function read_registration_form( $request ) {
		return $this->admin_call( $request, [], function( $module ) {
			return $module->forms()->read_admin_state();
		} );
	}

	public function read_registration_integrations( $request ) {
		return $this->admin_call( $request, [], function( $module ) {
			$result = $module->forms()->read_integration_configuration();
			if ( is_array( $result ) && isset( $result['integrations'] ) && is_array( $result['integrations'] ) ) {
				foreach ( [ 'controls', 'consents', 'transforms' ] as $map_key ) {
					if ( isset( $result['integrations'][ $map_key ] ) && is_array( $result['integrations'][ $map_key ] ) ) {
						$result['integrations'][ $map_key ] = (object) $result['integrations'][ $map_key ];
					}
				}
			}
			return $result;
		} );
	}

	public function preview_registration_integrations( $request ) {
		return $this->admin_call( $request, [ 'integrations', 'configuration_revision', 'native_signature' ], function( $module, array $body ) {
			return $module->forms()->preview_integration_configuration( $body['integrations'], $body['configuration_revision'], $body['native_signature'] );
		}, true );
	}

	public function save_registration_integrations( $request ) {
		return $this->admin_call( $request, [ 'integrations', 'configuration_revision', 'native_signature', 'impact_token' ], function( $module, array $body ) {
			return $module->forms()->save_integration_configuration( $body['integrations'], $body['configuration_revision'], $body['native_signature'], $body['impact_token'] );
		}, true );
	}

	public function preview_registration_form( $request ) {
		return $this->admin_call( $request, [ 'composition', 'configuration_revision', 'native_signature' ], function( $module, array $body ) {
			$forms = $module->forms();
			if ( ! is_callable( [ $forms, 'preview_draft' ] ) ) {
				throw new RuntimeException( 'The registration preview operation is unavailable.' );
			}
			return call_user_func( [ $forms, 'preview_draft' ], $body['composition'], $body['configuration_revision'], $body['native_signature'] );
		}, true );
	}

	public function test_registration_form( $request ) {
		return $this->admin_call( $request, [ 'composition', 'answers', 'configuration_revision', 'native_signature' ], function( $module, array $body ) {
			return $module->forms()->test_draft( $body['composition'], $body['answers'], $body['configuration_revision'], $body['native_signature'] );
		}, true );
	}

	public function apply_registration_form_operations( $request ) {
		return $this->admin_call( $request, [ 'operations', 'configuration_revision', 'native_signature' ], function( $module, array $body ) {
			return $module->forms()->apply_draft_operations( $body['operations'], $body['configuration_revision'], $body['native_signature'] );
		}, true );
	}

	public function preview_registration_form_operations( $request ) {
		return $this->admin_call( $request, [ 'operations', 'configuration_revision', 'native_signature' ], function( $module, array $body ) {
			return $module->forms()->preview_draft_operations( $body['operations'], $body['configuration_revision'], $body['native_signature'] );
		}, true );
	}

	public function save_registration_form_draft( $request ) {
		return $this->admin_call( $request, [ 'composition', 'configuration_revision', 'native_signature' ], function( $module, array $body ) {
			return $module->forms()->save_draft( $body['composition'], $body['configuration_revision'], $body['native_signature'] );
		}, true );
	}

	public function publish_registration_form( $request ) {
		return $this->admin_call( $request, [ 'configuration_revision', 'native_signature' ], function( $module, array $body, int $actor_id ) {
			return $module->forms()->publish( $body['configuration_revision'], $body['native_signature'], $actor_id );
		}, true );
	}

	public function restore_registration_form( $request ) {
		return $this->admin_call( $request, [ 'revision', 'configuration_revision', 'native_signature' ], function( $module, array $body, int $actor_id ) {
			return $module->forms()->restore( $body['revision'], $body['configuration_revision'], $body['native_signature'], $actor_id );
		}, true );
	}

	public function set_registration_enabled( $request ) {
		return $this->admin_call( $request, [ 'enabled', 'configuration_revision', 'native_signature' ], function( $module, array $body ) {
			// The service takes a PHP bool without strict typing, so the text "false" would enable registration.
			if ( ! is_bool( $body['enabled'] ) ) {
				return $this->invalid_request();
			}
			return $module->forms()->set_enabled( $body['enabled'], $body['configuration_revision'], $body['native_signature'] );
		}, true );
	}

	/**
	 * Validate admission and envelope before constructing or consulting services.
	 *
	 * @param callable $operation Domain operation receiving the lazily built module.
	 */
	private function admin_call( $request, array $expected_keys, callable $operation, bool $has_body = false, int $success_status = 200, string $idempotency_operation = '', bool $has_field_key = false, bool $allow_null_definition = false, array $optional_keys = [] ) {
		$actor_id = $this->admin_actor();
		if ( $actor_id <= 0 ) {
			return $this->respond( $this->error( 'profile_management_forbidden', 'Profile management requires administrator access.', 403 ) );
		}

		$body = $this->request_body( $request, $expected_keys, $optional_keys );
		if ( is_wp_error( $body ) ) {
			return $this->respond( $body );
		}
		if ( $has_body && ! $this->body_values_are_valid( $body, $allow_null_definition ) ) {
			return $this->respond( $this->invalid_request() );
		}

		$field_key = '';
		if ( $has_field_key ) {
			$field_key = $this->field_key( $request );
			if ( '' === $field_key ) {
				return $this->respond( $this->invalid_request() );
			}
		}

		$key = '';
		if ( '' !== $idempotency_operation ) {
			$key = IARF_Request_Idempotency_Store::key_from_request( $request, [] );
			if ( is_wp_error( $key ) ) {
				return $this->respond( $key );
			}
			if ( ! is_string( $key ) || '' === $key ) {
				return $this->respond( $this->error( 'idempotency_required', 'A stable Idempotency-Key is required.', 400 ) );
			}
		}

		try {
			$module = $this->module();
			$result = $operation( $module, $body, $actor_id, $key, $field_key );
			if ( ! is_array( $result ) && ! is_wp_error( $result ) ) {
				throw new RuntimeException( 'A profile service returned an invalid result.' );
			}
			return $this->respond( $result, $success_status );
		} catch ( Throwable $error ) {
			return $this->respond( $this->unavailable() );
		}
	}

	private function invoke_service( string $accessor, string $method, array $arguments, int $success_status ) {
		try {
			$module = $this->module();
			$service = $module->{$accessor}();
			$result = $service->{$method}( ...$arguments );
			if ( ! is_array( $result ) && ! is_wp_error( $result ) ) {
				throw new RuntimeException( 'A profile service returned an invalid result.' );
			}
			return $this->respond( $result, $success_status );
		} catch ( Throwable $error ) {
			return $this->respond( $this->unavailable() );
		}
	}

	private function module() {
		if ( null !== $this->module ) {
			return $this->module;
		}
		$module = null === $this->module_factory
			? new IARF_Profile_Manager_Module()
			: call_user_func( $this->module_factory );
		if ( ! is_object( $module ) || ! is_callable( [ $module, 'forms' ] ) || ! is_callable( [ $module, 'fields' ] ) ) {
			throw new RuntimeException( 'The profile service module is unavailable.' );
		}
		$this->module = $module;
		return $this->module;
	}

	/** @return array|WP_Error */
	private function request_body( $request, array $expected_keys, array $optional_keys = [] ): array|WP_Error {
		$raw = is_object( $request ) && is_callable( [ $request, 'get_body' ] ) ? $request->get_body() : null;
		// Internal WordPress GET requests start with a null body; HTTP requests use ''.
		if ( null === $raw && [] === $expected_keys && [] === $optional_keys && is_object( $request ) && is_callable( [ $request, 'get_method' ] ) && 'GET' === $request->get_method() ) {
			$raw = '';
		}
		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_BODY_BYTES ) {
			return $this->invalid_request();
		}
		if ( '' === $raw ) {
			return [] === $expected_keys && [] === $optional_keys ? [] : $this->invalid_request();
		}

		$decoded = json_decode( $raw );
		if ( JSON_ERROR_NONE !== json_last_error() || ! $decoded instanceof stdClass ) {
			return $this->invalid_request();
		}
		foreach ( [ 'definition', 'policy', 'composition', 'answers', 'integrations' ] as $object_key ) {
			if ( property_exists( $decoded, $object_key ) && null !== $decoded->{$object_key} && ! $decoded->{$object_key} instanceof stdClass ) {
				return $this->invalid_request();
			}
		}
		if ( property_exists( $decoded, 'operations' ) && ( ! is_array( $decoded->operations ) || ! array_is_list( $decoded->operations ) ) ) {
			return $this->invalid_request();
		}
		if ( property_exists( $decoded, 'answers' ) && $decoded->answers instanceof stdClass && ! $this->test_answers_json_are_typed( $decoded->answers ) ) {
			return $this->invalid_request();
		}
		$body = $this->json_value_to_php( $decoded );
		if ( ! is_array( $body ) ) {
			return $this->invalid_request();
		}
		$actual_keys = array_keys( $body );
		$expected_keys = array_values( $expected_keys );
		$optional_keys = array_values( $optional_keys );
		foreach ( $actual_keys as $key ) {
			if ( ! in_array( $key, $expected_keys, true ) && ! in_array( $key, $optional_keys, true ) ) {
				return $this->invalid_request();
			}
		}
		foreach ( $expected_keys as $key ) {
			if ( ! in_array( $key, $actual_keys, true ) ) {
				return $this->invalid_request();
			}
		}
		return $body;
	}

	private function json_value_to_php( $value ) {
		if ( $value instanceof stdClass ) {
			$result = [];
			foreach ( get_object_vars( $value ) as $key => $item ) {
				$result[ $key ] = $this->json_value_to_php( $item );
			}
			return $result;
		}
		if ( is_array( $value ) ) {
			return array_map( [ $this, 'json_value_to_php' ], $value );
		}
		return $value;
	}

	private function body_values_are_valid( array $body, bool $allow_null_definition ): bool {
		foreach ( [ 'configuration_revision', 'native_signature', 'impact_token', 'revision' ] as $key ) {
			if ( array_key_exists( $key, $body ) && ( ! is_string( $body[ $key ] ) || 1 !== preg_match( self::HASH_PATTERN, $body[ $key ] ) ) ) {
				return false;
			}
		}
		if ( array_key_exists( 'enabled', $body ) && ! is_bool( $body['enabled'] ) ) {
			return false;
		}
		if ( array_key_exists( 'semantic_role', $body ) && null !== $body['semantic_role'] && ( ! is_string( $body['semantic_role'] ) || 1 !== preg_match( '/\A[a-z][a-z0-9_.-]{0,63}\z/D', $body['semantic_role'] ) ) ) {
			return false;
		}
		if ( array_key_exists( 'definition', $body ) ) {
			if ( null === $body['definition'] ) {
				if ( ! $allow_null_definition ) {
					return false;
				}
			} elseif ( ! $this->is_json_object( $body['definition'] ) ) {
				return false;
			}
		}
		if ( array_key_exists( 'policy', $body ) && ! $this->is_json_object( $body['policy'] ) ) {
			return false;
		}
		if ( array_key_exists( 'composition', $body ) && ! $this->is_json_object( $body['composition'] ) ) {
			return false;
		}
		if ( array_key_exists( 'answers', $body ) && ! $this->is_json_object( $body['answers'] ) ) {
			return false;
		}
		if ( array_key_exists( 'integrations', $body ) && ! $this->is_json_object( $body['integrations'] ) ) {
			return false;
		}
		if ( array_key_exists( 'operations', $body ) && ( ! is_array( $body['operations'] ) || ! array_is_list( $body['operations'] ) ) ) {
			return false;
		}
		if ( array_key_exists( 'definition', $body ) && null === $body['definition'] && isset( $body['policy'] ) && ! $this->is_json_object( $body['policy'] ) ) {
			return false;
		}
		return true;
	}

	private function is_json_object( $value ): bool {
		return is_array( $value ) && ( [] === $value || ! array_is_list( $value ) );
	}

	private function test_answers_json_are_typed( stdClass $answers ): bool {
		foreach ( get_object_vars( $answers ) as $answer ) {
			if ( is_string( $answer ) || is_bool( $answer ) || is_int( $answer ) ) {
				continue;
			}
			if ( is_float( $answer ) && is_finite( $answer ) ) {
				continue;
			}
			if ( ! is_array( $answer ) || ! array_is_list( $answer ) ) {
				return false;
			}
			foreach ( $answer as $value ) {
				if ( ! is_string( $value ) ) {
					return false;
				}
			}
		}
		return true;
	}

	private function field_key( $request ): string {
		$params = is_object( $request ) && is_callable( [ $request, 'get_url_params' ] ) ? $request->get_url_params() : null;
		$key = is_array( $params ) ? ( $params['field_key'] ?? null ) : null;
		return is_string( $key ) && 1 === preg_match( self::FIELD_KEY_PATTERN, $key ) ? $key : '';
	}

	private function admin_actor(): int {
		if ( ! function_exists( 'get_current_user_id' ) || ! function_exists( 'current_user_can' ) ) {
			return 0;
		}
		$actor_id = (int) get_current_user_id();
		return $actor_id > 0 && current_user_can( 'manage_options' ) ? $actor_id : 0;
	}

	private function respond( $result, int $success_status = 200 ) {
		if ( is_wp_error( $result ) ) {
			$response = rest_convert_error_to_response( $result );
		} else {
			$response = new WP_REST_Response( $result, $success_status );
		}
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'Vary', 'Authorization, Cookie' );
		return $response;
	}

	private function invalid_request(): WP_Error {
		return $this->error( 'profile_request_invalid', 'Profile settings are invalid.', 400 );
	}

	private function unavailable(): WP_Error {
		return $this->error( 'profile_configuration_unavailable', 'Profile configuration is unavailable.', 503 );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
