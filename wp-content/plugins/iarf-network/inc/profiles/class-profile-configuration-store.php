<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-registration-integration-configuration.php';
require_once __DIR__ . '/forms/class-registration-presentation.php';
require_once dirname( __DIR__ ) . '/directory/class-directory-configuration.php';

/**
 * Stores profile configuration as one non-autoloaded JSON option.
 *
 * Reads and writes use the options table directly so a write can compare the
 * exact bytes that were read instead of trusting a possibly stale option cache.
 */
final class IARF_Profile_Configuration_Store {
	const OPTION = 'iarf_profile_configuration_v1';
	const MAX_DOCUMENT_BYTES = 262144;
	private const MAX_COMPOSITION_BYTES = 131072;

	/** @var object|null */
	private $database;

	/**
	 * @param object|null $database Optional wpdb-shaped database for fixtures.
	 */
	public function __construct( $database = null ) {
		$this->database = $database;
	}

	/** Validate a source composition without reading or writing configuration. */
	public function validate_composition( array $composition ): bool {
		return $this->composition_has_valid_shape( $composition )
			&& $this->json_value_within_limit( $composition, self::MAX_COMPOSITION_BYTES );
	}

	/** Validate an already-decoded JSON composition, preserving object/list shape. */
	public function validate_composition_json( stdClass $composition ): bool {
		if ( ! $this->composition_json_shape_is_valid( $composition ) ) {
			return false;
		}
		$json = json_encode( $composition, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) && strlen( $json ) <= self::MAX_COMPOSITION_BYTES;
	}

	/** Convert a validated source composition to its exact JSON object/list shape. */
	public function composition_json_value( array $composition ): stdClass|WP_Error {
		if ( ! $this->validate_composition( $composition ) ) {
			return new WP_Error( 'registration_configuration_invalid', 'Registration configuration is invalid.', [ 'status' => 400 ] );
		}
		$value = $this->composition_to_json_value( $composition );
		if ( ! $value instanceof stdClass ) {
			return new WP_Error( 'registration_configuration_invalid', 'Registration configuration is invalid.', [ 'status' => 400 ] );
		}
		return $value;
	}

	/**
	 * @return array{ok:bool,exists:bool,raw:?string,configuration:?array,revision:?string,status:int,errors:array,error_code:?string}
	 */
	public function read(): array {
		$database = $this->database();
		if ( null === $database ) {
			return $this->failed_read( false, null, null, 503, 'profile_configuration_storage_unavailable', 'Profile configuration storage is unavailable.' );
		}

		try {
			return $this->with_suppressed_errors( $database, function() use ( $database ) {
				$this->clear_database_error( $database );
				$query = $database->prepare(
					'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
					$database->options,
					self::OPTION
				);
				$row = $database->get_row( $query );

				if ( $this->has_database_error( $database ) || false === $row ) {
					return $this->failed_read( false, null, null, 503, 'profile_configuration_storage_unavailable', 'Profile configuration storage is unavailable.' );
				}

				if ( null === $row ) {
					$configuration = $this->empty_configuration();
					return [
						'ok'            => true,
						'exists'        => false,
						'raw'           => null,
						'configuration' => $configuration,
						'revision'      => $this->revision( false, null ),
						'status'        => 200,
						'errors'        => [],
						'error_code'    => null,
					];
				}

				if ( ! is_object( $row ) || ! property_exists( $row, 'option_value' ) || ! is_string( $row->option_value ) ) {
					return $this->failed_read( true, null, null, 503, 'profile_configuration_storage_unavailable', 'Profile configuration storage is unavailable.' );
				}

				$raw = $row->option_value;
				$decoded = $this->decode_json( $raw );
				if ( ! $decoded['ok'] ) {
					return $this->failed_read( true, $raw, null, 400, 'profile_configuration_malformed', 'Profile configuration is invalid.' );
				}

				$errors = $this->validate( $decoded['configuration'] );
				if ( ! empty( $errors ) ) {
					return $this->failed_read( true, $raw, null, 400, 'profile_configuration_invalid', 'Profile configuration is invalid.' );
				}

				return [
					'ok'            => true,
					'exists'        => true,
					'raw'           => $raw,
					'configuration' => $decoded['configuration'],
					'revision'      => $this->revision( true, $raw ),
					'status'        => 200,
					'errors'        => [],
					'error_code'    => null,
				];
			} );
		} catch ( Throwable $error ) {
			return $this->failed_read( false, null, null, 503, 'profile_configuration_storage_unavailable', 'Profile configuration storage is unavailable.' );
		}
	}

	/**
	 * Validate a candidate document and return an error map keyed by fixed
	 * configuration paths. Messages intentionally omit candidate values.
	 *
	 * @return array<string,string>
	 */
	public function validate( array $configuration ): array {
		$errors = [];
		$root_keys = [ 'schema_version', 'bindings', 'policies', 'registration' ];
		$version = $configuration['schema_version'] ?? null;
		$has_directory = array_key_exists( 'directory', $configuration );
		if ( 3 === $version && $has_directory ) {
			$root_keys[] = 'directory';
		}
		if ( $this->has_unknown_keys( $configuration, $root_keys ) || count( $configuration ) !== count( $root_keys ) ) {
			$errors['configuration'] = 'Profile configuration is invalid.';
			return $errors;
		}

		if ( ! isset( $configuration['schema_version'] ) || ! is_int( $configuration['schema_version'] ) || ! in_array( $configuration['schema_version'], [ 1, 2, 3 ], true ) ) {
			$errors['schema_version'] = 'Profile configuration is invalid.';
		}

		$bindings = $configuration['bindings'] ?? null;
		$policies = $configuration['policies'] ?? null;
		$registration = $configuration['registration'] ?? null;
		if ( ! is_array( $bindings ) || ( [] !== $bindings && array_is_list( $bindings ) ) ) {
			$errors['bindings'] = 'Profile configuration is invalid.';
			$bindings = [];
		}
		if ( ! is_array( $policies ) || ( [] !== $policies && array_is_list( $policies ) ) ) {
			$errors['policies'] = 'Profile configuration is invalid.';
			$policies = [];
		}
		if ( $has_directory ) {
			if ( 3 !== $version || ! is_array( $configuration['directory'] ) ) {
				$errors['directory'] = 'Profile configuration is invalid.';
			} else {
				$directory_errors = IARF_Directory_Configuration::validate( $configuration['directory'] );
				foreach ( $directory_errors as $key => $message ) {
					$errors[ 'directory.' . $key ] = $message;
				}
				if ( [] === $directory_errors ) {
					foreach ( IARF_Directory_Configuration::references( $configuration['directory'] ) as $field_key ) {
						if ( ! array_key_exists( $field_key, $bindings ) ) {
							$errors[ 'directory.references.' . $field_key ] = 'Profile configuration is invalid.';
						}
					}
				}
			}
		}

		$native_bindings = [];
		$semantic_roles = [];
		foreach ( $bindings as $field_key => $binding ) {
			$key_is_valid = is_string( $field_key ) && $this->valid_field_key( $field_key );
			$error_key = $key_is_valid ? 'bindings.' . $field_key : 'bindings';
			if ( ! $key_is_valid || str_starts_with( $field_key, 'buddypress.' ) || ! is_array( $binding ) ) {
				$errors[ $error_key ] = 'Profile configuration is invalid.';
				continue;
			}

			$expected_keys = [ 'provider', 'field_id', 'semantic_role' ];
			if ( $this->has_unknown_keys( $binding, $expected_keys ) || count( $binding ) !== count( $expected_keys ) ) {
				$errors[ $error_key ] = 'Profile configuration is invalid.';
				continue;
			}

			if ( 'buddypress' !== ( $binding['provider'] ?? null ) || ! is_int( $binding['field_id'] ?? null ) || $binding['field_id'] <= 0 ) {
				$errors[ $error_key ] = 'Profile configuration is invalid.';
				continue;
			}

			$role = $binding['semantic_role'] ?? null;
			if ( null !== $role && ( ! is_string( $role ) || ! preg_match( '/\A[a-z][a-z0-9_.-]{0,63}\z/D', $role ) ) ) {
				$errors[ $error_key ] = 'Profile configuration is invalid.';
				continue;
			}

			$source = 'buddypress:' . $binding['field_id'];
			if ( isset( $native_bindings[ $source ] ) ) {
				$errors[ $error_key ] = 'Profile configuration is invalid.';
			} else {
				$native_bindings[ $source ] = true;
			}

			if ( is_string( $role ) ) {
				if ( isset( $semantic_roles[ $role ] ) ) {
					$errors[ $error_key ] = 'Profile configuration is invalid.';
				} else {
					$semantic_roles[ $role ] = true;
				}
			}
		}

		foreach ( $policies as $field_key => $policy ) {
			$key_is_valid = is_string( $field_key ) && $this->valid_field_key( $field_key );
			$error_key = $key_is_valid ? 'policies.' . $field_key : 'policies';
			if ( ! $key_is_valid || str_starts_with( $field_key, 'buddypress.' ) || ! array_key_exists( $field_key, $bindings ) || ! is_array( $policy ) ) {
				$errors[ $error_key ] = 'Profile configuration is invalid.';
				continue;
			}

			$policy_keys = [ 'enabled', 'archived', 'edit_contexts', 'validation' ];
			$policy_keys = array_merge( $policy_keys, [ 'retired_choices', 'choice_source', 'choice_labels', 'presentation' ] );
			if ( $this->has_unknown_keys( $policy, $policy_keys ) ) {
				$errors[ $error_key ] = 'Profile configuration is invalid.';
				continue;
			}
			$config_version = 1 === ( $configuration['schema_version'] ?? null ) ? 1 : 2;
			$choice_errors = ( new IARF_Profile_Choice_Policy() )->validate( $policy, $config_version );
			if ( [] !== $choice_errors ) {
				$errors[ $error_key . '.choice_policy' ] = 'Profile configuration is invalid.';
			}
			if ( array_key_exists( 'retired_choices', $policy ) && ! $this->retired_choices_are_valid( $policy['retired_choices'] ) ) {
				$errors[ $error_key . '.retired_choices' ] = 'Profile configuration is invalid.';
			}

			foreach ( [ 'enabled', 'archived' ] as $boolean_key ) {
				if ( array_key_exists( $boolean_key, $policy ) && ! is_bool( $policy[ $boolean_key ] ) ) {
					$errors[ $error_key . '.' . $boolean_key ] = 'Profile configuration is invalid.';
				}
			}

			if ( array_key_exists( 'edit_contexts', $policy ) ) {
				$contexts = $policy['edit_contexts'];
				$allowed_contexts = [ 'registration', 'profile', 'admin' ];
				if ( ! is_array( $contexts ) || ! array_is_list( $contexts ) ) {
					$errors[ $error_key . '.edit_contexts' ] = 'Profile configuration is invalid.';
				} else {
					$seen_contexts = [];
					foreach ( $contexts as $context ) {
						if ( ! is_string( $context ) || ! in_array( $context, $allowed_contexts, true ) || isset( $seen_contexts[ $context ] ) ) {
							$errors[ $error_key . '.edit_contexts' ] = 'Profile configuration is invalid.';
							break;
						}
						$seen_contexts[ $context ] = true;
					}
				}
			}

			if ( array_key_exists( 'validation', $policy ) ) {
				$validation = $policy['validation'];
				if ( ! is_array( $validation ) || ( [] !== $validation && array_is_list( $validation ) ) ) {
					$errors[ $error_key . '.validation' ] = 'Profile configuration is invalid.';
					continue;
				}

				$validation_keys = [ 'format', 'min_length', 'max_length', 'min_number', 'max_number' ];
				if ( $this->has_unknown_keys( $validation, $validation_keys ) ) {
					$errors[ $error_key . '.validation' ] = 'Profile configuration is invalid.';
					continue;
				}

				if ( array_key_exists( 'format', $validation ) && ! in_array( $validation['format'], [ 'native', 'email', 'url' ], true ) ) {
					$errors[ $error_key . '.validation.format' ] = 'Profile configuration is invalid.';
				}

				foreach ( [ 'min_length', 'max_length' ] as $length_key ) {
					if ( array_key_exists( $length_key, $validation ) && ( ! is_int( $validation[ $length_key ] ) || $validation[ $length_key ] < 0 ) ) {
						$errors[ $error_key . '.validation.' . $length_key ] = 'Profile configuration is invalid.';
					}
				}

				foreach ( [ 'min_number', 'max_number' ] as $number_key ) {
					if ( array_key_exists( $number_key, $validation ) && ( ! $this->is_finite_number( $validation[ $number_key ] ) ) ) {
						$errors[ $error_key . '.validation.' . $number_key ] = 'Profile configuration is invalid.';
					}
				}

				if ( isset( $validation['min_length'], $validation['max_length'] ) && $validation['min_length'] > $validation['max_length'] ) {
					$errors[ $error_key . '.validation' ] = 'Profile configuration is invalid.';
				}
				if ( isset( $validation['min_number'], $validation['max_number'] ) && $validation['min_number'] > $validation['max_number'] ) {
					$errors[ $error_key . '.validation' ] = 'Profile configuration is invalid.';
				}
			}
		}

		if ( ! is_array( $registration ) || $this->has_unknown_keys( $registration, [ 'draft', 'active_revision', 'enabled', 'history', 'integrations' ] ) || ! array_key_exists( 'draft', $registration ) || ! array_key_exists( 'active_revision', $registration ) ) {
			$errors['registration'] = 'Profile configuration is invalid.';
		} else {
			if ( array_key_exists( 'integrations', $registration ) && ( ! in_array( $configuration['schema_version'] ?? null, [ 2, 3 ], true ) || ! is_array( $registration['integrations'] ) || is_wp_error( IARF_Registration_Integration_Configuration::validate( $registration['integrations'] ) ) ) ) {
				$errors['registration.integrations'] = 'Profile configuration is invalid.';
			}
			$draft = $registration['draft'];
			if ( null !== $draft && ( ! is_array( $draft ) || ! $this->validate_composition( $draft ) ) ) {
				$errors['registration.draft'] = 'Profile configuration is invalid.';
			}

			$active_revision = $registration['active_revision'];
			if ( null !== $active_revision && ( ! is_string( $active_revision ) || ! $this->valid_revision( $active_revision ) ) ) {
				$errors['registration.active_revision'] = 'Profile configuration is invalid.';
			}

			if ( array_key_exists( 'enabled', $registration ) && ! is_bool( $registration['enabled'] ) ) {
				$errors['registration.enabled'] = 'Profile configuration is invalid.';
			}

			$history = array_key_exists( 'history', $registration ) ? $registration['history'] : [];
			if ( ! is_array( $history ) || ! array_is_list( $history ) || count( $history ) > 20 ) {
				$errors['registration.history'] = 'Profile configuration is invalid.';
				$history = [];
			}
			$seen_revisions = [];
			foreach ( $history as $revision ) {
				if ( ! is_string( $revision ) || ! $this->valid_revision( $revision ) || isset( $seen_revisions[ $revision ] ) ) {
					$errors['registration.history'] = 'Profile configuration is invalid.';
					break;
				}
				$seen_revisions[ $revision ] = true;
			}
			if ( is_string( $active_revision ) && $this->valid_revision( $active_revision ) && ! isset( $seen_revisions[ $active_revision ] ) ) {
				$errors['registration.history'] = 'Profile configuration is invalid.';
			}
		}

		$encoded = $this->encode_configuration( $configuration );
		if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_DOCUMENT_BYTES ) {
			$errors['configuration'] = 'Profile configuration is invalid.';
		}

		return $errors;
	}

	/**
	 * @return array{ok:bool,status:int,errors:array,error_code:?string,snapshot:?array}
	 */
	public function write( array $snapshot, array $configuration ): array {
		if ( empty( $snapshot['ok'] ) ) {
			if ( 400 === ( $snapshot['status'] ?? null ) ) {
				return $this->write_failure( 400, 'profile_configuration_snapshot_invalid', [ 'configuration' => 'Profile configuration snapshot is invalid.' ] );
			}
			if ( ! array_key_exists( 'status', $snapshot ) ) {
				return $this->write_failure( 400, 'profile_configuration_snapshot_invalid', [ 'configuration' => 'Profile configuration snapshot is invalid.' ] );
			}
			return $this->write_failure( 503, 'profile_configuration_storage_unavailable', [ 'configuration' => 'Profile configuration storage is unavailable.' ] );
		}
		if ( ! $this->valid_snapshot_shape( $snapshot ) ) {
			return $this->write_failure( 400, 'profile_configuration_snapshot_invalid', [ 'configuration' => 'Profile configuration snapshot is invalid.' ] );
		}

		$snapshot_errors = $this->validate( $snapshot['configuration'] );
		if ( ! empty( $snapshot_errors ) || ! $this->snapshot_content_matches_raw( $snapshot ) ) {
			return $this->write_failure( 400, 'profile_configuration_snapshot_invalid', [ 'configuration' => 'Profile configuration snapshot is invalid.' ] );
		}

		$errors = $this->validate( $configuration );
		if ( ! empty( $errors ) ) {
			return $this->write_failure( 400, 'profile_configuration_invalid', $errors );
		}

		$encoded = $this->encode_configuration( $configuration );
		if ( ! is_string( $encoded ) ) {
			return $this->write_failure( 400, 'profile_configuration_invalid', [ 'configuration' => 'Profile configuration is invalid.' ] );
		}

		$database = $this->database();
		if ( null === $database ) {
			return $this->write_failure( 503, 'profile_configuration_storage_unavailable', [ 'configuration' => 'Profile configuration storage is unavailable.' ] );
		}

		try {
			return $this->with_suppressed_errors( $database, function() use ( $database, $snapshot, $encoded ) {
				$current = $this->read();
				if ( empty( $current['ok'] ) ) {
					return $this->write_failure( 503, 'profile_configuration_storage_unavailable', [ 'configuration' => 'Profile configuration storage is unavailable.' ] );
				}
				if ( ! $this->same_snapshot( $current, $snapshot ) ) {
					return $this->write_failure( 409, 'profile_configuration_conflict', [ 'configuration' => 'Profile configuration changed while the update was in progress.' ] );
				}

				$old_raw = $snapshot['exists'] ? $snapshot['raw'] : false;
				$value = function_exists( 'sanitize_option' ) ? sanitize_option( self::OPTION, $encoded ) : $encoded;
				if ( function_exists( 'apply_filters' ) ) {
					$value = apply_filters( 'pre_update_option_' . self::OPTION, $value, $old_raw, self::OPTION );
					$value = apply_filters( 'pre_update_option', $value, self::OPTION, $old_raw );
				}
				if ( ! is_string( $value ) ) {
					return $this->write_failure( 400, 'profile_configuration_invalid', [ 'configuration' => 'Profile configuration is invalid.' ] );
				}

				$filtered = $this->decode_json( $value );
				if ( ! $filtered['ok'] ) {
					return $this->write_failure( 400, 'profile_configuration_invalid', [ 'configuration' => 'Profile configuration is invalid.' ] );
				}
				$filtered_errors = $this->validate( $filtered['configuration'] );
				if ( ! empty( $filtered_errors ) ) {
					return $this->write_failure( 400, 'profile_configuration_invalid', $filtered_errors );
				}

				if ( strlen( $value ) > self::MAX_DOCUMENT_BYTES ) {
					return $this->write_failure( 400, 'profile_configuration_invalid', [ 'configuration' => 'Profile configuration is invalid.' ] );
				}

				if ( $snapshot['exists'] && $value === $snapshot['raw'] ) {
					$verified = $this->read();
					if ( empty( $verified['ok'] ) ) {
						return $this->write_failure( 503, 'profile_configuration_storage_unavailable', [ 'configuration' => 'Profile configuration storage is unavailable.' ] );
					}
					if ( ! $this->same_snapshot( $verified, $snapshot ) ) {
						return $this->write_failure( 409, 'profile_configuration_conflict', [ 'configuration' => 'Profile configuration changed while the update was in progress.' ] );
					}
					return $this->write_success( $verified );
				}

				if ( function_exists( 'do_action' ) ) {
					if ( $snapshot['exists'] ) {
						do_action( 'update_option', self::OPTION, $old_raw, $value );
					} else {
						do_action( 'add_option', self::OPTION, $value );
					}
				}

				if ( $snapshot['exists'] ) {
					$this->clear_database_error( $database );
					$query = $database->prepare(
						"UPDATE %i SET option_value = %s, autoload = 'off' WHERE option_name = %s AND BINARY option_value = BINARY %s",
					$database->options,
					$value,
					self::OPTION,
					$snapshot['raw']
					);
					$updated = $database->query( $query );
					if ( false === $updated || $this->has_database_error( $database ) ) {
						return $this->write_failure( 503, 'profile_configuration_storage_unavailable', [ 'configuration' => 'Profile configuration could not be saved.' ] );
					}
					if ( 0 === (int) $updated ) {
						$latest = $this->read();
						if ( empty( $latest['ok'] ) ) {
							return $this->write_failure( 503, 'profile_configuration_storage_unavailable', [ 'configuration' => 'Profile configuration storage is unavailable.' ] );
						}
						if ( ! $this->same_snapshot( $latest, $snapshot ) ) {
							return $this->write_failure( 409, 'profile_configuration_conflict', [ 'configuration' => 'Profile configuration changed while the update was in progress.' ] );
						}
						return $this->write_failure( 503, 'profile_configuration_storage_unavailable', [ 'configuration' => 'Profile configuration could not be saved.' ] );
					}
					if ( 1 !== (int) $updated ) {
						return $this->write_failure( 503, 'profile_configuration_storage_unavailable', [ 'configuration' => 'Profile configuration could not be saved.' ] );
					}
				} else {
					$this->clear_database_error( $database );
					$query = $database->prepare(
						"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
						$database->options,
						self::OPTION,
						$value
					);
					$inserted = $database->query( $query );
					if ( false === $inserted || 1 !== (int) $inserted || $this->has_database_error( $database ) ) {
						$latest = $this->read();
						if ( ! empty( $latest['ok'] ) && ! empty( $latest['exists'] ) ) {
							return $this->write_failure( 409, 'profile_configuration_conflict', [ 'configuration' => 'Profile configuration changed while the update was in progress.' ] );
						}
						return $this->write_failure( 503, 'profile_configuration_storage_unavailable', [ 'configuration' => 'Profile configuration could not be saved.' ] );
					}
				}

				$this->invalidate_option_caches();
				$committed = $this->read();
				if ( empty( $committed['ok'] ) ) {
					return $this->write_failure( 503, 'profile_configuration_storage_unavailable', [ 'configuration' => 'Profile configuration storage is unavailable.' ] );
				}
				if ( ! $committed['exists'] || $committed['raw'] !== $value ) {
					return $this->write_failure( 503, 'profile_configuration_storage_unavailable', [ 'configuration' => 'Profile configuration could not be verified after saving.' ] );
				}

				if ( function_exists( 'do_action' ) ) {
					if ( $snapshot['exists'] ) {
						do_action( 'update_option_' . self::OPTION, $old_raw, $value, self::OPTION );
						do_action( 'updated_option', self::OPTION, $old_raw, $value );
					} else {
						do_action( 'add_option_' . self::OPTION, self::OPTION, $value );
						do_action( 'added_option', self::OPTION, $value );
					}
				}

				return $this->write_success( $committed );
			} );
		} catch ( Throwable $error ) {
			return $this->write_failure( 503, 'profile_configuration_storage_unavailable', [ 'configuration' => 'Profile configuration storage is unavailable.' ] );
		}
	}

	/** @return array */
	private function empty_configuration(): array {
		return [
			'schema_version' => 1,
			'bindings'       => [],
			'policies'       => [],
			'registration'   => [ 'draft' => null, 'active_revision' => null ],
		];
	}

	private function database() {
		$database = $this->database;
		if ( null === $database ) {
			$database = $GLOBALS['wpdb'] ?? null;
		}
		if ( ! is_object( $database ) || ! isset( $database->options ) ) {
			return null;
		}
		foreach ( [ 'prepare', 'get_row', 'query', 'suppress_errors' ] as $method ) {
			if ( ! method_exists( $database, $method ) ) {
				return null;
			}
		}
		return $database;
	}

	private function with_suppressed_errors( $database, callable $callback ) {
		$previous = $database->suppress_errors();
		$database->suppress_errors( true );
		try {
			return $callback();
		} finally {
			$database->suppress_errors( $previous );
		}
	}

	private function clear_database_error( $database ): void {
		if ( isset( $database->last_error ) ) {
			$database->last_error = '';
		}
	}

	private function has_database_error( $database ): bool {
		return isset( $database->last_error ) && '' !== trim( (string) $database->last_error );
	}

	private function failed_read( bool $exists, ?string $raw, ?array $configuration, int $status, string $code, string $message ): array {
		return [
			'ok'            => false,
			'exists'        => $exists,
			'raw'           => $raw,
			'configuration' => $configuration,
			'revision'      => null === $raw ? null : $this->revision( true, $raw ),
			'status'        => $status,
			'errors'        => [ 'configuration' => $message ],
			'error_code'    => $code,
		];
	}

	private function write_failure( int $status, string $code, array $errors ): array {
		return [ 'ok' => false, 'status' => $status, 'errors' => $errors, 'error_code' => $code, 'snapshot' => null ];
	}

	private function write_success( array $snapshot ): array {
		return [ 'ok' => true, 'status' => 200, 'errors' => [], 'error_code' => null, 'snapshot' => $snapshot ];
	}

	private function revision( bool $exists, ?string $raw ): string {
		return hash( 'sha256', ( $exists ? "exists\0" : "absent\0" ) . ( $raw ?? '' ) );
	}

	private function same_snapshot( array $left, array $right ): bool {
		if ( empty( $left['ok'] ) || empty( $right['ok'] ) || ! isset( $left['exists'], $right['exists'] ) || $left['exists'] !== $right['exists'] ) {
			return false;
		}
		if ( ! $left['exists'] ) {
			return $left['raw'] === null && $right['raw'] === null;
		}
		return is_string( $left['raw'] ?? null ) && is_string( $right['raw'] ?? null ) && $left['raw'] === $right['raw'];
	}

	private function valid_snapshot_shape( array $snapshot ): bool {
		if ( true !== ( $snapshot['ok'] ?? null ) || ! isset( $snapshot['exists'] ) || ! is_bool( $snapshot['exists'] ) || 200 !== ( $snapshot['status'] ?? null ) || ! is_array( $snapshot['configuration'] ?? null ) || ! is_string( $snapshot['revision'] ?? null ) ) {
			return false;
		}
		if ( $snapshot['exists'] ) {
			return is_string( $snapshot['raw'] ?? null );
		}
		return null === ( $snapshot['raw'] ?? null );
	}

	private function snapshot_content_matches_raw( array $snapshot ): bool {
		if ( ! hash_equals( $this->revision( $snapshot['exists'], $snapshot['raw'] ), $snapshot['revision'] ) ) {
			return false;
		}
		if ( ! $snapshot['exists'] ) {
			return $snapshot['configuration'] === $this->empty_configuration();
		}
		$decoded = $this->decode_json( $snapshot['raw'] );
		return $decoded['ok'] && $decoded['configuration'] === $snapshot['configuration'];
	}

	private function decode_json( string $raw ): array {
		if ( strlen( $raw ) > self::MAX_DOCUMENT_BYTES ) {
			return [ 'ok' => false, 'configuration' => null ];
		}
		$decoded = json_decode( $raw );
		if ( JSON_ERROR_NONE !== json_last_error() || ! $decoded instanceof stdClass || ! $this->has_valid_json_container_shapes( $decoded ) ) {
			return [ 'ok' => false, 'configuration' => null ];
		}
		return [ 'ok' => true, 'configuration' => $this->json_value_to_php( $decoded ) ];
	}

	private function has_valid_json_container_shapes( stdClass $decoded ): bool {
		if ( ! isset( $decoded->bindings, $decoded->policies, $decoded->registration ) || ! $decoded->bindings instanceof stdClass || ! $decoded->policies instanceof stdClass || ! $decoded->registration instanceof stdClass ) {
			return false;
		}
		if ( property_exists( $decoded, 'directory' ) && ( 3 !== ( $decoded->schema_version ?? null ) || ! $this->directory_json_shape_is_valid( $decoded->directory ) ) ) {
			return false;
		}
		foreach ( get_object_vars( $decoded->bindings ) as $binding ) {
			if ( ! $binding instanceof stdClass ) {
				return false;
			}
		}
		foreach ( get_object_vars( $decoded->policies ) as $policy ) {
			if ( ! $policy instanceof stdClass ) {
				return false;
			}
			if ( property_exists( $policy, 'retired_choices' ) && ( ! is_array( $policy->retired_choices ) || ! array_is_list( $policy->retired_choices ) ) ) {
				return false;
			}
			if ( property_exists( $policy, 'validation' ) && ! $policy->validation instanceof stdClass ) {
				return false;
			}
			if ( property_exists( $policy, 'edit_contexts' ) && ! is_array( $policy->edit_contexts ) ) {
				return false;
			}
			if ( property_exists( $policy, 'choice_source' ) && null !== $policy->choice_source && ! $policy->choice_source instanceof stdClass ) {
				return false;
			}
			if ( property_exists( $policy, 'choice_source' ) && $policy->choice_source instanceof stdClass && property_exists( $policy->choice_source, 'options' ) ) {
				if ( ! is_array( $policy->choice_source->options ) || ! array_is_list( $policy->choice_source->options ) ) {
					return false;
				}
				foreach ( $policy->choice_source->options as $option ) {
					if ( ! $option instanceof stdClass ) {
						return false;
					}
				}
			}
			if ( property_exists( $policy, 'choice_labels' ) && null !== $policy->choice_labels ) {
				if ( ! is_array( $policy->choice_labels ) || ! array_is_list( $policy->choice_labels ) ) {
					return false;
				}
				foreach ( $policy->choice_labels as $label ) {
					if ( ! $label instanceof stdClass ) {
						return false;
					}
				}
			}
			if ( property_exists( $policy, 'presentation' ) && null !== $policy->presentation && ! $policy->presentation instanceof stdClass ) {
				return false;
			}
		}
		$registration = $decoded->registration;
		if ( property_exists( $registration, 'integrations' ) ) {
			if ( ! $registration->integrations instanceof stdClass ) return false;
			foreach ( [ 'controls', 'consents', 'transforms' ] as $map ) if ( ! ( $registration->integrations->{$map} ?? null ) instanceof stdClass ) return false;
		}
		if ( property_exists( $registration, 'draft' ) && null !== $registration->draft ) {
			if ( ! $registration->draft instanceof stdClass || ! $this->composition_json_shape_is_valid( $registration->draft ) ) {
				return false;
			}
		}
		if ( property_exists( $registration, 'history' ) && ! is_array( $registration->history ) ) {
			return false;
		}
		if ( property_exists( $registration, 'enabled' ) && ! is_bool( $registration->enabled ) ) {
			return false;
		}
		if ( property_exists( $registration, 'active_revision' ) && null !== $registration->active_revision && ! is_string( $registration->active_revision ) ) {
			return false;
		}
		return true;
	}

	private function directory_json_shape_is_valid( $directory ): bool {
		if ( ! $directory instanceof stdClass ) {
			return false;
		}
		$values = get_object_vars( $directory );
		if ( ! $this->exact_keys( $values, [ 'schema_version', 'filters', 'details', 'summary_field', 'member_types', 'defaults', 'value_rules' ] )
			|| ! is_array( $directory->filters ?? null )
			|| ! is_array( $directory->details ?? null )
			|| ! is_array( $directory->member_types ?? null )
			|| ! is_array( $directory->value_rules ?? null )
			|| ! ( $directory->defaults ?? null ) instanceof stdClass
		) {
			return false;
		}
		foreach ( [ $directory->filters, $directory->details, $directory->member_types ] as $rows ) {
			if ( ! array_is_list( $rows ) ) {
				return false;
			}
			foreach ( $rows as $row ) {
				if ( ! $row instanceof stdClass ) {
					return false;
				}
			}
		}
		if ( ! array_is_list( $directory->value_rules ) ) {
			return false;
		}
		foreach ( $directory->value_rules as $rule ) {
			if ( ! $rule instanceof stdClass || ! is_array( $rule->excluded_values ?? null ) || ! is_array( $rule->labels ?? null ) || ! is_array( $rule->badges ?? null )
				|| ! array_is_list( $rule->excluded_values ) || ! array_is_list( $rule->labels ) || ! array_is_list( $rule->badges )
			) {
				return false;
			}
			foreach ( [ $rule->labels, $rule->badges ] as $rows ) {
				foreach ( $rows as $row ) {
					if ( ! $row instanceof stdClass ) {
						return false;
					}
				}
			}
		}
		return true;
	}

	private function composition_json_shape_is_valid( stdClass $composition ): bool {
		$keys = array_keys( get_object_vars( $composition ) );
		sort( $keys, SORT_STRING );
		$expected = [ 'description', 'form_key', 'schema_version', 'sections', 'title' ];
		$version = $composition->schema_version ?? null;
		if ( $keys !== $expected || ! in_array( $version, [ 1, 2 ], true ) || 'main' !== ( $composition->form_key ?? null ) || ! is_string( $composition->title ?? null ) || ! is_string( $composition->description ?? null ) || ! is_array( $composition->sections ?? null ) || ! array_is_list( $composition->sections ) ) {
			return false;
		}
		foreach ( $composition->sections as $section ) {
			if ( ! $section instanceof stdClass ) {
				return false;
			}
			$section_keys = array_keys( get_object_vars( $section ) );
			sort( $section_keys, SORT_STRING );
			if ( [ 'description', 'id', 'items', 'title' ] !== $section_keys || ! is_string( $section->id ?? null ) || ! is_string( $section->title ?? null ) || ! is_string( $section->description ?? null ) || ! is_array( $section->items ?? null ) || ! array_is_list( $section->items ) ) {
				return false;
			}
			foreach ( $section->items as $item ) {
				if ( ! $item instanceof stdClass || ! $this->composition_item_keys_are_valid( $item, $version ) || ! $this->plain_json_value_is_valid( $item ) ) {
					return false;
				}
				foreach ( [ 'when', 'required_when' ] as $condition_key ) {
					if ( property_exists( $item, $condition_key ) && null !== $item->{$condition_key} && ! $item->{$condition_key} instanceof stdClass ) {
					return false;
				}
				if ( property_exists( $item, $condition_key ) && null !== $item->{$condition_key} && ! $this->condition_json_shape_is_valid( $item->{$condition_key}, $version ) ) {
					return false;
				}
				if ( property_exists( $item, 'selection' ) && ! $this->selection_json_shape_is_valid( $item->selection, $version ) ) {
					return false;
				}
				if ( property_exists( $item, 'presentation' ) && ! $this->presentation_json_shape_is_valid( $item->presentation ) ) {
					return false;
				}
			}
			}
		}
		return $this->plain_json_value_is_valid( $composition );
	}

	private function plain_json_value_is_valid( $value, int $depth = 0 ): bool {
		if ( $depth > 64 ) {
			return false;
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) ) {
			return true;
		}
		if ( is_float( $value ) ) {
			return is_finite( $value );
		}
		if ( is_string( $value ) ) {
			return 1 === preg_match( '//u', $value ) && ! str_contains( $value, "\0" );
		}
		if ( $value instanceof stdClass ) {
			foreach ( get_object_vars( $value ) as $key => $child ) {
				if ( 1 !== preg_match( '//u', (string) $key ) || str_contains( (string) $key, "\0" ) || ! $this->plain_json_value_is_valid( $child, $depth + 1 ) ) {
					return false;
				}
			}
			return true;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $child ) {
				if ( ! $this->plain_json_value_is_valid( $child, $depth + 1 ) ) {
					return false;
				}
			}
			return true;
		}
		return false;
	}

	private function composition_has_valid_shape( array $composition ): bool {
		$version = $composition['schema_version'] ?? null;
		if ( ! $this->exact_keys( $composition, [ 'schema_version', 'form_key', 'title', 'description', 'sections' ] ) || ! in_array( $version, [ 1, 2 ], true ) || 'main' !== ( $composition['form_key'] ?? null ) || ! is_string( $composition['title'] ?? null ) || ! is_string( $composition['description'] ?? null ) || ! is_array( $composition['sections'] ?? null ) || ! array_is_list( $composition['sections'] ) ) {
			return false;
		}
		foreach ( $composition['sections'] as $section ) {
			if ( ! is_array( $section ) || ! $this->exact_keys( $section, [ 'id', 'title', 'description', 'items' ] ) || ! is_string( $section['id'] ?? null ) || ! is_string( $section['title'] ?? null ) || ! is_string( $section['description'] ?? null ) || ! is_array( $section['items'] ?? null ) || ! array_is_list( $section['items'] ) ) {
				return false;
			}
			foreach ( $section['items'] as $item ) {
				if ( ! is_array( $item ) || [] === $item || array_is_list( $item ) || ! $this->composition_item_keys_are_valid( $item, $version ) || ! $this->plain_php_json_value_is_valid( $item ) ) {
					return false;
				}
				foreach ( [ 'when', 'required_when' ] as $condition_key ) {
					if ( array_key_exists( $condition_key, $item ) && null !== $item[ $condition_key ] && ( ! is_array( $item[ $condition_key ] ) || [] === $item[ $condition_key ] || array_is_list( $item[ $condition_key ] ) ) ) {
						return false;
					}
					if ( array_key_exists( $condition_key, $item ) && null !== $item[ $condition_key ] && ! $this->condition_php_shape_is_valid( $item[ $condition_key ], $version ) ) {
						return false;
					}
				}
				if ( array_key_exists( 'selection', $item ) && ! $this->selection_php_shape_is_valid( $item['selection'], $version ) ) {
					return false;
				}
				if ( array_key_exists( 'presentation', $item ) && ! $this->presentation_php_shape_is_valid( $item['presentation'] ) ) {
					return false;
				}
			}
		}
		return $this->plain_php_json_value_is_valid( $composition );
	}

	private function composition_item_keys_are_valid( $item, int $version ): bool {
		$values = $item instanceof stdClass ? get_object_vars( $item ) : $item;
		if ( ! is_array( $values ) ) {
			return false;
		}
		$kind = $values['kind'] ?? null;
		$schemas = [
			'account' => [ [ 'id', 'kind', 'account_key' ], [ 'label', 'help' ] ],
			'profile' => [ [ 'id', 'kind', 'field_key', 'required' ], [ 'label', 'help', 'widget', 'choice_source', 'when', 'required_when' ] ],
			'control' => [ [ 'id', 'kind', 'control_key', 'required' ], [ 'label', 'help', 'when', 'required_when' ] ],
			'consent' => [ [ 'id', 'kind', 'consent_key' ], [ 'label', 'help' ] ],
		];
		if ( ! is_string( $kind ) || ! isset( $schemas[ $kind ] ) ) {
			return false;
		}
		[ $required, $optional ] = $schemas[ $kind ];
		if ( 2 === $version && in_array( $kind, [ 'profile', 'control' ], true ) ) {
			$optional = array_merge( $optional, [ 'selection', 'presentation' ] );
		}
		foreach ( array_keys( $values ) as $key ) {
			if ( ! is_string( $key ) || ( ! in_array( $key, $required, true ) && ! in_array( $key, $optional, true ) ) ) {
				return false;
			}
		}
		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $values ) ) {
				return false;
			}
		}
		return true;
	}

	private function presentation_json_shape_is_valid( $presentation ): bool {
		if ( ! $presentation instanceof stdClass ) {
			return false;
		}
		$values = get_object_vars( $presentation );
		if ( $this->has_unknown_keys( $values, [ 'width', 'choice_groups', 'choice_descriptions' ] )
			|| ! property_exists( $presentation, 'width' )
			|| ! is_string( $presentation->width )
			|| ! in_array( $presentation->width, [ 'full', 'half' ], true )
		) {
			return false;
		}
		if ( property_exists( $presentation, 'choice_groups' ) ) {
			$groups = $presentation->choice_groups;
			if ( ! is_array( $groups ) || ! array_is_list( $groups ) || [] === $groups || count( $groups ) > 8 ) {
				return false;
			}
			foreach ( $groups as $group ) {
				if ( ! $group instanceof stdClass ) {
					return false;
				}
				$group_values = get_object_vars( $group );
				if ( $this->has_unknown_keys( $group_values, [ 'title', 'description', 'values' ] ) || 3 !== count( $group_values )
					|| ! is_string( $group->title ?? null ) || ! is_string( $group->description ?? null )
					|| ! is_array( $group->values ?? null ) || ! array_is_list( $group->values ) || [] === $group->values || count( $group->values ) > 100
				) {
					return false;
				}
				foreach ( $group->values as $value ) {
					if ( ! is_string( $value ) ) {
						return false;
					}
				}
			}
		}
		if ( property_exists( $presentation, 'choice_descriptions' ) ) {
			$descriptions = $presentation->choice_descriptions;
			if ( ! is_array( $descriptions ) || ! array_is_list( $descriptions ) || [] === $descriptions || count( $descriptions ) > 100 ) {
				return false;
			}
			foreach ( $descriptions as $entry ) {
				if ( ! $entry instanceof stdClass ) {
					return false;
				}
				$entry_values = get_object_vars( $entry );
				if ( $this->has_unknown_keys( $entry_values, [ 'value', 'description' ] ) || 2 !== count( $entry_values )
					|| ! is_string( $entry->value ?? null ) || ! is_string( $entry->description ?? null )
				) {
					return false;
				}
			}
		}
		return true;
	}

	private function presentation_php_shape_is_valid( $presentation ): bool {
		return IARF_Registration_Presentation::structurally_valid( $presentation );
	}

	private function selection_json_shape_is_valid( $selection, int $version ): bool {
		if ( null === $selection ) {
			return true;
		}
		if ( 1 === $version || ! $selection instanceof stdClass ) {
			return false;
		}
		$values = get_object_vars( $selection );
		return $this->selection_shape_values_are_valid( $values, true );
	}

	private function selection_php_shape_is_valid( $selection, int $version ): bool {
		if ( null === $selection ) {
			return true;
		}
		if ( 1 === $version || ! is_array( $selection ) || ( [] !== $selection && array_is_list( $selection ) ) ) {
			return false;
		}
		return $this->selection_shape_values_are_valid( $selection, false );
	}

	private function selection_shape_values_are_valid( array $selection, bool $json ): bool {
		$allowed = [ 'min', 'max', 'exclusive_groups', 'exclude_when' ];
		foreach ( array_keys( $selection ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				return false;
			}
		}
		foreach ( [ 'min', 'max' ] as $key ) {
			if ( array_key_exists( $key, $selection ) && null !== $selection[ $key ] && ! is_int( $selection[ $key ] ) ) {
				return false;
			}
		}
		foreach ( [ 'exclusive_groups', 'exclude_when' ] as $key ) {
			if ( array_key_exists( $key, $selection ) && ( ! is_array( $selection[ $key ] ) || ! array_is_list( $selection[ $key ] ) ) ) {
				return false;
			}
		}
		foreach ( $selection['exclusive_groups'] ?? [] as $group ) {
			if ( ! is_array( $group ) || ! array_is_list( $group ) ) {
				return false;
			}
			foreach ( $group as $value ) {
				if ( ! is_string( $value ) ) {
					return false;
				}
			}
		}
		foreach ( $selection['exclude_when'] ?? [] as $entry ) {
			$values = $json && $entry instanceof stdClass ? get_object_vars( $entry ) : $entry;
			if ( ! is_array( $values ) || ! $this->exact_keys( $values, [ 'values', 'when' ] ) || ! is_array( $values['values'] ) || ! array_is_list( $values['values'] ) ) {
				return false;
			}
			foreach ( $values['values'] as $value ) {
				if ( ! is_string( $value ) ) {
					return false;
				}
			}
			$condition = $values['when'];
			if ( $json ) {
				if ( ! $condition instanceof stdClass || ! $this->condition_json_shape_is_valid( $condition, 2 ) ) {
					return false;
				}
			} elseif ( ! is_array( $condition ) || [] === $condition || array_is_list( $condition ) || ! $this->condition_php_shape_is_valid( $condition, 2 ) ) {
				return false;
			}
		}
		return true;
	}

	private function condition_json_shape_is_valid( $condition, int $version, int $depth = 1 ): bool {
		if ( ! $condition instanceof stdClass || $depth > 4 ) {
			return false;
		}
		return $this->condition_shape_values_are_valid( get_object_vars( $condition ), $version, $depth, true );
	}

	private function condition_php_shape_is_valid( array $condition, int $version, int $depth = 1 ): bool {
		if ( [] === $condition || array_is_list( $condition ) || $depth > 4 ) {
			return false;
		}
		return $this->condition_shape_values_are_valid( $condition, $version, $depth, false );
	}

	private function condition_shape_values_are_valid( array $condition, int $version, int $depth, bool $json ): bool {
		if ( $this->exact_keys( $condition, [ 'item_id', 'op' ] ) ) {
			return 2 === $version && is_string( $condition['item_id'] ) && is_string( $condition['op'] ) && in_array( $condition['op'], [ 'answered', 'not_answered' ], true );
		}
		if ( $this->exact_keys( $condition, [ 'item_id', 'op', 'value' ] ) ) {
			if ( ! is_string( $condition['item_id'] ) || ! is_string( $condition['op'] ) ) {
				return false;
			}
			$op = $condition['op'];
			if ( 1 === $version && ! in_array( $op, [ 'eq', 'contains' ], true ) ) {
				return false;
			}
			if ( 2 === $version && ! in_array( $op, [ 'eq', 'neq', 'contains', 'not_contains' ], true ) ) {
				return false;
			}
			$value = $condition['value'];
			if ( in_array( $op, [ 'contains', 'not_contains' ], true ) ) {
				return is_string( $value );
			}
			return is_string( $value ) || is_int( $value ) || is_bool( $value ) || ( is_float( $value ) && is_finite( $value ) );
		}
		if ( $depth >= 4 || ( ! $this->exact_keys( $condition, [ 'all' ] ) && ! $this->exact_keys( $condition, [ 'any' ] ) ) ) {
			return false;
		}
		$children = $condition['all'] ?? $condition['any'] ?? null;
		if ( ! is_array( $children ) || ! array_is_list( $children ) || [] === $children || count( $children ) > 16 ) {
			return false;
		}
		foreach ( $children as $child ) {
			if ( $json ? ! $this->condition_json_shape_is_valid( $child, $version, $depth + 1 ) : ( ! is_array( $child ) || ! $this->condition_php_shape_is_valid( $child, $version, $depth + 1 ) ) ) {
				return false;
			}
		}
		return true;
	}

	private function plain_php_json_value_is_valid( $value, int $depth = 0 ): bool {
		if ( $depth > 64 ) {
			return false;
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) ) {
			return true;
		}
		if ( is_float( $value ) ) {
			return is_finite( $value );
		}
		if ( is_string( $value ) ) {
			return 1 === preg_match( '//u', $value ) && ! str_contains( $value, "\0" );
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $key => $child ) {
			if ( ! is_int( $key ) && ( 1 !== preg_match( '//u', $key ) || str_contains( $key, "\0" ) ) ) {
				return false;
			}
			if ( ! $this->plain_php_json_value_is_valid( $child, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	private function json_value_within_limit( array $value, int $maximum_bytes ): bool {
		$json = json_encode( $this->array_to_json_value( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) && strlen( $json ) <= $maximum_bytes;
	}

	private function json_value_to_php( $value ) {
		if ( $value instanceof stdClass ) {
			$output = [];
			foreach ( get_object_vars( $value ) as $key => $child ) {
				$output[ $key ] = $this->json_value_to_php( $child );
			}
			return $output;
		}
		if ( is_array( $value ) ) {
			return array_map( [ $this, 'json_value_to_php' ], $value );
		}
		return $value;
	}

	private function encode_configuration( array $configuration ) {
		$bindings = new stdClass();
		foreach ( (array) ( $configuration['bindings'] ?? [] ) as $key => $binding ) {
			$binding_object = new stdClass();
			if ( is_array( $binding ) ) {
				foreach ( $binding as $binding_key => $binding_value ) {
					$binding_object->{(string) $binding_key} = $binding_value;
				}
			}
			$bindings->{(string) $key} = $binding_object;
		}

		$policies = new stdClass();
		foreach ( (array) ( $configuration['policies'] ?? [] ) as $key => $policy ) {
			$policy_object = new stdClass();
			if ( is_array( $policy ) ) {
				foreach ( $policy as $policy_key => $policy_value ) {
					if ( 'validation' === $policy_key && is_array( $policy_value ) ) {
						$policy_value = $this->map_to_object( $policy_value );
					} elseif ( 'choice_source' === $policy_key && is_array( $policy_value ) ) {
						$policy_value = $this->array_to_json_value( $policy_value );
					} elseif ( 'choice_labels' === $policy_key && is_array( $policy_value ) ) {
						$policy_value = $this->array_to_json_value( array_values( $policy_value ) );
					} elseif ( 'presentation' === $policy_key && is_array( $policy_value ) ) {
						$policy_value = $this->map_to_object( $policy_value );
					}
					$policy_object->{(string) $policy_key} = $policy_value;
				}
			}
			$policies->{(string) $key} = $policy_object;
		}

		$registration = new stdClass();
		foreach ( (array) ( $configuration['registration'] ?? [] ) as $registration_key => $registration_value ) {
			if ( 'integrations' === $registration_key && is_array( $registration_value ) ) {
				$registration_value = $this->array_to_json_value( $registration_value );
				foreach ( [ 'controls', 'consents', 'transforms' ] as $map ) $registration_value->{$map} = $this->map_to_object( $configuration['registration']['integrations'][ $map ] ?? [] );
			} elseif ( 'draft' === $registration_key && is_array( $registration_value ) ) {
				$registration_value = $this->composition_to_json_value( $registration_value );
			} elseif ( 'history' === $registration_key && is_array( $registration_value ) ) {
				$registration_value = array_values( $registration_value );
			}
			$registration->{(string) $registration_key} = $registration_value;
		}
		$root = new stdClass();
		$root->schema_version = $configuration['schema_version'] ?? null;
		$root->bindings = $bindings;
		$root->policies = $policies;
		$root->registration = $registration;
		if ( array_key_exists( 'directory', $configuration ) ) {
			$root->directory = $this->array_to_json_value( $configuration['directory'] );
		}

		return json_encode( $root, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
	}

	private function map_to_object( $value ) {
		$object = new stdClass();
		if ( ! is_array( $value ) ) {
			return $object;
		}
		foreach ( $value as $key => $child ) {
			$object->{(string) $key} = $child;
		}
		return $object;
	}

	private function array_to_json_value( array $value ) {
		if ( array_is_list( $value ) ) {
			return array_map( function( $child ) {
				return is_array( $child ) ? $this->array_to_json_value( $child ) : $child;
			}, $value );
		}
		$object = new stdClass();
		foreach ( $value as $key => $child ) {
			$object->{(string) $key} = is_array( $child ) ? $this->array_to_json_value( $child ) : $child;
		}
		return $object;
	}

	private function composition_to_json_value( array $composition ) {
		$json = $this->array_to_json_value( $composition );
		if ( ! $json instanceof stdClass || 2 !== ( $composition['schema_version'] ?? null ) || ! is_array( $json->sections ?? null ) ) {
			return $json;
		}
		foreach ( $json->sections as $section ) {
			if ( ! $section instanceof stdClass || ! is_array( $section->items ?? null ) ) {
				continue;
			}
			foreach ( $section->items as $item ) {
				if ( $item instanceof stdClass && property_exists( $item, 'selection' ) && is_array( $item->selection ) && [] === $item->selection ) {
					$item->selection = new stdClass();
				}
			}
		}
		return $json;
	}

	private function exact_keys( array $value, array $keys ): bool {
		return count( $value ) === count( $keys ) && [] === array_diff( $keys, array_keys( $value ) ) && [] === array_diff( array_keys( $value ), $keys );
	}

	private function valid_revision( string $revision ): bool {
		return 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $revision );
	}

	private function has_unknown_keys( array $value, array $allowed ): bool {
		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				return true;
			}
		}
		return false;
	}

	private function valid_field_key( string $key ): bool {
		return 1 === preg_match( '/\A[a-z][a-z0-9_.-]{1,127}\z/D', $key );
	}

	private function is_finite_number( $value ): bool {
		return ( is_int( $value ) || is_float( $value ) ) && is_finite( (float) $value );
	}

	private function retired_choices_are_valid( $choices ): bool {
		if ( ! is_array( $choices ) || ! array_is_list( $choices ) || count( $choices ) > 1000 ) {
			return false;
		}
		$seen = [];
		foreach ( $choices as $choice ) {
			if ( ! is_string( $choice ) || '' === $choice || 1 !== preg_match( '//u', $choice ) || str_contains( $choice, "\0" ) ) {
				return false;
			}
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $choice, 'UTF-8' ) : preg_match_all( '/./us', $choice, $matches );
			if ( false === $length || $length > 200 || isset( $seen[ $choice ] ) ) {
				return false;
			}
			$seen[ $choice ] = true;
		}
		return true;
	}

	private function invalidate_option_caches(): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
