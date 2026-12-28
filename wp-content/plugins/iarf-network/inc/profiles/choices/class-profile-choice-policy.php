<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../class-profile-value-errors.php';

/**
 * Validates choice extensions and projects their effective values onto fields.
 */
final class IARF_Profile_Choice_Policy {
	private const EXTENSION_KEYS = [ 'choice_source', 'choice_labels', 'presentation' ];
	private const POLICY_KEYS = [ 'enabled', 'archived', 'edit_contexts', 'validation', 'retired_choices', 'choice_source', 'choice_labels', 'presentation' ];
	private const EDITABLE_KINDS = [ 'text', 'textarea', 'phone', 'url', 'number', 'date', 'single_choice', 'multi_choice' ];
	private const CHOICE_KINDS = [ 'single_choice', 'multi_choice' ];
	private const WIDGETS = [ 'auto', 'select', 'searchable_select', 'tiles', 'checkboxes', 'chips' ];

	/** @return array<string,string> */
	public function validate( array $policy, int $configVersion = 2 ): array {
		$errors = [];
		if ( ! in_array( $configVersion, [ 1, 2 ], true ) ) {
			$errors['schema_version'] = 'Choice policy is invalid.';
		}
		foreach ( array_keys( $policy ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::POLICY_KEYS, true ) ) {
				$errors['policy'] = 'Choice policy is invalid.';
				return $errors;
			}
		}

		$has_extensions = $this->has_extensions( $policy );
		if ( 1 === $configVersion && $has_extensions ) {
			$errors['schema_version'] = 'Choice policy is invalid.';
		}
		if ( array_key_exists( 'choice_source', $policy ) && ! $this->choice_source_is_valid( $policy['choice_source'] ) ) {
			$errors['choice_source'] = 'Choice policy is invalid.';
		}
		if ( array_key_exists( 'choice_labels', $policy ) && ! $this->choice_labels_are_valid( $policy['choice_labels'] ) ) {
			$errors['choice_labels'] = 'Choice policy is invalid.';
		}
		if ( array_key_exists( 'presentation', $policy ) && ! $this->presentation_is_valid( $policy['presentation'] ) ) {
			$errors['presentation'] = 'Choice policy is invalid.';
		}
		return $errors;
	}

	/**
	 * Merge omitted extension properties from the current policy, then validate.
	 * Explicit null and empty values replace the stored extension.
	 *
	 * @return array|WP_Error
	 */
	public function normalize( array $policy, int $configVersion = 1, array $existingPolicy = [] ): array|WP_Error {
		foreach ( self::EXTENSION_KEYS as $key ) {
			if ( ! array_key_exists( $key, $policy ) && array_key_exists( $key, $existingPolicy ) ) {
				$policy[ $key ] = $existingPolicy[ $key ];
			}
		}

		if ( array_key_exists( 'presentation', $policy ) && is_array( $policy['presentation'] ) && [] !== $policy['presentation']
			&& is_array( $existingPolicy['presentation'] ?? null ) && [] !== $existingPolicy['presentation']
		) {
			$policy['presentation'] = array_replace( $existingPolicy['presentation'], $policy['presentation'] );
		}

		$errors = $this->validate( $policy, $configVersion );
		if ( [] !== $errors ) {
			return new WP_Error( 'profile_choice_policy_invalid', 'Choice policy is invalid.', [ 'status' => 400, 'errors' => $errors ] );
		}
		return $policy;
	}

	/**
	 * Apply a validated field policy, keeping storage values separate from labels.
	 *
	 * @return array|WP_Error
	 */
	public function apply( array $field, array $policy, IARF_Profile_Choice_Sources $sources ): array|WP_Error {
		$version = $this->has_extensions( $policy ) ? 2 : 1;
		$normalized = $this->normalize( $policy, $version );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}
		if ( ! $this->has_extensions( $normalized ) ) {
			return $field;
		}

		$kind = $field['kind'] ?? null;
		if ( ! is_string( $kind ) || ! in_array( $kind, self::EDITABLE_KINDS, true ) ) {
			return $this->incompatible_error();
		}

		$native_choices = $field['choices'] ?? [];
		if ( ! is_array( $native_choices ) || ! array_is_list( $native_choices ) ) {
			return $this->incompatible_error();
		}
		if ( in_array( $kind, self::CHOICE_KINDS, true ) && ! $this->native_choices_are_valid( $native_choices ) ) {
			return $this->incompatible_error();
		}

		$source = $normalized['choice_source'] ?? null;
		$effective_choices = [];
		$source_values = [];
		if ( null !== $source ) {
			if ( ! in_array( $kind, [ 'text', 'single_choice', 'multi_choice' ], true ) || ( array_key_exists( 'wp_user_key', $field ) && null !== $field['wp_user_key'] ) ) {
				return $this->incompatible_error();
			}
			$source_options = $this->source_options( $source, $sources );
			if ( is_wp_error( $source_options ) ) {
				return $source_options;
			}
			if ( in_array( $kind, self::CHOICE_KINDS, true ) ) {
				$native_by_value = [];
				foreach ( $native_choices as $choice ) {
					$native_by_value[ $choice['value'] ] = $choice;
				}
				$source_by_value = [];
				foreach ( $source_options as $option ) {
					$source_values[ $option['value'] ] = true;
					if ( ! array_key_exists( $option['value'], $native_by_value ) ) {
						continue;
					}
					$source_by_value[ $option['value'] ] = $option;
				}
				foreach ( $native_choices as $native_choice ) {
					$value = $native_choice['value'];
					if ( array_key_exists( $value, $source_by_value ) ) {
						$choice = $native_choice;
						$choice['label'] = $source_by_value[ $value ]['label'];
						$effective_choices[] = $choice;
					}
				}
			} else {
				foreach ( $source_options as $index => $option ) {
					$effective_choices[] = [
						'id' => 0,
						'value' => $option['value'],
						'label' => $option['label'],
						'order' => $index + 1,
						'is_default' => false,
					];
				}
			}
		} elseif ( in_array( $kind, self::CHOICE_KINDS, true ) ) {
			$effective_choices = $native_choices;
		}

		$labels = $this->label_map( $normalized['choice_labels'] ?? [] );
		$declared_values = [];
		foreach ( $effective_choices as &$choice ) {
			$value = $choice['value'] ?? null;
			$label = $choice['label'] ?? null;
			if ( ! is_string( $value ) || ! is_string( $label ) || '' === $value || '' === $label ) {
				unset( $choice );
				return $this->incompatible_error();
			}
			$declared_values[ $value ] = true;
			if ( array_key_exists( $value, $labels ) ) {
				$choice['label'] = $labels[ $value ];
			}
		}
		unset( $choice );
		foreach ( array_keys( $labels ) as $value ) {
			if ( ! array_key_exists( $value, $declared_values ) && ! array_key_exists( $value, $source_values ) ) {
				return $this->incompatible_error();
			}
		}

		$presentation = $normalized['presentation'] ?? null;
		$widget = is_array( $presentation ) ? ( $presentation['widget'] ?? 'auto' ) : 'auto';
		$retired = $normalized['retired_choices'] ?? [];
		if ( ! is_array( $retired ) || ! array_is_list( $retired ) ) {
			return $this->incompatible_error();
		}
		$available_count = 0;
		foreach ( $effective_choices as $choice ) {
			if ( ! in_array( $choice['value'], $retired, true ) ) {
				++$available_count;
			}
		}
		if ( ! $this->widget_is_compatible( $kind, $widget, $available_count > 0 ) ) {
			return $this->incompatible_error();
		}

		$field['policy'] = $normalized;
		$field['choices'] = $effective_choices;
		unset( $field['presentation'] );
		if ( is_array( $presentation ) && [] !== $presentation ) {
			$field['presentation'] = $presentation;
		}
		return $field;
	}

	/** @return string|null */
	public function value_error( array $field, mixed $value, string $context, array $currentValues = [] ): ?string {
		$kind = $field['kind'] ?? null;
		if ( ! is_string( $kind ) || ! in_array( $kind, [ 'text', ...self::CHOICE_KINDS ], true ) ) {
			return null;
		}
		$policy = $field['policy'] ?? [];
		if ( ! is_array( $policy ) ) {
			return IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
		}
		$version = $this->has_extensions( $policy ) ? 2 : 1;
		if ( [] !== $this->validate( $policy, $version ) ) {
			return IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
		}
		$source_backed = null !== ( $policy['choice_source'] ?? null );
		if ( ! in_array( $kind, self::CHOICE_KINDS, true ) && ! $source_backed ) {
			return null;
		}

		$choices = $field['choices'] ?? null;
		if ( ! is_array( $choices ) || ! array_is_list( $choices ) ) {
			return IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
		}
		$allowed = [];
		foreach ( $choices as $choice ) {
			if ( ! is_array( $choice ) || ! is_string( $choice['value'] ?? null ) || '' === $choice['value'] || isset( $allowed[ $choice['value'] ] ) ) {
				return IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
			}
			$allowed[ $choice['value'] ] = true;
		}

		$retired = $policy['retired_choices'] ?? [];
		if ( ! is_array( $retired ) || ! array_is_list( $retired ) ) {
			return IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
		}
		foreach ( $retired as $retired_value ) {
			if ( ! is_string( $retired_value ) || '' === $retired_value || ( 'text' !== $kind && ! array_key_exists( $retired_value, $allowed ) ) ) {
				return IARF_Profile_Value_Errors::FIELD_UNAVAILABLE;
			}
		}

		if ( ( 'single_choice' === $kind || 'text' === $kind ) && ! is_string( $value ) ) {
			return IARF_Profile_Value_Errors::OPTION_INVALID;
		}
		if ( 'multi_choice' === $kind && ( ! is_array( $value ) || ! array_is_list( $value ) ) ) {
			return IARF_Profile_Value_Errors::OPTION_INVALID;
		}
		$submitted = 'multi_choice' === $kind ? $value : ( '' === trim( $value ) ? [] : [ $value ] );
		foreach ( $submitted as $selected ) {
			if ( ! is_string( $selected ) || '' === $selected ) {
				return IARF_Profile_Value_Errors::OPTION_INVALID;
			}
			if ( array_key_exists( $selected, $allowed ) && ! in_array( $selected, $retired, true ) ) {
				continue;
			}
			if ( ! in_array( $context, [ 'profile', 'admin' ], true ) || ! $this->current_selection_contains( $field['field_key'] ?? '', $kind, $selected, $allowed, $currentValues ) ) {
				return IARF_Profile_Value_Errors::OPTION_INVALID;
			}
		}
		return null;
	}

	/** Return whether a compiled widget fits the backend field kind and choices. */
	public function widget_is_compatible( string $kind, string $widget, bool $hasChoices ): bool {
		if ( ! in_array( $kind, self::EDITABLE_KINDS, true ) || ! in_array( $widget, self::WIDGETS, true ) ) {
			return false;
		}
		if ( 'auto' === $widget ) {
			return true;
		}
		if ( ! $hasChoices ) {
			return false;
		}
		if ( 'checkboxes' === $widget || 'chips' === $widget ) {
			return 'multi_choice' === $kind;
		}
		if ( 'searchable_select' === $widget ) {
			return 'single_choice' === $kind || 'text' === $kind;
		}
		if ( 'select' === $widget ) {
			return in_array( $kind, self::CHOICE_KINDS, true ) || 'text' === $kind;
		}
		return in_array( $kind, self::CHOICE_KINDS, true ) || 'text' === $kind;
	}

	private function choice_source_is_valid( $source ): bool {
		if ( null === $source ) {
			return true;
		}
		if ( ! is_array( $source ) || [] === $source || array_is_list( $source ) || ! $this->only_keys( $source, [ 'kind', 'key', 'options' ] ) || ! is_string( $source['kind'] ?? null ) ) {
			return false;
		}
		if ( 'catalogue' === $source['kind'] ) {
			return $this->exact_keys( $source, [ 'kind', 'key' ] ) && is_string( $source['key'] ) && 1 === preg_match( '/\A[a-z][a-z0-9_.-]{0,63}\z/D', $source['key'] );
		}
		if ( 'fixed' !== $source['kind'] || ! $this->exact_keys( $source, [ 'kind', 'options' ] ) || ! is_array( $source['options'] ) || ! array_is_list( $source['options'] ) || count( $source['options'] ) < 1 || count( $source['options'] ) > 1000 ) {
			return false;
		}
		$seen = [];
		foreach ( $source['options'] as $option ) {
			if ( ! is_array( $option ) || ! $this->exact_keys( $option, [ 'value', 'label' ] ) || ! $this->valid_text( $option['value'] ) || ! $this->valid_text( $option['label'] ) || isset( $seen[ $option['value'] ] ) ) {
				return false;
			}
			$seen[ $option['value'] ] = true;
		}
		return true;
	}

	private function choice_labels_are_valid( $labels ): bool {
		if ( null === $labels ) {
			return true;
		}
		if ( ! is_array( $labels ) || ! array_is_list( $labels ) || count( $labels ) > 1000 ) {
			return false;
		}
		$seen = [];
		foreach ( $labels as $entry ) {
			if ( ! is_array( $entry ) || ! $this->exact_keys( $entry, [ 'value', 'label' ] ) || ! $this->valid_text( $entry['value'] ) || ! $this->valid_text( $entry['label'] ) || isset( $seen[ $entry['value'] ] ) ) {
				return false;
			}
			$seen[ $entry['value'] ] = true;
		}
		return true;
	}

	private function presentation_is_valid( $presentation ): bool {
		if ( null === $presentation || [] === $presentation ) {
			return true;
		}
		return is_array( $presentation ) && ! array_is_list( $presentation )
			&& $this->only_keys( $presentation, [ 'widget', 'width' ] )
			&& ( ! array_key_exists( 'widget', $presentation ) || ( is_string( $presentation['widget'] ) && in_array( $presentation['widget'], self::WIDGETS, true ) ) )
			&& ( ! array_key_exists( 'width', $presentation ) || ( is_string( $presentation['width'] ) && in_array( $presentation['width'], [ 'full', 'half' ], true ) ) );
	}

	private function source_options( array $source, IARF_Profile_Choice_Sources $sources ): array|WP_Error {
		if ( 'fixed' === ( $source['kind'] ?? null ) ) {
			return $source['options'];
		}
		return $sources->resolve( $source['key'] );
	}

	private function native_choices_are_valid( array $choices ): bool {
		if ( ! array_is_list( $choices ) || count( $choices ) > 1000 ) {
			return false;
		}
		$seen = [];
		foreach ( $choices as $choice ) {
			if ( ! is_array( $choice ) || ! is_string( $choice['value'] ?? null ) || '' === $choice['value'] || ! is_string( $choice['label'] ?? null ) || '' === $choice['label'] || ! is_int( $choice['id'] ?? null ) || $choice['id'] < 0 || isset( $seen[ $choice['value'] ] ) ) {
				return false;
			}
			$seen[ $choice['value'] ] = true;
		}
		return true;
	}

	private function label_map( $labels ): array {
		if ( null === $labels || ! is_array( $labels ) ) {
			return [];
		}
		$output = [];
		foreach ( $labels as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['value'] ?? null ) && is_string( $entry['label'] ?? null ) ) {
				$output[ $entry['value'] ] = $entry['label'];
			}
		}
		return $output;
	}

	private function current_selection_contains( string $fieldKey, string $kind, string $choice, array $allowed, array $currentValues ): bool {
		if ( '' === $fieldKey || ( [] !== $currentValues && array_is_list( $currentValues ) ) ) {
			return false;
		}
		foreach ( array_keys( $currentValues ) as $key ) {
			if ( ! is_string( $key ) ) {
				return false;
			}
		}
		if ( ! array_key_exists( $fieldKey, $currentValues ) ) {
			return false;
		}
		$current = $currentValues[ $fieldKey ];
		if ( 'multi_choice' === $kind ) {
			if ( ! is_array( $current ) || ! array_is_list( $current ) ) {
				return false;
			}
			$currentChoices = $current;
		} else {
			if ( ! is_string( $current ) ) {
				return false;
			}
			$currentChoices = '' === trim( $current ) ? [] : [ $current ];
		}
		foreach ( $currentChoices as $currentChoice ) {
			if ( ! is_string( $currentChoice ) || ( 'text' !== $kind && ! array_key_exists( $currentChoice, $allowed ) ) ) {
				return false;
			}
		}
		return in_array( $choice, $currentChoices, true );
	}

	private function valid_text( $value ): bool {
		if ( ! is_string( $value ) || '' === $value || 1 !== preg_match( '//u', $value ) || str_contains( $value, "\0" ) ) {
			return false;
		}
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : preg_match_all( '/./us', $value, $matches );
		return false !== $length && $length <= 200;
	}

	private function exact_keys( array $value, array $expected ): bool {
		$actual = array_keys( $value );
		sort( $actual, SORT_STRING );
		sort( $expected, SORT_STRING );
		return $actual === $expected;
	}

	private function only_keys( array $value, array $allowed ): bool {
		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				return false;
			}
		}
		return true;
	}

	private function has_extensions( array $policy ): bool {
		foreach ( self::EXTENSION_KEYS as $key ) {
			if ( array_key_exists( $key, $policy ) ) {
				return true;
			}
		}
		return false;
	}

	private function incompatible_error(): WP_Error {
		return new WP_Error( 'profile_configuration_incompatible', 'Profile field configuration is incompatible.', [ 'status' => 400 ] );
	}
}
