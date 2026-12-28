<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-visibility-writer.php';

/**
 * Applies an admitted profile-value patch through the native field adapter.
 */
final class IARF_Profile_Value_Service {
	private const MAX_DECIMAL_EXPONENT = 1000000;

	private IARF_Profile_Field_Catalogue $catalogue;
	private IARF_BuddyPress_Field_Adapter $adapter;
	private IARF_Profile_Value_Validator $validator;

	public function __construct( IARF_Profile_Field_Catalogue $catalogue, IARF_BuddyPress_Field_Adapter $adapter, IARF_Profile_Value_Validator $validator ) {
		$this->catalogue = $catalogue;
		$this->adapter = $adapter;
		$this->validator = $validator;
	}

	/**
	 * Update a complete submitted patch for an explicitly selected owner.
	 *
	 * @return array|WP_Error
	 */
	public function update_values( int $owner_id, array $submitted, ?string $catalogue_revision = null, ?string $native_signature = null, ?array $visibility = null ): array|WP_Error {
		$actor_id = $this->current_actor_id();
		if ( $actor_id <= 0 ) {
			return $this->error( 'rest_not_logged_in', __( 'You are not currently logged in.', 'iarf-network' ), 401 );
		}
		if ( $owner_id <= 0 ) {
			return $this->owner_unavailable();
		}

		if ( ! function_exists( 'iarf_rest_require_approved_user' ) ) {
			return $this->unavailable();
		}
		try {
			$approval = iarf_rest_require_approved_user();
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
		if ( is_wp_error( $approval ) ) {
			return $approval;
		}
		if ( true !== $approval ) {
			return $this->forbidden();
		}

		if ( null !== $visibility && $actor_id !== $owner_id ) {
			return $this->error( 'profile_visibility_owner_only', __( 'Only the profile owner can change profile field visibility.', 'iarf-network' ), 403 );
		}
		$is_moderator = $this->has_capability( 'bp_moderate' ) || $this->has_capability( 'manage_options' );
		if ( $actor_id !== $owner_id && ! $is_moderator ) {
			return $this->forbidden();
		}
		$context = $is_moderator ? 'admin' : 'profile';

		if ( ( 0 === count( $submitted ) && null === $visibility ) || count( $submitted ) > 128 || ( null !== $visibility && count( $visibility ) > 128 ) || ! $this->valid_revision_pair( $catalogue_revision, $native_signature ) ) {
			return $this->invalid_fields();
		}

		if ( ! function_exists( 'get_userdata' ) ) {
			return $this->owner_unavailable();
		}
		try {
			$owner = get_userdata( $owner_id );
		} catch ( Throwable $error ) {
			$owner = false;
		}
		if ( ! $owner ) {
			return $this->owner_unavailable();
		}

		$snapshot = $this->take_snapshot();
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		if ( null !== $catalogue_revision && ( $catalogue_revision !== $snapshot['catalogue_revision'] || $native_signature !== $snapshot['native_signature'] ) ) {
			return $this->conflict();
		}

		$mapped = $this->map_patch( $snapshot['fields'], $submitted );
		if ( is_wp_error( $mapped ) ) {
			return $mapped;
		}

		$levels = null;
		$visibility_writer = new IARF_Profile_Visibility_Writer();
		if ( null !== $visibility ) {
			$mapped_visibility = $this->map_patch( $snapshot['fields'], $visibility, true );
			if ( is_wp_error( $mapped_visibility ) ) {
				return $mapped_visibility;
			}
			$levels = $visibility_writer->prepare( $owner_id, $mapped_visibility );
			if ( is_wp_error( $levels ) ) {
				return $levels;
			}
		}

		// Confirm editability for the entire patch before any private value read.
		foreach ( $mapped as $entry ) {
			try {
				$allowed = $this->catalogue->allows_edit( $entry['field'], $context, $owner_id );
			} catch ( Throwable $error ) {
				return $this->unavailable();
			}
			if ( true !== $allowed ) {
				return $this->invalid_fields();
			}
		}

		$current_values = [];
		foreach ( $mapped as $field_key => $entry ) {
			try {
				$current = $this->adapter->read_value( $entry['field_id'], $owner_id );
			} catch ( Throwable $error ) {
				return $this->unavailable();
			}
			if ( is_wp_error( $current ) ) {
				return $this->unavailable();
			}
			$current_values[ $field_key ] = $current;
		}

		$values = [];
		foreach ( $mapped as $field_key => $entry ) {
			$values[ $field_key ] = $entry['input'];
		}
		try {
			$validated = $this->validator->validate_values( $snapshot['fields'], $values, $context, [], $current_values );
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$after_validation = $this->take_snapshot();
		if ( is_wp_error( $after_validation ) ) {
			return $after_validation;
		}
		if ( $snapshot['catalogue_revision'] !== $after_validation['catalogue_revision'] || $snapshot['native_signature'] !== $after_validation['native_signature'] ) {
			return $this->conflict();
		}

		return $this->store_validated_patch( $mapped, $validated, $current_values, $owner_id, $levels, $visibility_writer );
	}

	private function current_actor_id(): int {
		if ( ! function_exists( 'get_current_user_id' ) ) {
			return 0;
		}
		try {
			$actor_id = get_current_user_id();
		} catch ( Throwable $error ) {
			return 0;
		}
		return $actor_id;
	}

	private function has_capability( string $capability ): bool {
		if ( ! function_exists( 'current_user_can' ) ) {
			return false;
		}
		try {
			return true === current_user_can( $capability );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	private function valid_revision_pair( ?string $catalogue_revision, ?string $native_signature ): bool {
		if ( null === $catalogue_revision && null === $native_signature ) {
			return true;
		}
		return null !== $catalogue_revision
			&& null !== $native_signature
			&& 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $catalogue_revision )
			&& 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $native_signature );
	}

	/**
	 * @return array|WP_Error
	 */
	private function take_snapshot(): array|WP_Error {
		try {
			$snapshot = $this->catalogue->snapshot();
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
		if ( is_wp_error( $snapshot ) ) {
			return $this->unavailable();
		}
		if ( ! is_array( $snapshot['fields'] ?? null ) || ! is_string( $snapshot['catalogue_revision'] ?? null ) || ! is_string( $snapshot['native_signature'] ?? null ) ) {
			return $this->unavailable();
		}
		return $snapshot;
	}

	/**
	 * Resolve caller keys to one stable catalogue key and native root ID.
	 *
	 * @return array|WP_Error
	 */
	private function map_patch( array $fields, array $submitted, bool $report_keys = false ): array|WP_Error {
		$key_by_id = [];
		foreach ( $fields as $field_key => $field ) {
			if ( ! is_string( $field_key ) || ! is_array( $field ) ) {
				return $this->unavailable();
			}
			$source = $field['source'] ?? null;
			$field_id = is_array( $source ) ? ( $source['field_id'] ?? null ) : null;
			if ( ! is_array( $source ) || 'buddypress' !== ( $source['provider'] ?? null ) || ! is_int( $field_id ) || $field_id <= 0 || array_key_exists( $field_id, $key_by_id ) ) {
				return $this->unavailable();
			}
			$key_by_id[ $field_id ] = $field_key;
		}

		$mapped = [];
		$seen = [];
		$errors = [];
		foreach ( $submitted as $caller_key => $input ) {
			$field_key = null;
			$field_id = null;
			if ( is_int( $caller_key ) ) {
				if ( $caller_key > 0 && array_key_exists( $caller_key, $key_by_id ) ) {
					$field_id = $caller_key;
					$field_key = $key_by_id[ $field_id ];
				}
			} elseif ( is_string( $caller_key ) ) {
				if ( array_key_exists( $caller_key, $fields ) ) {
					$field_key = $caller_key;
					$field_id = $this->field_id_for_key( $fields[ $field_key ] );
				} elseif ( is_numeric( $caller_key ) || ctype_digit( $caller_key ) ) {
					$numeric_id = filter_var( $caller_key, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
					if ( false !== $numeric_id && (string) $numeric_id === $caller_key && array_key_exists( $numeric_id, $key_by_id ) ) {
						$field_id = $numeric_id;
						$field_key = $key_by_id[ $field_id ];
					}
				}
			}
			if ( null === $field_key || null === $field_id || ! array_key_exists( $field_key, $fields ) || isset( $seen[ $field_id ] ) ) {
				if ( ! $report_keys ) {
					return $this->invalid_fields();
				}
				$error_key = (string) $caller_key;
				$errors[ '' === $error_key ? 'fields' : $error_key ] = IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
				continue;
			}
			$seen[ $field_id ] = true;
			$mapped[ $field_key ] = [ 'field' => $fields[ $field_key ], 'field_id' => $field_id, 'input' => $input ];
		}
		if ( [] !== $errors ) {
			return new WP_Error(
				'profile_values_invalid',
				__( 'One or more profile values are invalid.', 'iarf-network' ),
				IARF_Profile_Value_Errors::data( $errors )
			);
		}
		return $mapped;
	}

	private function field_id_for_key( array $field ): ?int {
		$source = $field['source'] ?? null;
		$field_id = is_array( $source ) ? ( $source['field_id'] ?? null ) : null;
		return is_array( $source ) && 'buddypress' === ( $source['provider'] ?? null ) && is_int( $field_id ) && $field_id > 0 ? $field_id : null;
	}

	/**
	 * @param array<string, array{field_id:int, level:string}>|null $levels Null when the patch says nothing about visibility.
	 * @return array<string,mixed>|WP_Error
	 */
	private function store_validated_patch( array $mapped, array $validated, array $current_values, int $owner_id, ?array $levels, IARF_Profile_Visibility_Writer $visibility_writer ): array|WP_Error {
		$result = [
			'success'    => true,
			'status'     => 'saved',
			'persisted'  => [],
			'failed'     => [],
			'pending'    => array_keys( $mapped ),
			'skipped'    => [],
			'recoverable' => false,
			'updated'    => [],
			'errors'     => [],
		];
		$write_values = function() use ( $mapped, $validated, $current_values, $owner_id, &$result ): bool|WP_Error {
			foreach ( $mapped as $field_key => $entry ) {
				if ( ! array_key_exists( $field_key, $validated ) ) {
					return $this->unavailable();
				}
				array_shift( $result['pending'] );
				$stored = $this->write_value_entry( $field_key, $entry, $current_values[ $field_key ], $validated[ $field_key ], $owner_id, $result );
				if ( true !== $stored ) {
					return $stored;
				}
			}
			return true;
		};
		$stored = null === $levels ? $write_values() : $visibility_writer->store_around( $owner_id, $levels, $result, $write_values );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		foreach ( $result['pending'] as $pending_key ) {
			$result['errors'][] = $mapped[ $pending_key ]['field_id'];
		}
		return $result;
	}

	/** @return bool|WP_Error */
	private function write_value_entry( string $field_key, array $entry, $current, $requested, int $owner_id, array &$result ): bool|WP_Error {
		$kind = $entry['field']['kind'] ?? null;
		if ( ! is_string( $kind ) ) {
			return $this->unavailable();
		}
		if ( self::stored_value_matches( $kind, $current, $requested ) ) {
			$result['persisted'][] = $field_key;
			$result['skipped'][] = $field_key;
			$result['updated'][] = $entry['field_id'];
			return true;
		}

		try {
			$write_result = $this->adapter->write_value( $entry['field_id'], $owner_id, $requested, true === ( $entry['field']['native_required'] ?? false ) );
		} catch ( Throwable $error ) {
			$write_result = false;
		}
		$setter_failed = true !== $write_result;
		try {
			$readback = $this->adapter->read_value( $entry['field_id'], $owner_id );
		} catch ( Throwable $error ) {
			$readback = false;
		}
		$readback_matches = ! is_wp_error( $readback ) && false !== $readback && self::stored_value_matches( $kind, $readback, $requested );
		if ( $readback_matches ) {
			$result['persisted'][] = $field_key;
			$result['updated'][] = $entry['field_id'];
		}
		if ( $setter_failed || ! $readback_matches ) {
			$result['success'] = false;
			$result['status'] = 'partial_failure';
			$result['recoverable'] = true;
			$result['failed'][] = $field_key;
			$result['errors'][] = $entry['field_id'];
			return false;
		}
		return true;
	}

	public static function stored_value_matches( string $kind, $current, $requested ): bool {
		if ( is_string( $current ) && is_string( $requested ) && $current === $requested ) {
			return true;
		}
		if ( 'number' === $kind ) {
			$current_number = self::canonical_number( $current );
			$requested_number = self::canonical_number( $requested );
			return null !== $current_number && null !== $requested_number && $current_number === $requested_number;
		}
		if ( 'date' === $kind ) {
			$current_date = self::canonical_date( $current );
			$requested_date = self::canonical_date( $requested );
			return null !== $current_date && null !== $requested_date && $current_date === $requested_date;
		}
		if ( 'multi_choice' === $kind ) {
			$current_choices = self::choice_set( $current );
			$requested_choices = self::choice_set( $requested );
			return null !== $current_choices && null !== $requested_choices && $current_choices === $requested_choices;
		}
		return is_string( $current ) && is_string( $requested ) && $current === $requested;
	}

	private static function canonical_number( $value ): ?string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}
		$number = is_string( $value ) ? trim( $value ) : (string) $value;
		if ( '' === $number || ! is_numeric( $number ) || ! is_finite( (float) $number ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/\A([+-]?)(?:([0-9]+)(?:\.([0-9]*))?|\.([0-9]+))(?:[eE]([+-]?[0-9]+))?\z/D', $number, $matches ) ) {
			return null;
		}

		$integer = $matches[2] ?? '';
		$fraction = '' !== $integer ? ( $matches[3] ?? '' ) : ( $matches[4] ?? '' );
		$exponent = self::bounded_exponent( $matches[5] ?? '0' );
		if ( null === $exponent ) {
			return null;
		}

		$coefficient = ltrim( $integer . $fraction, '0' );
		if ( '' === $coefficient ) {
			return '0';
		}

		$coefficient_without_trailing_zeros = rtrim( $coefficient, '0' );
		$trailing_zeros = strlen( $coefficient ) - strlen( $coefficient_without_trailing_zeros );
		$adjusted_exponent = $exponent - strlen( $fraction );
		$adjusted_exponent += $trailing_zeros;
		if ( abs( $adjusted_exponent ) > self::MAX_DECIMAL_EXPONENT ) {
			return null;
		}

		$sign = '-' === $matches[1] ? '-' : '';
		return $sign . $coefficient_without_trailing_zeros . 'e' . (string) $adjusted_exponent;
	}

	private static function bounded_exponent( string $exponent ): ?int {
		$sign = '';
		if ( str_starts_with( $exponent, '-' ) || str_starts_with( $exponent, '+' ) ) {
			$sign = $exponent[0];
			$exponent = substr( $exponent, 1 );
		}
		$digits = ltrim( $exponent, '0' );
		if ( '' === $digits ) {
			return 0;
		}
		$maximum = (string) self::MAX_DECIMAL_EXPONENT;
		if ( strlen( $digits ) > strlen( $maximum ) || ( strlen( $digits ) === strlen( $maximum ) && strcmp( $digits, $maximum ) > 0 ) ) {
			return null;
		}
		$magnitude = (int) $digits;
		return '-' === $sign ? -$magnitude : $magnitude;
	}

	private static function canonical_date( $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})(?: 00:00:00)?\z/D', $value, $matches ) ) {
			return null;
		}
		$year = (int) $matches[1];
		$month = (int) $matches[2];
		$day = (int) $matches[3];
		if ( $year < 1 || $year > 9999 || ! checkdate( $month, $day, $year ) ) {
			return null;
		}
		return sprintf( '%04d-%02d-%02d', $year, $month, $day );
	}

	private static function choice_set( $value ): ?array {
		if ( '' === $value ) {
			return [];
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return null;
		}
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) ) {
				return null;
			}
		}
		$unique = array_values( array_unique( $value, SORT_STRING ) );
		sort( $unique, SORT_STRING );
		return $unique;
	}

	private function owner_unavailable(): WP_Error {
		return $this->error( 'profile_owner_unavailable', __( 'The profile owner is unavailable.', 'iarf-network' ), 404 );
	}

	private function forbidden(): WP_Error {
		return $this->error( 'rest_forbidden', __( 'You are not allowed to update this profile.', 'iarf-network' ), 403 );
	}

	private function conflict(): WP_Error {
		return $this->error( 'profile_values_conflict', __( 'Profile fields changed. Reload the profile before saving.', 'iarf-network' ), 409 );
	}

	private function invalid_fields(): WP_Error {
		return new WP_Error(
			'profile_values_invalid',
			__( 'One or more profile values are invalid.', 'iarf-network' ),
			IARF_Profile_Value_Errors::data( [ 'fields' => IARF_Profile_Value_Errors::FIELD_UNAVAILABLE ] )
		);
	}

	private function unavailable(): WP_Error {
		return $this->error( 'profile_values_unavailable', __( 'Profile values are unavailable. Please try again.', 'iarf-network' ), 503 );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
