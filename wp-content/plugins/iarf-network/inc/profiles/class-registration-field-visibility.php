<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-visibility.php';

/**
 * Who will see each answer given while registering.
 *
 * Read beside the published form and never stored in it: an administrator can
 * change a field's setting at any time without publishing the form again.
 */
final class IARF_Registration_Field_Visibility {
	/**
	 * @param array $schema   Compiled form.
	 * @param array $fields   Current catalogue fields.
	 * @param array $controls Registered control questions.
	 */
	public static function attach( array $schema, array $fields, array $controls ): array {
		$visibility = self::for_form( $schema, $fields, $controls );
		return null === $visibility ? $schema : [ ...$schema, 'field_visibility' => $visibility ];
	}

	/** @return object|null Item ID to level and whether it can be changed later, null when that cannot be read. */
	public static function for_form( array $schema, array $fields, array $controls ): ?object {
		$roles = [];
		foreach ( $fields as $field ) {
			if ( 'buddypress' === $field['source']['provider'] ) $roles[ $field['source']['field_id'] ] = $field['semantic_role'] ?? null;
		}
		$levels = IARF_Profile_Visibility::new_member_visibility( $roles );
		if ( null === $levels ) return null;
		$visibility = [];
		foreach ( $schema['sections'] ?? [] as $section ) {
			foreach ( $section['items'] ?? [] as $item ) {
				$written = array_filter( array_map(
					static fn( string $key ) => $levels[ $fields[ $key ]['source']['field_id'] ?? 0 ] ?? null,
					self::field_keys( $item, $controls )
				) );
				if ( [] === $written ) continue;
				// An answer that ends up in several fields is seen by everyone who sees any of them.
				usort( $written, static fn( array $a, array $b ): int => IARF_Profile_Visibility::strictness( $a['level'] ) <=> IARF_Profile_Visibility::strictness( $b['level'] ) );
				$visibility[ $item['id'] ] = $written[0];
			}
		}
		return (object) $visibility;
	}

	/** @return string[] The profile fields an answer ends up in. */
	private static function field_keys( array $item, array $controls ): array {
		if ( 'profile' === $item['kind'] ) return [ $item['key'] ];
		if ( 'control' !== $item['kind'] ) return [];
		$control = $controls[ $item['key'] ] ?? [];
		if ( isset( $control['profile_outputs'] ) ) return $control['profile_outputs'];
		// A question that offers a field's choices is a part of another one, which says whether that field is written.
		$source = $control['choice_source']['field_key'] ?? '';
		return in_array( $source, array_merge( ...array_values( array_column( $controls, 'profile_outputs' ) ) ), true ) ? [ $source ] : [];
	}
}
