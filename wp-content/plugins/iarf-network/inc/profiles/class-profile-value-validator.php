<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-link-values.php';
require_once __DIR__ . '/class-profile-value-errors.php';

/**
 * Validates a complete profile patch before any caller performs native writes.
 */
final class IARF_Profile_Value_Validator {
	private IARF_BuddyPress_Field_Adapter $adapter;
	private IARF_Profile_Choice_Policy $choice_policy;

	public function __construct( IARF_BuddyPress_Field_Adapter $adapter, ?IARF_Profile_Choice_Policy $choice_policy = null ) {
		$this->adapter = $adapter;
		$this->choice_policy = $choice_policy ?? new IARF_Profile_Choice_Policy();
	}

	/**
	 * Validate and normalize submitted values without performing writes.
	 *
	 * @return array|WP_Error
	 */
	public function validate_values( array $fields, array $values, string $context, array $required_keys = [], array $current_values = [] ): array|WP_Error {
		if ( ! array_is_list( $required_keys ) ) {
			return $this->error( 'profile_values_invalid', [ 'required_keys' => IARF_Profile_Value_Errors::FIELD_UNAVAILABLE ] );
		}

		$required = [];
		foreach ( $required_keys as $field_key ) {
			if ( ! is_string( $field_key ) || '' === $field_key ) {
				return $this->error( 'profile_values_invalid', [ 'required_keys' => IARF_Profile_Value_Errors::FIELD_UNAVAILABLE ] );
			}
			$required[ $field_key ] = true;
		}

		$errors = [];
		$patch = [];
		$valid_context = in_array( $context, [ 'registration', 'profile', 'admin' ], true );

		foreach ( $required as $field_key => $_unused ) {
			if ( ! array_key_exists( $field_key, $fields ) ) {
				$errors[ $field_key ] = IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
			}
		}

		foreach ( $values as $field_key => $input ) {
			if ( ! is_string( $field_key ) || ! array_key_exists( $field_key, $fields ) ) {
				$errors[ is_string( $field_key ) ? $field_key : 'fields' ] = IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
				continue;
			}

			$field = $fields[ $field_key ];
			if ( ! is_array( $field ) ) {
				$errors[ $field_key ] = IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
				continue;
			}
			$kind = $field['kind'] ?? null;
			if ( ! is_string( $kind ) || ! in_array( $kind, [ 'text', 'textarea', 'phone', 'url', 'number', 'date', 'single_choice', 'multi_choice' ], true ) ) {
				$errors[ $field_key ] = IARF_Profile_Value_Errors::FIELD_TYPE_UNSUPPORTED;
				continue;
			}
			$policy = $field['policy'] ?? null;
			if ( ! $valid_context || ! $this->field_is_editable( $policy, $context, $kind ) ) {
				$errors[ $field_key ] = IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
				continue;
			}

			$native_required = $field['native_required'] ?? false;
			if ( ! is_bool( $native_required ) ) {
				$errors[ $field_key ] = IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
				continue;
			}
			$is_required = $native_required || isset( $required[ $field_key ] );
			$normalized = $this->normalize_input( $kind, $input );
			if ( ! $normalized['ok'] ) {
				$errors[ $field_key ] = $normalized['error'];
				continue;
			}
			$value = $normalized['value'];
			if ( $is_required && $this->is_empty( $kind, $value ) ) {
				$errors[ $field_key ] = IARF_Profile_Value_Errors::FIELD_REQUIRED;
				continue;
			}
			$link_value = IARF_Profile_Link_Values::clean_field_value( $field, $value );
			if ( ! $link_value['ok'] ) {
				$errors[ $field_key ] = (string) $link_value['code'];
				continue;
			}
			$value = $link_value['value'];

			$validated = $this->adapter->validate_native( $field, $value, $is_required );
			if ( is_wp_error( $validated ) ) {
				$errors[ $field_key ] = $this->native_error_message( $validated, $kind );
				continue;
			}

			$filtered = $this->normalize_filtered_value( $kind, $validated );
			if ( ! $filtered['ok'] ) {
				$errors[ $field_key ] = $filtered['error'];
				continue;
			}
			$value = $filtered['value'];
			if ( $is_required && $this->is_empty( $kind, $value ) ) {
				$errors[ $field_key ] = IARF_Profile_Value_Errors::FIELD_REQUIRED;
				continue;
			}
			$link_value = IARF_Profile_Link_Values::clean_field_value( $field, $value );
			if ( ! $link_value['ok'] ) {
				$errors[ $field_key ] = (string) $link_value['code'];
				continue;
			}
			$value = $link_value['value'];
			$policy_result = $this->check_constraints( $kind, $value, $this->constraints_for( $kind, $policy['validation'], $context ) );
			if ( null !== $policy_result ) {
				$errors[ $field_key ] = $policy_result;
				continue;
			}
			$choice_field = $field;
			$choice_field['field_key'] = $field_key;
			$choice_error = $this->choice_policy->value_error( $choice_field, $value, $context, $current_values );
			if ( null !== $choice_error ) {
				$errors[ $field_key ] = $choice_error;
				continue;
			}

			$patch[ $field_key ] = $value;
		}

		foreach ( $required as $field_key => $_unused ) {
			if ( array_key_exists( $field_key, $errors ) || array_key_exists( $field_key, $values ) ) {
				continue;
			}
			$field = $fields[ $field_key ];
			if ( ! is_array( $field ) ) {
				$errors[ $field_key ] = IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
				continue;
			}
			$kind = $field['kind'] ?? null;
			$policy = $field['policy'] ?? null;
			if ( ! is_string( $kind ) || ! in_array( $kind, [ 'text', 'textarea', 'phone', 'url', 'number', 'date', 'single_choice', 'multi_choice' ], true ) || ! $valid_context || ! $this->field_is_editable( $policy, $context, $kind ) ) {
				$errors[ $field_key ] = IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
				continue;
			}
			$errors[ $field_key ] = IARF_Profile_Value_Errors::FIELD_REQUIRED;
		}

		if ( [] !== $errors ) {
			return $this->error( 'profile_values_invalid', $errors );
		}
		return $patch;
	}

	private function field_is_editable( $policy, string $context, string $kind ): bool {
		if ( ! is_array( $policy ) || true !== ( $policy['enabled'] ?? null ) || false !== ( $policy['archived'] ?? null ) || ! is_array( $policy['edit_contexts'] ?? null ) || ! array_is_list( $policy['edit_contexts'] ) || ! in_array( $context, $policy['edit_contexts'], true ) || ! is_array( $policy['validation'] ?? null ) ) {
			return false;
		}
		$retired_choices = array_key_exists( 'retired_choices', $policy ) ? $policy['retired_choices'] : [];
		if ( ! $this->retired_choices_are_valid( $retired_choices ) || ( [] !== $retired_choices && ! in_array( $kind, [ 'single_choice', 'multi_choice' ], true ) ) ) {
			return false;
		}
		$validation = $policy['validation'];
		$format = $validation['format'] ?? 'native';
		if ( ! is_string( $format ) || ! in_array( $format, [ 'native', 'email', 'url' ], true ) ) {
			return false;
		}
		$length_kinds = [ 'text', 'textarea', 'phone', 'url' ];
		foreach ( [ 'min_length', 'max_length' ] as $key ) {
			if ( array_key_exists( $key, $validation ) && ( ! is_int( $validation[ $key ] ) || $validation[ $key ] < 0 || ! in_array( $kind, $length_kinds, true ) ) ) {
				return false;
			}
		}
		foreach ( $policy['edit_contexts'] as $allowed_context ) {
			if ( ! is_string( $allowed_context ) || ! in_array( $allowed_context, [ 'registration', 'profile', 'admin' ], true ) ) {
				return false;
			}
		}
		foreach ( [ 'min_number', 'max_number' ] as $key ) {
			if ( array_key_exists( $key, $validation ) && ( ! ( is_int( $validation[ $key ] ) || is_float( $validation[ $key ] ) ) || ! is_finite( (float) $validation[ $key ] ) || 'number' !== $kind ) ) {
				return false;
			}
		}
		if ( isset( $validation['min_length'], $validation['max_length'] ) && $validation['min_length'] > $validation['max_length'] ) {
			return false;
		}
		if ( isset( $validation['min_number'], $validation['max_number'] ) && $validation['min_number'] > $validation['max_number'] ) {
			return false;
		}
		if ( 'email' === $format && 'text' !== $kind ) {
			return false;
		}
		if ( 'url' === $format && ! in_array( $kind, [ 'text', 'url' ], true ) ) {
			return false;
		}
		return true;
	}

	/** @return array{ok:bool,value:mixed,error:?string} */
	private function normalize_input( string $kind, $input ): array {
		if ( null === $input ) {
			return [ 'ok' => true, 'value' => 'multi_choice' === $kind ? [] : '', 'error' => null ];
		}
		if ( in_array( $kind, [ 'text', 'textarea', 'phone', 'url' ], true ) ) {
			if ( ! is_string( $input ) ) {
				return $this->invalid_value();
			}
			return [ 'ok' => true, 'value' => trim( $input ), 'error' => null ];
		}
		if ( 'number' === $kind ) {
			if ( ! is_string( $input ) && ! is_int( $input ) && ! is_float( $input ) ) {
				return $this->invalid_value();
			}
			$number = is_string( $input ) ? trim( $input ) : (string) $input;
			if ( '' === $number ) {
				return [ 'ok' => true, 'value' => '', 'error' => null ];
			}
			if ( ! is_numeric( $number ) || ! is_finite( (float) $number ) ) {
				return $this->invalid_value();
			}
			return [ 'ok' => true, 'value' => $number, 'error' => null ];
		}
		if ( 'date' === $kind ) {
			if ( ! is_string( $input ) ) {
				return $this->invalid_value();
			}
			if ( '' === $input ) {
				return [ 'ok' => true, 'value' => '', 'error' => null ];
			}
			$date = $this->normalize_date( $input );
			return null === $date ? [ 'ok' => false, 'value' => null, 'error' => IARF_Profile_Value_Errors::DATE_INVALID ] : [ 'ok' => true, 'value' => $date, 'error' => null ];
		}
		if ( 'single_choice' === $kind ) {
			if ( ! is_string( $input ) ) {
				return $this->invalid_value();
			}
			return [ 'ok' => true, 'value' => $input, 'error' => null ];
		}
		if ( 'multi_choice' === $kind ) {
			if ( ! is_array( $input ) || ! array_is_list( $input ) ) {
				return $this->invalid_value();
			}
			$values = [];
			foreach ( $input as $item ) {
				if ( ! is_string( $item ) ) {
					return $this->invalid_value();
				}
				if ( ! in_array( $item, $values, true ) ) {
					$values[] = $item;
				}
			}
			return [ 'ok' => true, 'value' => $values, 'error' => null ];
		}
		return [ 'ok' => false, 'value' => null, 'error' => IARF_Profile_Value_Errors::FIELD_TYPE_UNSUPPORTED ];
	}

	/** @return array{ok:bool,value:mixed,error:?string} */
	private function normalize_filtered_value( string $kind, $value ): array {
		if ( 'multi_choice' === $kind ) {
			if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
				return $this->invalid_value();
			}
			$values = [];
			foreach ( $value as $item ) {
				if ( ! is_string( $item ) ) {
					return $this->invalid_value();
				}
				if ( ! in_array( $item, $values, true ) ) {
					$values[] = $item;
				}
			}
			return [ 'ok' => true, 'value' => $values, 'error' => null ];
		}
		if ( 'number' === $kind ) {
			if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
				return $this->invalid_value();
			}
			$number = is_string( $value ) ? trim( $value ) : (string) $value;
			if ( '' === $number ) {
				return [ 'ok' => true, 'value' => '', 'error' => null ];
			}
			if ( ! is_numeric( $number ) || ! is_finite( (float) $number ) ) {
				return $this->invalid_value();
			}
			return [ 'ok' => true, 'value' => $number, 'error' => null ];
		}
		if ( ! is_string( $value ) ) {
			return $this->invalid_value();
		}
		if ( in_array( $kind, [ 'text', 'textarea', 'phone', 'url' ], true ) ) {
			$value = trim( $value );
		}
		if ( 'date' === $kind ) {
			if ( '' === $value ) {
				return [ 'ok' => true, 'value' => '', 'error' => null ];
			}
			$date = $this->normalize_date( $value );
			return null === $date ? [ 'ok' => false, 'value' => null, 'error' => IARF_Profile_Value_Errors::DATE_INVALID ] : [ 'ok' => true, 'value' => $date, 'error' => null ];
		}
		return [ 'ok' => true, 'value' => $value, 'error' => null ];
	}

	private function normalize_date( string $date ): ?string {
		if ( preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})(?: 00:00:00)?\z/D', $date, $matches ) !== 1 ) {
			return null;
		}
		$year = (int) $matches[1];
		$month = (int) $matches[2];
		$day = (int) $matches[3];
		if ( $year < 1 || $year > 9999 || ! checkdate( $month, $day, $year ) ) {
			return null;
		}
		return sprintf( '%04d-%02d-%02d 00:00:00', $year, $month, $day );
	}

	private function is_empty( string $kind, $value ): bool {
		if ( 'multi_choice' === $kind ) {
			return [] === $value;
		}
		return is_string( $value ) && '' === trim( $value );
	}

	/**
	 * A sign-up has a length limit even where its form sets none: 500 characters for a line, 5,000 for a paragraph.
	 * Members editing an answer that is already stored keep the limits their form sets.
	 */
	private function constraints_for( string $kind, array $validation, string $context ): array {
		if ( 'registration' === $context && ! isset( $validation['max_length'] ) && in_array( $kind, [ 'text', 'textarea', 'phone', 'url' ], true ) ) {
			$validation['max_length'] = 'textarea' === $kind ? 5000 : 500;
		}
		return $validation;
	}

	private function check_constraints( string $kind, $value, array $validation ): ?string {
		if ( $this->is_empty( $kind, $value ) ) {
			return null;
		}
		if ( in_array( $kind, [ 'text', 'textarea', 'phone', 'url' ], true ) ) {
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
			if ( isset( $validation['min_length'] ) && $length < $validation['min_length'] ) {
				return IARF_Profile_Value_Errors::CONSTRAINT_INVALID;
			}
			if ( isset( $validation['max_length'] ) && $length > $validation['max_length'] ) {
				return IARF_Profile_Value_Errors::CONSTRAINT_INVALID;
			}
		}
		if ( 'number' === $kind ) {
			$number = (float) $value;
			if ( isset( $validation['min_number'] ) && $number < $validation['min_number'] ) {
				return IARF_Profile_Value_Errors::CONSTRAINT_INVALID;
			}
			if ( isset( $validation['max_number'] ) && $number > $validation['max_number'] ) {
				return IARF_Profile_Value_Errors::CONSTRAINT_INVALID;
			}
		}
		$format = $validation['format'] ?? 'native';
		if ( 'email' === $format && ( ! function_exists( 'is_email' ) || ! is_email( $value ) ) ) {
			return IARF_Profile_Value_Errors::EMAIL_INVALID;
		}
		if ( ( 'url' === $format || 'url' === $kind ) && ! $this->is_http_url( $value ) ) {
			return IARF_Profile_Value_Errors::VALUE_INVALID;
		}
		return null;
	}

	private function is_http_url( string $value ): bool {
		try {
			$scheme = parse_url( $value, PHP_URL_SCHEME );
			$host = parse_url( $value, PHP_URL_HOST );
		} catch ( Throwable $error ) {
			return false;
		}
		return is_string( $scheme )
			&& in_array( strtolower( $scheme ), [ 'http', 'https' ], true )
			&& is_string( $host )
			&& '' !== $host
			&& false !== filter_var( $value, FILTER_VALIDATE_URL );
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

	private function native_error_message( WP_Error $error, string $kind ): string {
		$code = $error->get_error_code();
		if ( 'profile_native_required' === $code ) {
			return IARF_Profile_Value_Errors::FIELD_REQUIRED;
		}
		if ( 'profile_field_type_unsupported' === $code ) {
			return IARF_Profile_Value_Errors::FIELD_TYPE_UNSUPPORTED;
		}
		if ( in_array( $kind, [ 'single_choice', 'multi_choice' ], true ) && 'profile_native_validation_failed' === $code ) {
			return IARF_Profile_Value_Errors::OPTION_INVALID;
		}
		if ( str_contains( $code, 'unavailable' ) ) {
			return IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
		}
		return IARF_Profile_Value_Errors::VALUE_INVALID;
	}

	/** @return array{ok:false,value:null,error:string} */
	private function invalid_value(): array {
		return [ 'ok' => false, 'value' => null, 'error' => IARF_Profile_Value_Errors::VALUE_INVALID ];
	}

	private function error( string $code, array $field_errors ): WP_Error {
		return new WP_Error( $code, __( 'One or more profile values are invalid.', 'iarf-network' ), IARF_Profile_Value_Errors::data( $field_errors ) );
	}
}
