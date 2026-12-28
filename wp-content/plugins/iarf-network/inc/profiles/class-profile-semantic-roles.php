<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-link-types.php';

/**
 * Semantic-role choices and assignment rules for profile fields.
 */
final class IARF_Profile_Semantic_Roles {
	private const PATTERN = '/\A[a-z][a-z0-9_.-]{0,63}\z/D';
	private const EXISTING_ROLES = [
		'country'       => 'Country',
		'chapter'       => 'Chapter',
		'organisation'  => 'Organisation',
		'function'      => 'Function',
		'bio'           => 'Biography',
		'display_name'  => 'Display name',
		'pronouns'      => 'Pronouns',
		'profile_email' => 'Profile email',
		'phone'         => 'Phone',
		'apps'          => 'Apps',
		'languages'     => 'Languages',
	];

	public static function valid_value( mixed $role ): bool {
		return null === $role || ( is_string( $role ) && 1 === preg_match( self::PATTERN, $role ) );
	}

	public static function is_link_role( string $role ): bool {
		return str_starts_with( $role, 'link.' );
	}

	public static function effective_role( array $patch, ?string $current ): ?string {
		if ( ! array_key_exists( 'semantic_role', $patch ) ) {
			return $current;
		}
		return is_string( $patch['semantic_role'] ) ? $patch['semantic_role'] : null;
	}

	/**
	 * Return selectable roles with neutral labels and any field that holds each.
	 *
	 * @param array<string,array<string,mixed>> $fields Catalogue fields keyed by field key.
	 * @return list<array{role:string,label:string,field_key:?string}>
	 */
	public static function choices( array $fields ): array {
		$by_role = [];
		foreach ( $fields as $field_key => $field ) {
			if ( is_string( $field_key ) && is_array( $field ) && is_string( $field['semantic_role'] ?? null ) ) {
				$by_role[ $field['semantic_role'] ] = $field_key;
			}
		}
		$choices = [];
		foreach ( self::EXISTING_ROLES as $role => $label ) {
			$choices[] = [
				'role'      => $role,
				'label'     => $label,
				'field_key' => $by_role[ $role ] ?? null,
			];
		}
		foreach ( IARF_Profile_Link_Types::all() as $type ) {
			$role = (string) $type['role'];
			$choices[] = [
				'role'      => $role,
				'label'     => (string) $type['name'],
				'field_key' => $by_role[ $role ] ?? null,
			];
		}
		return $choices;
	}

	/**
	 * @param array<string,mixed> $configuration
	 * @return true|WP_Error
	 */
	public static function validate_assignment( mixed $role, string $native_type, string $field_key, array $configuration ): true|WP_Error {
		if ( null === $role ) {
			return true;
		}
		if ( ! is_string( $role ) || 1 !== preg_match( self::PATTERN, $role ) ) {
			return self::invalid_error();
		}
		if ( self::is_link_role( $role ) ) {
			if ( null === IARF_Profile_Link_Types::key_for_role( $role ) || 'url' !== $native_type ) {
				return self::invalid_error();
			}
		}
		foreach ( (array) ( $configuration['bindings'] ?? [] ) as $bound_key => $binding ) {
			if ( ! is_string( $bound_key ) || $bound_key === $field_key || ! is_array( $binding ) ) {
				continue;
			}
			if ( ( $binding['semantic_role'] ?? null ) === $role ) {
				$message = 'This role is already assigned to field ' . $bound_key . '.';
				return new WP_Error(
					'profile_management_invalid',
					$message,
					[ 'status' => 400, 'field_key' => $bound_key, 'semantic_role' => $role, 'errors' => [ 'semantic_role' => $message ] ]
				);
			}
		}
		return true;
	}

	private static function invalid_error(): WP_Error {
		return new WP_Error( 'profile_management_invalid', 'Profile field settings are invalid.', [ 'status' => 400 ] );
	}
}
