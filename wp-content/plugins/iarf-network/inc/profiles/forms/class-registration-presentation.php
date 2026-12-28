<?php
/**
 * Pure presentation rules for administrator-written registration copy.
 *
 * This helper deliberately touches no WordPress state. It normalizes the
 * optional width, choice group and choice description extensions carried by
 * schema version 2 profile and control items.
 */
final class IARF_Registration_Presentation {
	private const LINK_TOKEN_PATTERN = '/\[([^\[\]\r\n]{1,120})\]\(([^()\s]{1,2000})\)/u';
	private const ROOT_RELATIVE_TARGET_PATTERN = '/\A\/(?!\/)[^\s()\[\]<>"\'\\\\]{0,500}\z/u';
	private const ABSOLUTE_HTTPS_TARGET_PATTERN = '/\Ahttps:\/\/[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?(?:\/[^\s()\[\]<>"\'\\\\]{0,1900})?\z/u';
	private const MARKUP_PATTERN = '/<\/?[A-Za-z][^>]*>|<!--[\s\S]*?-->/u';
	private const WIDTHS = [ 'full', 'half' ];
	private const CHOICE_KINDS = [ 'single_choice', 'multi_choice' ];
	private const MAX_GROUPS = 8;
	private const MAX_GROUP_VALUES = 100;
	private const MAX_DESCRIPTIONS = 100;
	private const MAX_GROUP_TITLE_LENGTH = 120;
	private const MAX_COPY_LENGTH = 500;
	private const MAX_VALUE_LENGTH = 200;

	/**
	 * Administrator copy may link with [text](target) and nothing malformed.
	 */
	public static function copy_links_are_valid( string $text ): bool {
		$remaining = preg_replace( self::LINK_TOKEN_PATTERN, '', $text );
		if ( ! is_string( $remaining ) || str_contains( $remaining, '](' ) ) {
			return false;
		}
		$token_count = preg_match_all( self::LINK_TOKEN_PATTERN, $text, $matches );
		if ( false === $token_count ) {
			return false;
		}
		if ( 0 === $token_count ) {
			return true;
		}
		foreach ( $matches[2] as $target ) {
			if ( ! self::link_target_is_valid( $target ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Shape-only validation shared by draft operations, codec and store.
	 *
	 * @param mixed $presentation
	 */
	public static function structurally_valid( $presentation ): bool {
		if ( ! self::is_map( $presentation ) ) {
			return false;
		}
		if ( ! self::only_keys( $presentation, [ 'width', 'choice_groups', 'choice_descriptions' ] ) ) {
			return false;
		}
		if ( ! array_key_exists( 'width', $presentation ) || ! is_string( $presentation['width'] ) || ! in_array( $presentation['width'], self::WIDTHS, true ) ) {
			return false;
		}
		if ( array_key_exists( 'choice_groups', $presentation ) && ! self::groups_are_structurally_valid( $presentation['choice_groups'] ) ) {
			return false;
		}
		if ( array_key_exists( 'choice_descriptions', $presentation ) && ! self::descriptions_are_structurally_valid( $presentation['choice_descriptions'] ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Compile one source item presentation against the final item choices.
	 *
	 * Values that the question no longer offers are dropped, groups left empty
	 * are dropped and descriptions for absent values are dropped. Invalid copy
	 * or structure returns a stable error rule slug instead.
	 *
	 * @param mixed $presentation
	 * @return array|string
	 */
	public static function normalize( $presentation, string $value_kind, array $choices ): array|string {
		if ( self::has_group_without_values( $presentation ) ) {
			return in_array( $value_kind, self::CHOICE_KINDS, true ) ? 'presentation_empty_group' : 'presentation_choices_unsupported';
		}
		if ( ! self::structurally_valid( $presentation ) ) {
			return 'presentation_shape';
		}
		$has_groups = array_key_exists( 'choice_groups', $presentation );
		$has_descriptions = array_key_exists( 'choice_descriptions', $presentation );
		if ( ( $has_groups || $has_descriptions ) && ! in_array( $value_kind, self::CHOICE_KINDS, true ) ) {
			return 'presentation_choices_unsupported';
		}

		$offered = self::choice_value_map( $choices );
		$compiled_groups = [];
		$compiled_descriptions = [];

		if ( $has_groups ) {
			$seen_group_values = [];
			foreach ( $presentation['choice_groups'] as $group ) {
				$title = $group['title'];
				if ( ! self::copy_is_valid( $title, 1, self::MAX_GROUP_TITLE_LENGTH ) || str_contains( $title, '](' ) ) {
					return 'presentation_group_title';
				}
				$description = $group['description'];
				if ( ! self::copy_is_valid( $description, 0, self::MAX_COPY_LENGTH ) || ! self::copy_links_are_valid( $description ) ) {
					return 'presentation_group_description';
				}

				$group_values = [];
				foreach ( $group['values'] as $value ) {
					if ( ! self::copy_is_valid( $value, 1, self::MAX_VALUE_LENGTH ) ) {
						return 'presentation_choice_value';
					}
					if ( ! isset( $offered[ $value ] ) ) {
						continue;
					}
					if ( isset( $seen_group_values[ $value ] ) ) {
						return 'presentation_duplicate_value';
					}
					$seen_group_values[ $value ] = true;
					$group_values[] = $value;
				}
				if ( [] === $group_values ) {
					continue;
				}
				$compiled_groups[] = [
					'title' => $title,
					'description' => $description,
					'values' => $group_values,
				];
			}
		}

		if ( $has_descriptions ) {
			$seen_description_values = [];
			foreach ( $presentation['choice_descriptions'] as $entry ) {
				$value = $entry['value'];
				if ( ! self::copy_is_valid( $value, 1, self::MAX_VALUE_LENGTH ) ) {
					return 'presentation_choice_value';
				}
				$description = $entry['description'];
				if ( ! self::copy_is_valid( $description, 1, self::MAX_COPY_LENGTH ) || ! self::copy_links_are_valid( $description ) ) {
					return 'presentation_choice_description';
				}
				if ( ! isset( $offered[ $value ] ) ) {
					continue;
				}
				if ( isset( $seen_description_values[ $value ] ) ) {
					return 'presentation_duplicate_value';
				}
				$seen_description_values[ $value ] = true;
				$compiled_descriptions[] = [
					'value' => $value,
					'description' => $description,
				];
			}
		}

		$output = [ 'width' => $presentation['width'] ];
		if ( [] !== $compiled_groups ) {
			$output['choice_groups'] = $compiled_groups;
		}
		if ( [] !== $compiled_descriptions ) {
			$output['choice_descriptions'] = $compiled_descriptions;
		}
		return $output;
	}

	/**
	 * Semantic validation for an already compiled presentation.
	 *
	 * @param mixed $presentation
	 */
	public static function compiled_is_valid( $presentation, string $value_kind, array $choices ): bool {
		if ( ! self::structurally_valid( $presentation ) ) {
			return false;
		}
		$has_groups = array_key_exists( 'choice_groups', $presentation );
		$has_descriptions = array_key_exists( 'choice_descriptions', $presentation );
		if ( ( $has_groups || $has_descriptions ) && ! in_array( $value_kind, self::CHOICE_KINDS, true ) ) {
			return false;
		}

		$offered = self::choice_value_map( $choices );
		$seen_values = [];
		if ( $has_groups ) {
			foreach ( $presentation['choice_groups'] as $group ) {
				if ( ! self::copy_is_valid( $group['title'], 1, self::MAX_GROUP_TITLE_LENGTH ) || str_contains( $group['title'], '](' )
					|| ! self::copy_is_valid( $group['description'], 0, self::MAX_COPY_LENGTH ) || ! self::copy_links_are_valid( $group['description'] )
				) {
					return false;
				}
				foreach ( $group['values'] as $value ) {
					if ( ! self::copy_is_valid( $value, 1, self::MAX_VALUE_LENGTH )
						|| ! isset( $offered[ $value ] )
						|| isset( $seen_values[ $value ] )
					) {
						return false;
					}
					$seen_values[ $value ] = true;
				}
			}
		}

		$seen_descriptions = [];
		if ( $has_descriptions ) {
			foreach ( $presentation['choice_descriptions'] as $entry ) {
				if ( ! self::copy_is_valid( $entry['value'], 1, self::MAX_VALUE_LENGTH )
					|| ! isset( $offered[ $entry['value'] ] )
					|| isset( $seen_descriptions[ $entry['value'] ] )
					|| ! self::copy_is_valid( $entry['description'], 1, self::MAX_COPY_LENGTH )
					|| ! self::copy_links_are_valid( $entry['description'] )
				) {
					return false;
				}
				$seen_descriptions[ $entry['value'] ] = true;
			}
		}
		return true;
	}

	/**
	 * A group nobody has chosen answers for yet, which the builder creates
	 * while editing. Still a shape error, but one worth naming.
	 *
	 * @param mixed $presentation
	 */
	private static function has_group_without_values( $presentation ): bool {
		if ( ! self::is_map( $presentation ) || ! is_array( $presentation['choice_groups'] ?? null ) ) {
			return false;
		}
		foreach ( $presentation['choice_groups'] as $group ) {
			if ( self::is_map( $group ) && [] === ( $group['values'] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	private static function link_target_is_valid( string $target ): bool {
		return 1 === preg_match( self::ROOT_RELATIVE_TARGET_PATTERN, $target )
			|| 1 === preg_match( self::ABSOLUTE_HTTPS_TARGET_PATTERN, $target );
	}

	private static function groups_are_structurally_valid( $groups ): bool {
		if ( ! is_array( $groups ) || ! array_is_list( $groups ) || [] === $groups || count( $groups ) > self::MAX_GROUPS ) {
			return false;
		}
		foreach ( $groups as $group ) {
			if ( ! self::is_map( $group ) || ! self::exact_keys( $group, [ 'title', 'description', 'values' ] ) ) {
				return false;
			}
			if ( ! is_string( $group['title'] ) || ! is_string( $group['description'] ) ) {
				return false;
			}
			if ( ! self::group_values_are_structurally_valid( $group['values'] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function descriptions_are_structurally_valid( $descriptions ): bool {
		if ( ! is_array( $descriptions ) || ! array_is_list( $descriptions ) || [] === $descriptions || count( $descriptions ) > self::MAX_DESCRIPTIONS ) {
			return false;
		}
		foreach ( $descriptions as $entry ) {
			if ( ! self::is_map( $entry ) || ! self::exact_keys( $entry, [ 'value', 'description' ] ) ) {
				return false;
			}
			if ( ! is_string( $entry['value'] ) || ! is_string( $entry['description'] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function group_values_are_structurally_valid( $values ): bool {
		if ( ! is_array( $values ) || ! array_is_list( $values ) || [] === $values || count( $values ) > self::MAX_GROUP_VALUES ) {
			return false;
		}
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) ) {
				return false;
			}
		}
		return true;
	}

	private static function choice_value_map( array $choices ): array {
		$offered = [];
		foreach ( $choices as $choice ) {
			if ( is_array( $choice ) && is_string( $choice['value'] ?? null ) ) {
				$offered[ $choice['value'] ] = true;
			} elseif ( is_string( $choice ) ) {
				$offered[ $choice ] = true;
			}
		}
		return $offered;
	}

	private static function copy_is_valid( $value, int $minimum, int $maximum ): bool {
		if ( ! is_string( $value ) || ! self::string_is_valid( $value ) || 1 === preg_match( self::MARKUP_PATTERN, $value ) ) {
			return false;
		}
		$length = self::character_length( $value );
		return $length >= $minimum && $length <= $maximum;
	}

	private static function string_is_valid( string $value ): bool {
		return 1 === preg_match( '//u', $value ) && ! str_contains( $value, "\0" );
	}

	private static function character_length( string $value ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $value, 'UTF-8' );
		}
		$count = preg_match_all( '/./us', $value, $matches );
		return false === $count ? PHP_INT_MAX : $count;
	}

	private static function is_map( $value ): bool {
		if ( ! is_array( $value ) || ( [] !== $value && array_is_list( $value ) ) ) {
			return false;
		}
		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_string( $key ) ) {
				return false;
			}
		}
		return true;
	}

	private static function only_keys( array $value, array $allowed ): bool {
		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				return false;
			}
		}
		return true;
	}

	private static function exact_keys( array $value, array $expected ): bool {
		if ( count( $value ) !== count( $expected ) ) {
			return false;
		}
		foreach ( $expected as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				return false;
			}
		}
		return self::only_keys( $value, $expected );
	}
}
