<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/identity/class-password-policy.php';

/** Validates answer maps against an already compiled registration form. */
final class IARF_Registration_Answer_Validator {
	// Each refusal has a stable code; the sentence beside it is the server's, and the app shows its own sentence for the code.
	private const INVALID_ANSWER = 'registration_answer_invalid';
	private const ANSWERS_INVALID = 'registration_answers_invalid';
	private const FIELD_REQUIRED = 'registration_field_required';
	private const CONSENT_REQUIRED = 'registration_consent_required';
	private const FIELD_UNAVAILABLE = 'registration_field_unavailable';
	private const CHOOSE_OPTION = 'registration_choose_option';
	private const USERNAME_CHARACTERS = 'registration_username_characters';
	private const USERNAME_LENGTH = 'registration_username_length';
	private const USERNAME_SHORT = 'registration_username_short';
	private const USERNAME_DIGITS = 'registration_username_digits';
	private const USERNAME_RESERVED = 'registration_username_reserved';
	/** Names a new account may not take. A site can change the list with the iarf_registration_reserved_usernames filter. */
	private const RESERVED_USERNAMES = [ 'admin', 'administrator', 'moderator', 'support', 'staff', 'root', 'system', 'webmaster', 'postmaster', 'hostmaster', 'abuse', 'noreply', 'info', 'security', 'owner' ];
	private const EMAIL_INVALID = 'registration_email_invalid';
	private const PASSWORD_SHORT = 'registration_password_short';
	private const PASSWORD_COMMON = 'registration_password_common';
	private const PASSWORD_INVALID = 'registration_password_invalid';
	private const PASSWORD_MISMATCH = 'registration_password_mismatch';
	private const AVAILABLE_CODE = 'registration_values_unavailable';
	private const INVALID_CODE = 'registration_values_invalid';
	/** Sentences the form compiler and rule engine give an item, each with the code it is known by. */
	private const SAFE_SELECTION_MESSAGES = [
		'Choose a configured option.' => self::CHOOSE_OPTION,
		'Enter a valid calendar date.' => self::INVALID_ANSWER,
		'Enter a valid email address.' => self::EMAIL_INVALID,
		'Enter a valid value for this field.' => self::INVALID_ANSWER,
		'This field is required.' => self::FIELD_REQUIRED,
		'This field is unavailable.' => self::FIELD_UNAVAILABLE,
		'This field type is not supported for editing.' => self::INVALID_ANSWER,
		'This value does not meet the field constraints.' => self::INVALID_ANSWER,
	];
	/** Profile value codes the validator passes on, each with the code it is known by. */
	private const SAFE_PROFILE_CODES = [
		IARF_Profile_Value_Errors::OPTION_INVALID => self::CHOOSE_OPTION,
		IARF_Profile_Value_Errors::DATE_INVALID => self::INVALID_ANSWER,
		IARF_Profile_Value_Errors::EMAIL_INVALID => self::EMAIL_INVALID,
		IARF_Profile_Value_Errors::VALUE_INVALID => self::INVALID_ANSWER,
		IARF_Profile_Value_Errors::FIELD_REQUIRED => self::FIELD_REQUIRED,
		IARF_Profile_Value_Errors::FIELD_UNAVAILABLE => self::FIELD_UNAVAILABLE,
		IARF_Profile_Value_Errors::FIELD_TYPE_UNSUPPORTED => self::INVALID_ANSWER,
		IARF_Profile_Value_Errors::CONSTRAINT_INVALID => self::INVALID_ANSWER,
	];

	public function __construct(
		private IARF_Registration_Form_Compiler $compiler,
		private IARF_Profile_Value_Validator $profile_value_validator
	) {}

	/**
	 * Normalize answer values for an active compiled schema and matching catalogue.
	 *
	 * @return array|WP_Error
	 */
	public function validate( array $schema, array $catalogue, array $answers ): array|WP_Error {
		try {
			$initial_evaluation = $this->compiler->evaluate( $schema, [] );
		} catch ( Throwable $error ) {
			return $this->unavailable_error();
		}
		if ( is_wp_error( $initial_evaluation ) ) {
			return $this->unavailable_error();
		}

		$schema_revision = $schema['catalogue_revision'] ?? null;
		$catalogue_revision = $catalogue['catalogue_revision'] ?? null;
		$catalogue_fields = $catalogue['fields'] ?? null;
		if ( ! is_string( $schema_revision ) || '' === $schema_revision
			|| ! is_string( $catalogue_revision ) || '' === $catalogue_revision
			|| $schema_revision !== $catalogue_revision
			|| ! is_array( $catalogue_fields )
		) {
			return $this->unavailable_error();
		}

		$items = [];
		$profile_item_ids = [];
		$control_item_ids = [];
		$consent_item_ids = [];
		$account_item_ids = [];
		foreach ( $schema['sections'] as $section ) {
			foreach ( $section['items'] as $item ) {
				$item_id = $item['id'];
				$items[ $item_id ] = $item;
				if ( 'profile' === $item['kind'] ) {
					$field = $catalogue_fields[ $item['key'] ] ?? null;
					if ( ! is_array( $field )
						|| ( $field['field_key'] ?? null ) !== $item['key']
						|| ( $field['kind'] ?? null ) !== $item['value_kind']
					) {
						return $this->unavailable_error();
					}
					$profile_item_ids[ $item['key'] ] = $item_id;
				} elseif ( 'control' === $item['kind'] ) {
					$control_item_ids[ $item['key'] ] = $item_id;
				} elseif ( 'consent' === $item['kind'] ) {
					$consent_item_ids[ $item['key'] ] = $item_id;
				} elseif ( 'account' === $item['kind'] ) {
					$account_item_ids[ $item['key'] ] = $item_id;
				}
			}
		}

		if ( count( $answers ) > 128 ) {
			return $this->invalid_error( [ 'answers' => self::fault( self::ANSWERS_INVALID ) ] );
		}
		if ( ! function_exists( 'validate_username' ) || ! function_exists( 'sanitize_user' )
			|| ! function_exists( 'is_email' ) || ! function_exists( 'sanitize_email' )
		) {
			return $this->unavailable_error();
		}

		$errors = [];
		$submitted = [];
		foreach ( $answers as $item_id => $value ) {
			if ( ! is_string( $item_id ) || ! isset( $items[ $item_id ] ) ) {
				$errors['answers'] = self::fault( self::ANSWERS_INVALID );
				continue;
			}
			$submitted[ $item_id ] = $value;
		}

		$account_values = [];
		$account_answers = [];
		$profile_inputs = [];
		$control_values = [];
		$consents = array_fill_keys( array_keys( $consent_item_ids ), false );
		$answer_values = [];
		foreach ( $submitted as $item_id => $value ) {
			$item = $items[ $item_id ];
			if ( ! $this->answer_shape_is_valid( $item, $value ) ) {
				$errors[ $item_id ] = self::fault( self::INVALID_ANSWER );
				continue;
			}

			if ( 'account' === $item['kind'] ) {
				$normalized = $this->normalize_account_value( $item['key'], $value );
				if ( ! $normalized['ok'] ) {
					$errors[ $item_id ] = self::fault( $normalized['code'] ?? self::INVALID_ANSWER );
					continue;
				}
				$account_values[ $item['key'] ] = $normalized['value'];
				$account_answers[ $item_id ] = $normalized['value'];
				$answer_values[ $item_id ] = $normalized['value'];
				continue;
			}

			if ( 'profile' === $item['kind'] ) {
				$profile_inputs[ $item['key'] ] = $value;
				continue;
			}

			if ( 'control' === $item['kind'] ) {
				$normalized = $this->normalize_control_value( $item['value_kind'], $value );
				if ( ! $normalized['ok'] ) {
					$errors[ $item_id ] = self::fault( self::INVALID_ANSWER );
					continue;
				}
				if ( ! $this->choice_is_allowed( $item, $normalized['value'] ) ) {
					$errors[ $item_id ] = self::fault( self::CHOOSE_OPTION );
					continue;
				}
				$control_values[ $item['key'] ] = $normalized['value'];
				$answer_values[ $item_id ] = $normalized['value'];
				continue;
			}

			if ( 'consent' === $item['kind'] ) {
				$consents[ $item['key'] ] = $value;
				$answer_values[ $item_id ] = $value;
			}
		}

		foreach ( $account_item_ids as $account_key => $item_id ) {
			if ( ! array_key_exists( $item_id, $submitted ) ) {
				$errors[ $item_id ] = self::fault( self::FIELD_REQUIRED );
				continue;
			}
			if ( isset( $errors[ $item_id ] ) ) {
				continue;
			}
			$value = $account_values[ $account_key ] ?? null;
			if ( is_string( $value ) && '' === trim( $value ) ) {
				$errors[ $item_id ] = self::fault( self::FIELD_REQUIRED );
			}
		}
		if ( isset( $account_values['password'], $account_values['confirm_password'] )
			&& $account_values['password'] !== $account_values['confirm_password']
			&& isset( $account_item_ids['confirm_password'] )
		) {
			$errors[ $account_item_ids['confirm_password'] ] = self::fault( self::PASSWORD_MISMATCH );
		}
		try {
			$normalized_profiles = $this->profile_value_validator->validate_values( $catalogue_fields, $profile_inputs, 'registration' );
		} catch ( Throwable $error ) {
			return $this->unavailable_error();
		}
		if ( is_wp_error( $normalized_profiles ) ) {
			if ( 'profile_values_invalid' !== $normalized_profiles->get_error_code()
				|| ! $this->append_profile_errors( $normalized_profiles, $profile_item_ids, $errors )
			) {
				return $this->unavailable_error();
			}
			$normalized_profiles = [];
		}
		if ( ! $this->profile_patch_is_valid( $normalized_profiles, $profile_item_ids ) ) {
			return $this->unavailable_error();
		}
		foreach ( $normalized_profiles as $field_key => $value ) {
			$item_id = $profile_item_ids[ $field_key ];
			$item = $items[ $item_id ];
			if ( ! $this->choice_is_allowed( $item, $value ) ) {
				$errors[ $item_id ] = self::fault( self::CHOOSE_OPTION );
				continue;
			}
			$answer_values[ $item_id ] = $value;
		}
		// What the form shows and requires follows from the profile and control answers, so it is judged only
		// when all of those could be read. A problem with an account field is reported beside what it finds.
		if ( [] !== array_diff_key( $errors, array_flip( $account_item_ids ) ) ) {
			return $this->invalid_error( $errors );
		}

		foreach ( $consent_item_ids as $item_id ) {
			if ( ! array_key_exists( $item_id, $answer_values ) ) {
				$answer_values[ $item_id ] = false;
			}
		}
		try {
			$evaluation = $this->compiler->evaluate( $schema, $answer_values );
		} catch ( Throwable $error ) {
			return $this->unavailable_error();
		}
		if ( is_wp_error( $evaluation ) ) {
			return $this->invalid_error( [ 'answers' => self::fault( self::ANSWERS_INVALID ) ] );
		}

		$visible = array_fill_keys( $evaluation['visible_item_ids'], true );
		foreach ( $submitted as $item_id => $_value ) {
			if ( ! isset( $visible[ $item_id ] ) ) {
				$errors[ $item_id ] = self::fault( self::FIELD_UNAVAILABLE );
			}
		}
		$selection_errors = $evaluation['selection_errors'] ?? [];
		if ( ! is_array( $selection_errors ) ) {
			return $this->unavailable_error();
		}
		foreach ( $selection_errors as $item_id => $message ) {
			if ( ! is_string( $item_id ) || ! isset( $items[ $item_id ], $visible[ $item_id ] )
				|| ! in_array( $items[ $item_id ]['kind'], [ 'profile', 'control' ], true ) || ! is_string( $message )
			) {
				return $this->unavailable_error();
			}
			$errors[ $item_id ] = $this->selection_fault( $message );
		}
		foreach ( $evaluation['required_control_keys'] as $control_key ) {
			if ( ! array_key_exists( $control_key, $control_values ) || $this->answer_is_empty( $control_values[ $control_key ] ) ) {
				$errors[ $control_item_ids[ $control_key ] ] = self::fault( self::FIELD_REQUIRED );
			}
		}
		foreach ( $evaluation['required_consent_keys'] ?? [] as $consent_key ) {
			if ( true !== ( $consents[ $consent_key ] ?? false ) ) {
				$errors[ $consent_item_ids[ $consent_key ] ] = self::fault( self::CONSENT_REQUIRED );
			}
		}

		$allowed_profile_keys = array_fill_keys( $evaluation['allowed_profile_keys'], true );
		$visible_profiles = [];
		foreach ( $normalized_profiles as $field_key => $value ) {
			$item_id = $profile_item_ids[ $field_key ];
			if ( isset( $visible[ $item_id ] ) && isset( $allowed_profile_keys[ $field_key ] ) ) {
				$visible_profiles[ $field_key ] = $value;
			}
		}
		try {
			$final_profiles = $this->profile_value_validator->validate_values(
				$catalogue_fields,
				$visible_profiles,
				'registration',
				$evaluation['required_profile_keys']
			);
		} catch ( Throwable $error ) {
			return $this->unavailable_error();
		}
		if ( is_wp_error( $final_profiles ) ) {
			if ( 'profile_values_invalid' !== $final_profiles->get_error_code()
				|| ! $this->append_profile_errors( $final_profiles, $profile_item_ids, $errors )
			) {
				return $this->unavailable_error();
			}
		} elseif ( ! $this->profile_patch_is_valid( $final_profiles, $profile_item_ids ) ) {
			return $this->unavailable_error();
		} elseif ( $final_profiles !== $visible_profiles ) {
			return $this->unavailable_error();
		}

		if ( [] !== $errors ) {
			return $this->invalid_error( $errors );
		}

		$controls = [];
		foreach ( $schema['sections'] as $section ) {
			foreach ( $section['items'] as $item ) {
				$item_id = $item['id'];
				if ( ! isset( $visible[ $item_id ] ) ) {
					continue;
				}
				if ( 'control' === $item['kind'] && array_key_exists( $item['key'], $control_values ) ) {
					$controls[ $item['key'] ] = $control_values[ $item['key'] ];
				}
			}
		}

		$profiles = [];
		foreach ( $schema['sections'] as $section ) {
			foreach ( $section['items'] as $item ) {
				$item_id = $item['id'];
				if ( 'profile' === $item['kind'] && isset( $visible[ $item_id ] ) && array_key_exists( $item['key'], $final_profiles ) ) {
					$profiles[ $item['key'] ] = $final_profiles[ $item['key'] ];
				}
			}
		}

		$normalized_answers = [];
		foreach ( $schema['sections'] as $section ) {
			foreach ( $section['items'] as $item ) {
				$item_id = $item['id'];
				if ( ! isset( $visible[ $item_id ] ) ) {
					continue;
				}
				if ( 'profile' === $item['kind'] && array_key_exists( $item['key'], $profiles ) ) {
					$normalized_answers[ $item_id ] = $profiles[ $item['key'] ];
				} elseif ( 'control' === $item['kind'] && array_key_exists( $item['key'], $controls ) ) {
					$normalized_answers[ $item_id ] = $controls[ $item['key'] ];
				} elseif ( 'consent' === $item['kind'] ) {
					$normalized_answers[ $item_id ] = $consents[ $item['key'] ];
				} elseif ( 'account' === $item['kind'] && array_key_exists( $item_id, $account_answers ) ) {
					$normalized_answers[ $item_id ] = $account_answers[ $item_id ];
				}
			}
		}

		return [
			'account' => [
				'username' => $account_values['username'],
				'email' => $account_values['email'],
				'password' => $account_values['password'],
			],
			'profiles' => $profiles,
			'controls' => $controls,
			'consents' => $consents,
			'answers' => $normalized_answers,
		];
	}

	private function answer_shape_is_valid( array $item, $value ): bool {
		if ( is_object( $value ) || is_resource( $value ) || null === $value ) {
			return false;
		}
		if ( 'consent' === $item['kind'] || 'boolean' === $item['value_kind'] ) {
			return is_bool( $value );
		}
		if ( 'multi_choice' === $item['value_kind'] ) {
			if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
				return false;
			}
			foreach ( $value as $choice ) {
				if ( ! is_string( $choice ) ) {
					return false;
				}
			}
			return true;
		}
		if ( 'number' === $item['value_kind'] ) {
			return $this->numeric_value_is_valid( $value, true );
		}
		return is_string( $value );
	}

	/** @return array{ok:bool,value:mixed,code?:string} */
	private function normalize_account_value( string $key, $value ): array {
		if ( ! is_string( $value ) ) {
			return [ 'ok' => false, 'value' => null ];
		}
		if ( 'password' === $key || 'confirm_password' === $key ) {
			if ( 'password' === $key && '' !== $value ) {
				$length = $this->character_length( $value );
				if ( null === $length || str_contains( $value, "\0" ) || strlen( $value ) > 4096 ) {
					return [ 'ok' => false, 'value' => null, 'code' => self::PASSWORD_INVALID ];
				}
				$problem = IARF_Password_Policy::problem( $value );
				if ( 'short' === $problem ) {
					return [ 'ok' => false, 'value' => null, 'code' => self::PASSWORD_SHORT ];
				}
				if ( 'common' === $problem ) {
					return [ 'ok' => false, 'value' => null, 'code' => self::PASSWORD_COMMON ];
				}
			}
			return [ 'ok' => true, 'value' => $value ];
		}

		$value = trim( $value );
		if ( '' === $value ) {
			return [ 'ok' => true, 'value' => '' ];
		}
		if ( 'username' === $key ) {
			$length = $this->character_length( $value );
			if ( null !== $length && $length > 60 ) {
				return [ 'ok' => false, 'value' => null, 'code' => self::USERNAME_LENGTH ];
			}
			if ( null === $length || ! validate_username( $value ) || sanitize_user( $value, true ) !== $value ) {
				return [ 'ok' => false, 'value' => null, 'code' => self::USERNAME_CHARACTERS ];
			}
			if ( $length < 4 ) {
				return [ 'ok' => false, 'value' => null, 'code' => self::USERNAME_SHORT ];
			}
			if ( ctype_digit( $value ) ) {
				return [ 'ok' => false, 'value' => null, 'code' => self::USERNAME_DIGITS ];
			}
			if ( $this->username_is_reserved( $value ) ) {
				return [ 'ok' => false, 'value' => null, 'code' => self::USERNAME_RESERVED ];
			}
			return [ 'ok' => true, 'value' => $value ];
		}
		if ( 'email' === $key ) {
			if ( strlen( $value ) > 100 || ! is_email( $value ) ) {
				return [ 'ok' => false, 'value' => null, 'code' => self::EMAIL_INVALID ];
			}
			$normalized = sanitize_email( $value );
			if ( '' === $normalized || ! is_email( $normalized ) ) {
				return [ 'ok' => false, 'value' => null, 'code' => self::EMAIL_INVALID ];
			}
			// BuddyPress also reports an address in use; that answer belongs to the sign-up, not to the format.
			if ( function_exists( 'bp_core_validate_email_address' ) ) {
				$address = bp_core_validate_email_address( $normalized );
				if ( is_array( $address ) && [] !== array_diff_key( $address, [ 'in_use' => 1 ] ) ) {
					return [ 'ok' => false, 'value' => null, 'code' => self::EMAIL_INVALID ];
				}
			}
			return [ 'ok' => true, 'value' => $normalized ];
		}
		return [ 'ok' => false, 'value' => null ];
	}

	private function username_is_reserved( string $username ): bool {
		/**
		 * Sets the usernames that sign-up refuses, in addition to those BuddyPress already forbids.
		 * Return the full list of names, as it replaces the Network's own defaults.
		 */
		$reserved = apply_filters( 'iarf_registration_reserved_usernames', self::RESERVED_USERNAMES );
		$names = array_map( static fn( $name ): string => strtolower( (string) $name ), is_array( $reserved ) ? $reserved : [] );
		if ( function_exists( 'bp_core_get_illegal_names' ) ) {
			$names = array_merge( $names, array_map( static fn( $name ): string => strtolower( (string) $name ), (array) bp_core_get_illegal_names() ) );
		}
		return in_array( strtolower( $username ), $names, true );
	}

	/** @return array{ok:bool,value:mixed} */
	private function normalize_control_value( string $kind, $value ): array {
		if ( 'boolean' === $kind ) {
			return is_bool( $value ) ? [ 'ok' => true, 'value' => $value ] : [ 'ok' => false, 'value' => null ];
		}
		if ( 'number' === $kind ) {
			return $this->numeric_value_is_valid( $value, true )
				? [ 'ok' => true, 'value' => is_string( $value ) ? trim( $value ) : $value ]
				: [ 'ok' => false, 'value' => null ];
		}
		if ( 'multi_choice' === $kind ) {
			if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
				return [ 'ok' => false, 'value' => null ];
			}
			$values = [];
			foreach ( $value as $choice ) {
				if ( ! is_string( $choice ) ) {
					return [ 'ok' => false, 'value' => null ];
				}
				$choice = trim( $choice );
				if ( ! in_array( $choice, $values, true ) ) {
					$values[] = $choice;
				}
			}
			return [ 'ok' => true, 'value' => $values ];
		}
		if ( ! in_array( $kind, [ 'text', 'single_choice' ], true ) || ! is_string( $value ) ) {
			return [ 'ok' => false, 'value' => null ];
		}
		return [ 'ok' => true, 'value' => trim( $value ) ];
	}

	private function numeric_value_is_valid( $value, bool $allow_empty ): bool {
		if ( is_int( $value ) ) {
			return true;
		}
		if ( is_float( $value ) ) {
			return is_finite( $value );
		}
		if ( ! is_string( $value ) ) {
			return false;
		}
		$value = trim( $value );
		if ( '' === $value ) {
			return $allow_empty;
		}
		return is_numeric( $value ) && is_finite( (float) $value );
	}

	private function choice_is_allowed( array $item, $value ): bool {
		$choices = $item['choices'];
		if ( [] === $choices || '' === $value || [] === $value ) {
			return true;
		}
		$allowed = array_map( static fn( array $choice ): string => $choice['value'], $choices );
		if ( 'multi_choice' === $item['value_kind'] ) {
			foreach ( $value as $choice ) {
				if ( ! in_array( $choice, $allowed, true ) ) {
					return false;
				}
			}
			return true;
		}
		return is_string( $value ) && in_array( $value, $allowed, true );
	}

	private function answer_is_empty( $value ): bool {
		if ( is_string( $value ) ) {
			return '' === trim( $value );
		}
		return is_array( $value ) && [] === $value;
	}

	private function character_length( string $value ): ?int {
		if ( 1 !== preg_match( '//u', $value ) ) {
			return null;
		}
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $value, 'UTF-8' );
		}
		$count = preg_match_all( '/./us', $value );
		return false === $count ? null : $count;
	}

	private function profile_patch_is_valid( array $patch, array $profile_item_ids ): bool {
		foreach ( $patch as $field_key => $_value ) {
			if ( ! is_string( $field_key ) || ! isset( $profile_item_ids[ $field_key ] ) ) {
				return false;
			}
		}
		return true;
	}

	private function append_profile_errors( WP_Error $error, array $profile_item_ids, array &$errors ): bool {
		$data = $error->get_error_data();
		$field_errors = is_array( $data ) ? ( $data['errors'] ?? null ) : null;
		$field_codes = is_array( $data ) ? ( $data['codes'] ?? null ) : null;
		if ( ! is_array( $field_errors ) ) {
			return false;
		}
		foreach ( $field_errors as $field_key => $message ) {
			if ( ! is_string( $field_key ) || ! isset( $profile_item_ids[ $field_key ] ) || ! is_string( $message ) ) {
				return false;
			}
			$item_id = $profile_item_ids[ $field_key ];
			$code = is_array( $field_codes ) ? ( $field_codes[ $field_key ] ?? null ) : null;
			$errors[ $item_id ] = is_string( $code ) ? self::profile_fault( $code, $message ) : self::fault( self::INVALID_ANSWER );
		}
		return true;
	}

	/** @return array{code:string,message:string} */
	private static function profile_fault( string $profile_code, string $message ): array {
		if ( array_key_exists( $profile_code, self::SAFE_PROFILE_CODES ) ) {
			return [ 'code' => self::SAFE_PROFILE_CODES[ $profile_code ], 'message' => $message ];
		}
		if ( IARF_Profile_Value_Errors::is_link( $profile_code ) ) {
			return [ 'code' => self::INVALID_ANSWER, 'message' => $message ];
		}
		return self::fault( self::INVALID_ANSWER );
	}

	private function unavailable_error(): WP_Error {
		return new WP_Error( self::AVAILABLE_CODE, __( 'Registration is unavailable. Please try again.', 'iarf-network' ), [ 'status' => 503 ] );
	}

	private function invalid_error( array $errors ): WP_Error {
		return new WP_Error(
			self::INVALID_CODE,
			__( 'Check the highlighted registration fields.', 'iarf-network' ),
			[
				'status' => 400,
				'errors' => array_map( static fn( array $fault ): string => $fault['message'], $errors ),
				'codes'  => array_map( static fn( array $fault ): string => $fault['code'], $errors ),
			]
		);
	}

	/** @return array{code:string,message:string} */
	private function selection_fault( string $message ): array {
		return array_key_exists( $message, self::SAFE_SELECTION_MESSAGES )
			? [ 'code' => self::SAFE_SELECTION_MESSAGES[ $message ], 'message' => $message ]
			: self::fault( self::INVALID_ANSWER );
	}

	/** @return array{code:string,message:string} */
	private static function fault( string $code ): array {
		return [ 'code' => $code, 'message' => self::message( $code ) ];
	}

	/** The member's sentence for a refusal code, as literal strings so the translation tools find each one. */
	private static function message( string $code ): string {
		return match ( $code ) {
			self::INVALID_ANSWER => __( 'Enter a valid value for this field.', 'iarf-network' ),
			self::ANSWERS_INVALID => __( 'This answer is invalid.', 'iarf-network' ),
			self::FIELD_REQUIRED => __( 'This field is required.', 'iarf-network' ),
			self::CONSENT_REQUIRED => __( 'Tick this box to continue.', 'iarf-network' ),
			self::FIELD_UNAVAILABLE => __( 'This field is unavailable.', 'iarf-network' ),
			self::CHOOSE_OPTION => __( 'Choose a configured option.', 'iarf-network' ),
			self::USERNAME_CHARACTERS => __( 'Use only letters without accents, numbers, spaces and the symbols . _ - @ in your username.', 'iarf-network' ),
			self::USERNAME_LENGTH => __( 'Use 60 characters or fewer for your username.', 'iarf-network' ),
			self::USERNAME_SHORT => __( 'Use at least 4 characters for your username.', 'iarf-network' ),
			self::USERNAME_DIGITS => __( 'Use at least one letter in your username.', 'iarf-network' ),
			self::USERNAME_RESERVED => __( 'This username is reserved. Choose another one.', 'iarf-network' ),
			self::EMAIL_INVALID => __( 'Enter an email address such as name@example.org.', 'iarf-network' ),
			self::PASSWORD_SHORT => sprintf(
				/* translators: %d: minimum number of characters in a password. */
				__( 'Use at least %d characters for your password.', 'iarf-network' ),
				IARF_Password_Policy::minimum()
			),
			self::PASSWORD_COMMON => __( 'This password is too common. Choose one that is harder to guess.', 'iarf-network' ),
			self::PASSWORD_INVALID => __( 'Choose a shorter password without control characters.', 'iarf-network' ),
			self::PASSWORD_MISMATCH => __( 'The two passwords do not match. Type the same password in both boxes.', 'iarf-network' ),
			default => __( 'Check this field and try again.', 'iarf-network' ),
		};
	}
}
