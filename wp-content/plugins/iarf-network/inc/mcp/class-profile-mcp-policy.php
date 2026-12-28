<?php

/**
 * Pure route and command policy for the profile-management MCP surface.
 */
require_once __DIR__ . '/class-mcp-path.php';

final class IARF_MCP_Profile_Policy {
	private const FIELD_KEY_PATTERN = '/\A[a-z][a-z0-9_.-]{1,127}\z/D';
	private const IDEMPOTENCY_KEY_PATTERN = '/\A[A-Za-z0-9_.:-]{16,128}\z/D';
	private const PROFILE_FIELDS_PATH = '/iarf/v1/admin/profile-fields';
	private const REGISTRATION_FORM_PATH = '/iarf/v1/admin/registration-form';
	private const REGISTRATION_INTEGRATIONS_PATH = '/iarf/v1/admin/registration-integrations';
	private const REGISTRATION_POLICY_PATH = '/iarf/v1/admin/registration-policy';
	private const GOOGLE_IDENTITY_PATH = '/iarf/v1/admin/google-identity';

	/** Return whether a key matches the native profile field route contract. */
	public static function valid_field_key( $field_key ): bool {
		return is_string( $field_key ) && 1 === preg_match( self::FIELD_KEY_PATTERN, $field_key );
	}

	/** True for profile command paths and the exact settings/configuration routes. */
	public static function is_profile_family_path( string $path ): bool {
		$path = rtrim( $path, '/' );
		if ( IARF_MCP_Path::match( '#\A/iarf/v1/admin/(?:profile-fields|registration-form)(?:/|\z)#', $path ) ) {
			return true;
		}
		return IARF_MCP_Path::one_of( $path, [
			self::REGISTRATION_POLICY_PATH,
			self::GOOGLE_IDENTITY_PATH,
			self::REGISTRATION_INTEGRATIONS_PATH,
			self::REGISTRATION_INTEGRATIONS_PATH . '/preview',
		] );
	}

	/** True only for the collection, item, and declared command routes. */
	public static function allows_path( string $path ): bool {
		$path = rtrim( $path, '/' );
		if ( IARF_MCP_Path::one_of( $path, [ self::PROFILE_FIELDS_PATH, self::REGISTRATION_FORM_PATH, self::REGISTRATION_POLICY_PATH, self::GOOGLE_IDENTITY_PATH, self::REGISTRATION_INTEGRATIONS_PATH ] ) ) {
			return true;
		}

		if ( IARF_MCP_Path::match( '#\A/iarf/v1/admin/profile-fields/([^/]+)(?:/preview)?\z#', $path, $matches ) ) {
			return self::valid_field_key( $matches[1] );
		}

		return IARF_MCP_Path::one_of( $path, [
			self::REGISTRATION_INTEGRATIONS_PATH . '/preview',
			self::REGISTRATION_FORM_PATH . '/draft',
			self::REGISTRATION_FORM_PATH . '/preview',
			self::REGISTRATION_FORM_PATH . '/publish',
			self::REGISTRATION_FORM_PATH . '/restore',
			self::REGISTRATION_FORM_PATH . '/enabled',
			self::REGISTRATION_FORM_PATH . '/operations',
			self::REGISTRATION_FORM_PATH . '/operations/preview',
			self::REGISTRATION_FORM_PATH . '/test',
		] );
	}

	/** Exact REST methods exposed for profile paths, including future gated routes. */
	public static function allows_method( string $path, string $method ): bool {
		$path = rtrim( $path, '/' );
		$method = strtoupper( $method );

		if ( IARF_MCP_Path::equals( $path, self::PROFILE_FIELDS_PATH ) ) {
			return in_array( $method, [ 'GET', 'POST' ], true );
		}
		if ( IARF_MCP_Path::equals( $path, self::REGISTRATION_FORM_PATH ) ) {
			return 'GET' === $method;
		}
		if ( IARF_MCP_Path::one_of( $path, [ self::REGISTRATION_POLICY_PATH, self::GOOGLE_IDENTITY_PATH ] ) ) {
			return in_array( $method, [ 'GET', 'PUT' ], true );
		}
		if ( IARF_MCP_Path::equals( $path, self::REGISTRATION_INTEGRATIONS_PATH ) ) {
			return in_array( $method, [ 'GET', 'PUT' ], true );
		}
		if ( IARF_MCP_Path::equals( $path, self::REGISTRATION_INTEGRATIONS_PATH . '/preview' ) ) {
			return 'POST' === $method;
		}
		if ( IARF_MCP_Path::match( '#\A/iarf/v1/admin/profile-fields/([^/]+)\z#', $path, $matches ) ) {
			return self::valid_field_key( $matches[1] ) && in_array( $method, [ 'GET', 'PUT' ], true );
		}
		if ( IARF_MCP_Path::match( '#\A/iarf/v1/admin/profile-fields/([^/]+)/preview\z#', $path, $matches ) ) {
			return self::valid_field_key( $matches[1] ) && 'POST' === $method;
		}

		$registration_methods = [
			self::REGISTRATION_FORM_PATH . '/draft' => 'PUT',
			self::REGISTRATION_FORM_PATH . '/preview' => 'POST',
			self::REGISTRATION_FORM_PATH . '/publish' => 'POST',
			self::REGISTRATION_FORM_PATH . '/restore' => 'POST',
			self::REGISTRATION_FORM_PATH . '/enabled' => 'POST',
			self::REGISTRATION_FORM_PATH . '/operations' => 'PATCH',
			self::REGISTRATION_FORM_PATH . '/operations/preview' => 'POST',
			self::REGISTRATION_FORM_PATH . '/test' => 'POST',
		];
		return isset( $registration_methods[ strtolower( $path ) ] ) && $registration_methods[ strtolower( $path ) ] === $method;
	}

	/** Native field create/update writes must use the focused idempotent command. */
	public static function requires_field_idempotency( string $path, string $method ): bool {
		$path = rtrim( $path, '/' );
		$method = strtoupper( $method );
		if ( IARF_MCP_Path::equals( $path, self::PROFILE_FIELDS_PATH ) ) {
			return 'POST' === $method;
		}
		if ( IARF_MCP_Path::match( '#\A/iarf/v1/admin/profile-fields/([^/]+)\z#', $path, $matches ) ) {
			return self::valid_field_key( $matches[1] ) && 'PUT' === $method;
		}
		return false;
	}

	/** The only POST routes the read-only preview tool may call in this family. */
	public static function is_preview_path( string $path ): bool {
		$path = rtrim( $path, '/' );
		return ( IARF_MCP_Path::match( '#\A/iarf/v1/admin/profile-fields/([^/]+)/preview\z#', $path, $matches ) && self::valid_field_key( $matches[1] ) )
			|| IARF_MCP_Path::one_of( $path, [ self::REGISTRATION_FORM_PATH . '/preview', self::REGISTRATION_FORM_PATH . '/test', self::REGISTRATION_INTEGRATIONS_PATH . '/preview' ] );
	}

	/**
	 * Match a registered WordPress route template without weakening the concrete
	 * field-key rule used at dispatch time.
	 */
	public static function allows_route_template( string $route ): bool {
		if ( ! self::is_profile_family_path( $route ) ) {
			return false;
		}
		$example = preg_replace( '/\(\?P<field_key>[^)]+\)/', 'field_a', $route );
		return is_string( $example ) && self::allows_path( $example );
	}

	/** Method policy for a named field-key route template during discovery. */
	public static function allows_route_method_template( string $route, string $method ): bool {
		if ( ! self::allows_route_template( $route ) ) {
			return false;
		}
		$example = preg_replace( '/\(\?P<field_key>[^)]+\)/', 'field_a', $route );
		return is_string( $example ) && self::allows_method( $example, $method );
	}

	/** Map one focused tool action to an exact method and REST path. */
	public static function map_action( string $action, ?string $field_key = null ): ?array {
		if ( null !== $field_key && ! self::valid_field_key( $field_key ) ) {
			return null;
		}

		switch ( $action ) {
			case 'read_fields':
				if ( null !== $field_key ) {
					return [ 'method' => 'GET', 'path' => self::PROFILE_FIELDS_PATH . '/' . $field_key ];
				}
				return [ 'method' => 'GET', 'path' => self::PROFILE_FIELDS_PATH ];
			case 'read_form':
				return null === $field_key ? [ 'method' => 'GET', 'path' => self::REGISTRATION_FORM_PATH ] : null;
			case 'read_integrations':
				return null === $field_key ? [ 'method' => 'GET', 'path' => self::REGISTRATION_INTEGRATIONS_PATH ] : null;
			case 'preview_integrations':
				return null === $field_key ? [ 'method' => 'POST', 'path' => self::REGISTRATION_INTEGRATIONS_PATH . '/preview' ] : null;
			case 'save_integrations':
				return null === $field_key ? [ 'method' => 'PUT', 'path' => self::REGISTRATION_INTEGRATIONS_PATH ] : null;
			case 'create_field':
				return null === $field_key ? [ 'method' => 'POST', 'path' => self::PROFILE_FIELDS_PATH ] : null;
			case 'preview_field':
				return null !== $field_key ? [ 'method' => 'POST', 'path' => self::PROFILE_FIELDS_PATH . '/' . $field_key . '/preview' ] : null;
			case 'update_field':
				return null !== $field_key ? [ 'method' => 'PUT', 'path' => self::PROFILE_FIELDS_PATH . '/' . $field_key ] : null;
			case 'preview_form':
				return null === $field_key ? [ 'method' => 'POST', 'path' => self::REGISTRATION_FORM_PATH . '/preview' ] : null;
			case 'save_draft':
				return null === $field_key ? [ 'method' => 'PUT', 'path' => self::REGISTRATION_FORM_PATH . '/draft' ] : null;
			case 'publish':
				return null === $field_key ? [ 'method' => 'POST', 'path' => self::REGISTRATION_FORM_PATH . '/publish' ] : null;
			case 'restore':
				return null === $field_key ? [ 'method' => 'POST', 'path' => self::REGISTRATION_FORM_PATH . '/restore' ] : null;
			case 'set_enabled':
				return null === $field_key ? [ 'method' => 'POST', 'path' => self::REGISTRATION_FORM_PATH . '/enabled' ] : null;
			case 'test_form':
				return null === $field_key ? [ 'method' => 'POST', 'path' => self::REGISTRATION_FORM_PATH . '/test' ] : null;
			case 'draft_operations':
				return null === $field_key ? [ 'method' => 'PATCH', 'path' => self::REGISTRATION_FORM_PATH . '/operations' ] : null;
			case 'preview_draft_operations':
				return null === $field_key ? [ 'method' => 'POST', 'path' => self::REGISTRATION_FORM_PATH . '/operations/preview' ] : null;
			case 'read_policy':
				return null === $field_key ? [ 'method' => 'GET', 'path' => self::REGISTRATION_POLICY_PATH ] : null;
			case 'save_policy':
				return null === $field_key ? [ 'method' => 'PUT', 'path' => self::REGISTRATION_POLICY_PATH ] : null;
			case 'read_identity_settings':
				return null === $field_key ? [ 'method' => 'GET', 'path' => self::GOOGLE_IDENTITY_PATH ] : null;
			case 'save_identity_settings':
				return null === $field_key ? [ 'method' => 'PUT', 'path' => self::GOOGLE_IDENTITY_PATH ] : null;
		}
		return null;
	}

	/**
	 * Validate the focused tool's closed top-level contract and resolve it to a
	 * dispatcher request. The controller remains authoritative for body guards.
	 */
	public static function resolve_command( array $arguments ): ?array {
		$action = $arguments['action'] ?? null;
		if ( ! is_string( $action ) ) {
			return null;
		}

		$actions = [
			'read_fields' => [ 'required' => [ 'action' ], 'allowed' => [ 'action', 'field_key' ], 'body' => false, 'idempotency' => false, 'field_key' => 'optional' ],
			'read_form' => [ 'required' => [ 'action' ], 'allowed' => [ 'action' ], 'body' => false, 'idempotency' => false, 'field_key' => 'none' ],
			'read_integrations' => [ 'required' => [ 'action' ], 'allowed' => [ 'action' ], 'body' => false, 'idempotency' => false, 'field_key' => 'none' ],
			'preview_integrations' => [ 'required' => [ 'action', 'body' ], 'allowed' => [ 'action', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'none' ],
			'save_integrations' => [ 'required' => [ 'action', 'body' ], 'allowed' => [ 'action', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'none' ],
			'preview_field' => [ 'required' => [ 'action', 'field_key', 'body' ], 'allowed' => [ 'action', 'field_key', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'required' ],
			'update_field' => [ 'required' => [ 'action', 'field_key', 'body', 'idempotency_key' ], 'allowed' => [ 'action', 'field_key', 'body', 'idempotency_key' ], 'body' => true, 'idempotency' => true, 'field_key' => 'required' ],
			'create_field' => [ 'required' => [ 'action', 'body', 'idempotency_key' ], 'allowed' => [ 'action', 'body', 'idempotency_key' ], 'body' => true, 'idempotency' => true, 'field_key' => 'none' ],
			'preview_form' => [ 'required' => [ 'action', 'body' ], 'allowed' => [ 'action', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'none' ],
			'save_draft' => [ 'required' => [ 'action', 'body' ], 'allowed' => [ 'action', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'none' ],
			'publish' => [ 'required' => [ 'action', 'body' ], 'allowed' => [ 'action', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'none' ],
			'restore' => [ 'required' => [ 'action', 'body' ], 'allowed' => [ 'action', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'none' ],
			'set_enabled' => [ 'required' => [ 'action', 'body' ], 'allowed' => [ 'action', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'none' ],
			'test_form' => [ 'required' => [ 'action', 'body' ], 'allowed' => [ 'action', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'none' ],
			'draft_operations' => [ 'required' => [ 'action', 'body' ], 'allowed' => [ 'action', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'none' ],
			'preview_draft_operations' => [ 'required' => [ 'action', 'body' ], 'allowed' => [ 'action', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'none' ],
			'read_policy' => [ 'required' => [ 'action' ], 'allowed' => [ 'action' ], 'body' => false, 'idempotency' => false, 'field_key' => 'none' ],
			'save_policy' => [ 'required' => [ 'action', 'body' ], 'allowed' => [ 'action', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'none' ],
			'read_identity_settings' => [ 'required' => [ 'action' ], 'allowed' => [ 'action' ], 'body' => false, 'idempotency' => false, 'field_key' => 'none' ],
			'save_identity_settings' => [ 'required' => [ 'action', 'body' ], 'allowed' => [ 'action', 'body' ], 'body' => true, 'idempotency' => false, 'field_key' => 'none' ],
		];
		if ( ! isset( $actions[ $action ] ) ) {
			return null;
		}
		$contract = $actions[ $action ];
		foreach ( array_keys( $arguments ) as $key ) {
			if ( 'view' === $key ) continue;
			if ( ! in_array( $key, $contract['allowed'], true ) ) {
				return null;
			}
		}
		if ( array_key_exists( 'view', $arguments ) && ! in_array( $arguments['view'], [ 'summary', 'full' ], true ) ) {
			return null;
		}
		foreach ( $contract['required'] as $key ) {
			if ( ! array_key_exists( $key, $arguments ) ) {
				return null;
			}
		}
		if ( 'required' === $contract['field_key'] && ! self::valid_field_key( $arguments['field_key'] ) ) {
			return null;
		}
		if ( 'optional' === $contract['field_key'] && array_key_exists( 'field_key', $arguments ) && ! self::valid_field_key( $arguments['field_key'] ) ) {
			return null;
		}
		if ( $contract['body'] && ( ! is_array( $arguments['body'] ) || ( [] !== $arguments['body'] && array_is_list( $arguments['body'] ) ) ) ) {
			return null;
		}

		$headers = [];
		if ( $contract['idempotency'] ) {
			$key = $arguments['idempotency_key'] ?? null;
			if ( ! is_string( $key ) || 1 !== preg_match( self::IDEMPOTENCY_KEY_PATTERN, $key ) ) {
				return null;
			}
			$headers['Idempotency-Key'] = $key;
		}

		$mapping = self::map_action( $action, $arguments['field_key'] ?? null );
		if ( null === $mapping || ! self::allows_method( $mapping['path'], $mapping['method'] ) ) {
			return null;
		}
		return [
			'method' => $mapping['method'],
			'path' => $mapping['path'],
			'body' => $contract['body'] ? $arguments['body'] : [],
			'headers' => $headers,
		];
	}
}
