<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores immutable, value-free registration compositions in private options.
 */
final class IARF_Registration_Snapshot_Store {
	private const PREFIX = 'iarf_registration_snapshot_';
	private const MAX_DOCUMENT_BYTES = 262144;

	/** @var object|null */
	private $database;
	private IARF_Profile_Configuration_Store $configuration_store;

	/**
	 * @param object|null $database Optional wpdb-shaped database for fixtures.
	 */
	public function __construct( $database = null ) {
		$this->database = $database;
		$this->configuration_store = new IARF_Profile_Configuration_Store();
	}

	/**
	 * Read a validated immutable snapshot by its content reference.
	 *
	 * @return array|null|WP_Error
	 */
	public function read( string $revision ): array|null|WP_Error {
		if ( ! $this->valid_revision( $revision ) ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		$database = $this->database();
		if ( null === $database ) {
			return $this->storage_error();
		}

		try {
			return $this->with_suppressed_errors( $database, function() use ( $database, $revision ) {
				$this->clear_database_error( $database );
				$query = $database->prepare(
					'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
					$database->options,
					$this->option_name( $revision )
				);
				$row = $database->get_row( $query );
				if ( $this->has_database_error( $database ) || false === $row ) {
					return $this->storage_error();
				}
				if ( null === $row ) {
					return null;
				}
				if ( ! is_object( $row ) || ! property_exists( $row, 'option_value' ) || ! is_string( $row->option_value ) ) {
					return $this->storage_error();
				}
				return $this->decode_snapshot( $row->option_value, $revision );
			} );
		} catch ( Throwable $error ) {
			return $this->storage_error();
		}
	}

	/**
	 * Read up to twenty distinct immutable snapshots with one prepared query.
	 *
	 * @return array|WP_Error
	 */
	public function read_many( array $revisions ): array|WP_Error {
		if ( ! array_is_list( $revisions ) || count( $revisions ) > 20 ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		$names = [];
		$map = [];
		foreach ( $revisions as $revision ) {
			if ( ! is_string( $revision ) || ! $this->valid_revision( $revision ) || array_key_exists( $revision, $map ) ) {
				return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
			}
			$map[ $revision ] = null;
			$names[] = $this->option_name( $revision );
		}
		if ( [] === $revisions ) {
			return [];
		}
		$database = $this->database();
		if ( null === $database ) {
			return $this->storage_error();
		}

		try {
			return $this->with_suppressed_errors( $database, function() use ( $database, $names, &$map ) {
				$this->clear_database_error( $database );
				$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
				$args = array_merge( [ $database->options ], $names );
				$query = $database->prepare(
					'SELECT option_name, option_value FROM %i WHERE option_name IN (' . $placeholders . ')',
					...$args
				);
				$rows = $database->get_results( $query );
				if ( $this->has_database_error( $database ) || ! is_array( $rows ) ) {
					return $this->storage_error();
				}
				$requested = array_fill_keys( $names, true );
				$seen = [];
				foreach ( $rows as $row ) {
					if ( ! is_object( $row ) || ! property_exists( $row, 'option_name' ) || ! is_string( $row->option_name ) || ! property_exists( $row, 'option_value' ) || ! is_string( $row->option_value ) || ! isset( $requested[ $row->option_name ] ) || isset( $seen[ $row->option_name ] ) ) {
						return $this->storage_error();
					}
					$seen[ $row->option_name ] = true;
					$revision = substr( $row->option_name, strlen( self::PREFIX ) );
					$snapshot = $this->decode_snapshot( $row->option_value, $revision );
					if ( is_wp_error( $snapshot ) ) {
						return $snapshot;
					}
					$map[ $revision ] = $snapshot;
				}
				return $map;
			} );
		} catch ( Throwable $error ) {
			return $this->storage_error();
		}
	}

	/**
	 * Create an immutable snapshot, or reuse an identical existing one.
	 *
	 * @return array|WP_Error
	 */
	public function create( array $composition, string $catalogue_revision, string $compiled_revision, int $administrator_id ): array|WP_Error {
		if ( ! $this->composition_is_valid( $composition ) || ! $this->valid_revision( $catalogue_revision ) || ! $this->valid_revision( $compiled_revision ) || $administrator_id <= 0 ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		$revision = $this->snapshot_revision( $composition, $catalogue_revision, $compiled_revision );
		if ( null === $revision ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}

		$existing = $this->read( $revision );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		if ( null !== $existing ) {
			return $this->same_identity( $existing, $composition, $catalogue_revision, $compiled_revision ) ? $existing : $this->storage_error();
		}

		$document = [
			'schema_version'    => 1,
			'revision'          => $revision,
			'composition'       => $composition,
			'catalogue_revision'=> $catalogue_revision,
			'compiled_revision' => $compiled_revision,
			'published_at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'published_by'      => $administrator_id,
		];
		$json = $this->encode_document( $document );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_DOCUMENT_BYTES ) {
			return $this->error( 'registration_configuration_invalid', 'Registration configuration is invalid.', 400 );
		}
		try {
			$value = function_exists( 'sanitize_option' ) ? sanitize_option( $this->option_name( $revision ), $json ) : $json;
		} catch ( Throwable $error ) {
			return $this->uncertain_error();
		}
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_DOCUMENT_BYTES || ! $this->same_decoded_document( $json, $value ) ) {
			return $this->storage_error();
		}

		$database = $this->database();
		if ( null === $database ) {
			return $this->storage_error();
		}
		$name = $this->option_name( $revision );
		try {
			return $this->with_suppressed_errors( $database, function() use ( $database, $name, $value, $revision, $composition, $catalogue_revision, $compiled_revision ) {
				$this->clear_database_error( $database );
				if ( function_exists( 'do_action' ) ) {
					try {
						do_action( 'add_option', $name, $value );
					} catch ( Throwable $error ) {
						return $this->uncertain_error();
					}
				}

				$this->clear_database_error( $database );
				$query = $database->prepare(
					"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
					$database->options,
					$name,
					$value
				);
				$inserted = $database->query( $query );
				if ( false === $inserted || 1 !== (int) $inserted || $this->has_database_error( $database ) ) {
					$winner = $this->read( $revision );
					if ( is_wp_error( $winner ) ) {
						return $winner;
					}
					if ( null !== $winner && $this->same_identity( $winner, $composition, $catalogue_revision, $compiled_revision ) ) {
					return $winner;
					}
					return $this->storage_error();
				}

				$this->invalidate_option_caches( $name );
				$created = $this->read( $revision );
				if ( is_wp_error( $created ) || null === $created || ! $this->same_identity( $created, $composition, $catalogue_revision, $compiled_revision ) || ! $this->same_document( $created, $value ) ) {
					return $this->uncertain_error();
				}

				if ( function_exists( 'do_action' ) ) {
					try {
						do_action( 'add_option_' . $name, $name, $value );
						do_action( 'added_option', $name, $value );
					} catch ( Throwable $error ) {
						return $this->uncertain_error();
					}
				}

				$verified = $this->read( $revision );
				if ( is_wp_error( $verified ) || null === $verified || ! $this->same_identity( $verified, $composition, $catalogue_revision, $compiled_revision ) || ! $this->same_document( $verified, $value ) ) {
					return $this->uncertain_error();
				}
				return $verified;
			} );
		} catch ( Throwable $error ) {
			return $this->uncertain_error();
		}
	}

	private function decode_snapshot( string $raw, string $expected_revision ): array|WP_Error {
		if ( strlen( $raw ) > self::MAX_DOCUMENT_BYTES ) {
			return $this->storage_error();
		}
		$decoded = json_decode( $raw );
		if ( JSON_ERROR_NONE !== json_last_error() || ! $decoded instanceof stdClass || ! $this->plain_json_value_is_valid( $decoded ) ) {
			return $this->storage_error();
		}
		$keys = array_keys( get_object_vars( $decoded ) );
		sort( $keys, SORT_STRING );
		if ( [ 'catalogue_revision', 'compiled_revision', 'composition', 'published_at', 'published_by', 'revision', 'schema_version' ] !== $keys || 1 !== ( $decoded->schema_version ?? null ) || ! is_string( $decoded->revision ?? null ) || ! hash_equals( $expected_revision, $decoded->revision ) || ! $this->valid_revision( $decoded->revision ) || ! is_string( $decoded->catalogue_revision ?? null ) || ! $this->valid_revision( $decoded->catalogue_revision ) || ! is_string( $decoded->compiled_revision ?? null ) || ! $this->valid_revision( $decoded->compiled_revision ) || ! is_int( $decoded->published_by ?? null ) || $decoded->published_by <= 0 || ! is_string( $decoded->published_at ?? null ) || ! $this->valid_timestamp( $decoded->published_at ) || ! $decoded->composition instanceof stdClass || ! $this->composition_json_is_valid( $decoded->composition ) ) {
			return $this->storage_error();
		}
		$composition = $this->json_to_php( $decoded->composition );
		if ( ! is_array( $composition ) || ! $this->composition_is_valid( $composition ) ) {
			return $this->storage_error();
		}
		$computed_revision = $this->snapshot_revision( $composition, $decoded->catalogue_revision, $decoded->compiled_revision );
		if ( null === $computed_revision || ! hash_equals( $expected_revision, $computed_revision ) ) {
			return $this->storage_error();
		}
		return [
			'schema_version'     => 1,
			'revision'           => $expected_revision,
			'composition'        => $composition,
			'catalogue_revision' => $decoded->catalogue_revision,
			'compiled_revision'  => $decoded->compiled_revision,
			'published_at'       => $decoded->published_at,
			'published_by'       => $decoded->published_by,
		];
	}

	private function composition_is_valid( array $composition ): bool {
		return $this->configuration_store->validate_composition( $composition );
	}

	private function composition_json_is_valid( stdClass $composition ): bool {
		return $this->configuration_store->validate_composition_json( $composition );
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

	private function snapshot_revision( array $composition, string $catalogue_revision, string $compiled_revision ): ?string {
		$identity = [
			'schema_version'    => 1,
			'composition'       => $composition,
			'catalogue_revision'=> $catalogue_revision,
			'compiled_revision' => $compiled_revision,
		];
		$identity = $this->canonicalize( $identity );
		if ( ! is_array( $identity ) || ! is_array( $identity['composition'] ?? null ) ) {
			return null;
		}
		$identity['composition'] = $this->composition_json_value( $identity['composition'] );
		if ( ! $identity['composition'] instanceof stdClass ) {
			return null;
		}
		$json = $this->encode_json_value( $identity );
		return is_string( $json ) ? hash( 'sha256', $json ) : null;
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

	private function encode_document( array $document ): ?string {
		$value = new stdClass();
		foreach ( $document as $key => $child ) {
			if ( 'composition' === $key ) {
				if ( ! is_array( $child ) ) {
					return null;
				}
				$child = $this->composition_json_value( $child );
				if ( ! $child instanceof stdClass ) {
					return null;
				}
			}
			$value->{(string) $key} = $child;
		}
		$json = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) ? $json : null;
	}

	private function encode_json_value( $value ): ?string {
		$json = json_encode( $this->array_to_json_value( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) ? $json : null;
	}

	private function array_to_json_value( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( array_is_list( $value ) ) {
			return array_map( [ $this, 'array_to_json_value' ], $value );
		}
		$object = new stdClass();
		foreach ( $value as $key => $child ) {
			$object->{(string) $key} = $this->array_to_json_value( $child );
		}
		return $object;
	}

	private function composition_json_value( array $composition ): ?stdClass {
		$value = $this->configuration_store->composition_json_value( $composition );
		return is_wp_error( $value ) ? null : $value;
	}

	private function json_to_php( $value ) {
		if ( $value instanceof stdClass ) {
			$output = [];
			foreach ( get_object_vars( $value ) as $key => $child ) {
				$output[ $key ] = $this->json_to_php( $child );
			}
			return $output;
		}
		if ( is_array( $value ) ) {
			return array_map( [ $this, 'json_to_php' ], $value );
		}
		return $value;
	}

	private function same_decoded_document( string $left, string $right ): bool {
		$left_value = json_decode( $left );
		if ( JSON_ERROR_NONE !== json_last_error() || ! $left_value instanceof stdClass ) {
			return false;
		}
		$right_value = json_decode( $right );
		if ( JSON_ERROR_NONE !== json_last_error() || ! $right_value instanceof stdClass ) {
			return false;
		}
		$left_canonical = $this->canonical_json_string( $left_value );
		$right_canonical = $this->canonical_json_string( $right_value );
		return is_string( $left_canonical ) && is_string( $right_canonical ) && hash_equals( $left_canonical, $right_canonical );
	}

	private function canonicalize_json( $value ) {
		if ( $value instanceof stdClass ) {
			$properties = get_object_vars( $value );
			ksort( $properties, SORT_STRING );
			$output = new stdClass();
			foreach ( $properties as $key => $child ) {
				$output->{(string) $key} = $this->canonicalize_json( $child );
			}
			return $output;
		}
		if ( is_array( $value ) ) {
			return array_map( [ $this, 'canonicalize_json' ], $value );
		}
		return $value;
	}

	private function same_document( array $snapshot, string $json ): bool {
		$decoded = json_decode( $json );
		if ( JSON_ERROR_NONE !== json_last_error() || ! $decoded instanceof stdClass ) {
			return false;
		}
		$expected_value = $this->array_to_json_value( $snapshot );
		if ( ! $expected_value instanceof stdClass || ! is_array( $snapshot['composition'] ?? null ) ) {
			return false;
		}
		$expected_value->composition = $this->composition_json_value( $snapshot['composition'] );
		if ( ! $expected_value->composition instanceof stdClass ) {
			return false;
		}
		$actual = $this->canonical_json_string( $decoded );
		$expected = $this->canonical_json_string( $expected_value );
		return is_string( $actual ) && is_string( $expected ) && hash_equals( $actual, $expected );
	}

	private function canonical_json_string( $value ): ?string {
		$json = json_encode( $this->canonicalize_json( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) ? $json : null;
	}

	private function same_identity( array $snapshot, array $composition, string $catalogue_revision, string $compiled_revision ): bool {
		return $this->canonicalize( $snapshot['composition'] ) === $this->canonicalize( $composition )
			&& $snapshot['catalogue_revision'] === $catalogue_revision
			&& $snapshot['compiled_revision'] === $compiled_revision;
	}

	private function valid_timestamp( string $timestamp ): bool {
		if ( 1 !== preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D', $timestamp ) ) {
			return false;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $timestamp, new DateTimeZone( 'UTC' ) );
		$errors = DateTimeImmutable::getLastErrors();
		return false !== $date && ( false === $errors || 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) && $date->format( 'Y-m-d\TH:i:s\Z' ) === $timestamp;
	}

	private function valid_revision( string $revision ): bool {
		return 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $revision );
	}

	private function option_name( string $revision ): string {
		return self::PREFIX . $revision;
	}

	private function database() {
		$database = $this->database;
		if ( null === $database ) {
			$database = $GLOBALS['wpdb'] ?? null;
		}
		if ( ! is_object( $database ) || ! isset( $database->options ) ) {
			return null;
		}
		foreach ( [ 'prepare', 'get_row', 'get_results', 'query', 'suppress_errors' ] as $method ) {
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

	private function invalidate_option_caches( string $name ): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	private function storage_error(): WP_Error {
		return $this->error( 'registration_storage_unavailable', 'Registration configuration is unavailable.', 503 );
	}

	private function uncertain_error(): WP_Error {
		return $this->error( 'registration_storage_uncertain', 'Registration configuration could not be verified after saving.', 503 );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
