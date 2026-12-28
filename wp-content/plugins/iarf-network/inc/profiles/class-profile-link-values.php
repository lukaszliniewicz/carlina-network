<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-link-types.php';
require_once __DIR__ . '/class-profile-link-cleaner.php';

/**
 * Bridges configured link roles to the pure address cleaner.
 */
final class IARF_Profile_Link_Values {
	public static function is_link_role( mixed $role ): bool {
		return is_string( $role ) && str_starts_with( $role, 'link.' );
	}

	public static function type_for_role( string $role ): ?string {
		if ( ! str_starts_with( $role, 'link.' ) ) {
			return null;
		}
		$type = substr( $role, 5 );
		return IARF_Profile_Link_Types::get( $type ) ? $type : null;
	}

	/**
	 * @return array{ok:true,value:string}|array{ok:false,code:string}
	 */
	public static function clean( string $role, mixed $value ): array {
		$type = self::type_for_role( $role );
		if ( null === $type ) {
			return [ 'ok' => false, 'code' => IARF_Profile_Link_Cleaner::ERROR_UNKNOWN_TYPE ];
		}
		return ( new IARF_Profile_Link_Cleaner() )->clean( $type, $value );
	}

	/**
	 * Clean a field value only when its configured role is a link role.
	 *
	 * @param array<string,mixed> $field
	 * @return array{ok:bool,value:mixed,code:?string}
	 */
	public static function clean_field_value( array $field, mixed $value ): array {
		$role = $field['semantic_role'] ?? null;
		if ( ! self::is_link_role( $role ) ) {
			return [ 'ok' => true, 'value' => $value, 'code' => null ];
		}
		if ( is_string( $value ) && '' === trim( $value ) ) {
			return [ 'ok' => true, 'value' => $value, 'code' => null ];
		}
		$cleaned = self::clean( (string) $role, $value );
		if ( true !== $cleaned['ok'] ) {
			return [ 'ok' => false, 'value' => null, 'code' => $cleaned['code'] ];
		}
		return [ 'ok' => true, 'value' => $cleaned['value'], 'code' => null ];
	}

	public static function stored_value_is_valid( string $role, mixed $stored ): bool {
		$type = self::type_for_role( $role );
		if ( null === $type ) {
			return false;
		}
		return ( new IARF_Profile_Link_Cleaner() )->stored_value_is_valid( $type, $stored );
	}

	/** @return array<string,string> What to tell a member, by the cleaner's code; '' is for any other. */
	public static function messages(): array {
		return [
			IARF_Profile_Link_Cleaner::ERROR_UNKNOWN_TYPE          => __( 'This link type is unavailable.', 'iarf-network' ),
			IARF_Profile_Link_Cleaner::ERROR_TOO_LONG              => __( 'This link is too long.', 'iarf-network' ),
			IARF_Profile_Link_Cleaner::ERROR_EMPTY                 => __( 'Enter a link.', 'iarf-network' ),
			IARF_Profile_Link_Cleaner::ERROR_SCHEME_NOT_ALLOWED    => __( 'Enter an http or https address.', 'iarf-network' ),
			IARF_Profile_Link_Cleaner::ERROR_CREDENTIALS           => __( 'Enter a link without a user name or password.', 'iarf-network' ),
			IARF_Profile_Link_Cleaner::ERROR_WRONG_HOST            => __( 'Enter an address for this service.', 'iarf-network' ),
			IARF_Profile_Link_Cleaner::ERROR_IP_ADDRESS            => __( 'Enter a public web address.', 'iarf-network' ),
			IARF_Profile_Link_Cleaner::ERROR_LOCAL_HOST            => __( 'Enter a public web address.', 'iarf-network' ),
			IARF_Profile_Link_Cleaner::ERROR_FULL_ADDRESS_REQUIRED => __( 'Enter the full address for this service.', 'iarf-network' ),
			IARF_Profile_Link_Cleaner::ERROR_INVALID_CHECKSUM      => __( 'Enter a valid ORCID iD.', 'iarf-network' ),
			IARF_Profile_Link_Cleaner::ERROR_IDN_UNAVAILABLE       => __( 'Web addresses with accented or non-Latin letters cannot be checked right now.', 'iarf-network' ),
			''                                                     => __( 'Enter a valid link for this field.', 'iarf-network' ),
		];
	}

	public static function message( string $code ): string {
		$messages = self::messages();
		return $messages[ $code ] ?? $messages[''];
	}
}
