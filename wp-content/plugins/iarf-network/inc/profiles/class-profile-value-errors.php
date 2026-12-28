<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-link-values.php';

/**
 * Stable codes for a refused profile value. Each refusal carries its code beside the
 * sentence, so the app can say the same thing in the member's language.
 */
final class IARF_Profile_Value_Errors {
	public const FIELD_UNAVAILABLE      = 'profile_field_unavailable';
	public const FIELD_TYPE_UNSUPPORTED = 'profile_field_type_unsupported';
	public const FIELD_REQUIRED         = 'profile_field_required';
	public const DATE_INVALID           = 'profile_date_invalid';
	public const CONSTRAINT_INVALID     = 'profile_constraint_invalid';
	public const EMAIL_INVALID          = 'profile_email_invalid';
	public const VALUE_INVALID          = 'profile_value_invalid';
	public const OPTION_INVALID         = 'profile_option_invalid';
	public const VISIBILITY_INVALID     = 'profile_visibility_invalid';

	/** The sentence for a code: the field's own sentence, or a link reason from the link cleaner. */
	public static function message( string $code ): string {
		return match ( $code ) {
			self::FIELD_UNAVAILABLE => __( 'This field is unavailable.', 'iarf-network' ),
			self::FIELD_TYPE_UNSUPPORTED => __( 'This field type is not supported for editing.', 'iarf-network' ),
			self::FIELD_REQUIRED => __( 'This field is required.', 'iarf-network' ),
			self::DATE_INVALID => __( 'Enter a valid calendar date.', 'iarf-network' ),
			self::CONSTRAINT_INVALID => __( 'This value does not meet the field constraints.', 'iarf-network' ),
			self::EMAIL_INVALID => __( 'Enter a valid email address.', 'iarf-network' ),
			self::OPTION_INVALID => __( 'Choose a configured option.', 'iarf-network' ),
			self::VISIBILITY_INVALID => __( 'Choose a configured visibility level.', 'iarf-network' ),
			self::VALUE_INVALID => __( 'Enter a valid value for this field.', 'iarf-network' ),
			default => self::is_link( $code )
				? IARF_Profile_Link_Values::message( $code )
				: __( 'Enter a valid value for this field.', 'iarf-network' ),
		};
	}

	/** Link codes come from the link cleaner (or are empty when it gave none); their sentences are the link's. */
	public static function is_link( string $code ): bool {
		return '' === $code || str_starts_with( $code, 'profile_link_' );
	}

	/**
	 * Error data for a refusal: the sentence for each field, and the code it came from.
	 *
	 * @param array<string,string> $codes Field key to code.
	 * @return array{status:int,errors:array<string,string>,codes:array<string,string>}
	 */
	public static function data( array $codes, int $status = 400 ): array {
		$messages = [];
		foreach ( $codes as $key => $code ) {
			$messages[ $key ] = self::message( $code );
		}
		return [ 'status' => $status, 'errors' => $messages, 'codes' => $codes ];
	}
}
