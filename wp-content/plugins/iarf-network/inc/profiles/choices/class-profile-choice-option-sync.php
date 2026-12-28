<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds the shared-list options that a choice field's Native options lack. The field editor adds them.
 */
final class IARF_Profile_Choice_Option_Sync {
	/** @return array<int,string>|WP_Error */
	public static function missing_options( array $field, array $native_values, array $registered = [] ): array|WP_Error {
		$kind = $field['kind'] ?? null;
		if ( ! in_array( $kind, [ 'single_choice', 'multi_choice' ], true ) ) {
			return [];
		}
		$policy = $field['policy'] ?? null;
		$source = is_array( $policy ) ? ( $policy['choice_source'] ?? null ) : null;
		if ( null === $source ) {
			return [];
		}
		$source_values = self::source_values( $source, new IARF_Profile_Choice_Sources( $registered ) );
		if ( is_wp_error( $source_values ) ) {
			return $source_values;
		}
		$existing = [];
		foreach ( $native_values as $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$existing[ "\0" . $value ] = true;
			}
		}
		$missing = [];
		foreach ( $source_values as $value ) {
			if ( ! array_key_exists( "\0" . $value, $existing ) ) {
				$missing[] = $value;
				$existing[ "\0" . $value ] = true;
			}
		}
		return $missing;
	}

	/** @return array<int,string>|WP_Error */
	private static function source_values( $source, IARF_Profile_Choice_Sources $sources ): array|WP_Error {
		if ( ! is_array( $source ) || ! is_string( $source['kind'] ?? null ) ) {
			return self::invalid_error();
		}
		if ( 'fixed' === $source['kind'] ) {
			if ( ! is_array( $source['options'] ?? null ) || ! array_is_list( $source['options'] ) ) {
				return self::invalid_error();
			}
			$values = [];
			foreach ( $source['options'] as $option ) {
				if ( is_array( $option ) && is_string( $option['value'] ?? null ) && '' !== $option['value'] ) {
					$values[] = $option['value'];
				}
			}
			return $values;
		}
		if ( 'catalogue' === $source['kind'] && is_string( $source['key'] ?? null ) ) {
			$resolved = $sources->resolve( $source['key'] );
			return is_wp_error( $resolved ) ? $resolved : array_column( $resolved, 'value' );
		}
		return self::invalid_error();
	}

	private static function invalid_error(): WP_Error {
		return new WP_Error( 'profile_choice_options_invalid', 'Profile field choices are invalid.', [ 'status' => 400 ] );
	}
}
