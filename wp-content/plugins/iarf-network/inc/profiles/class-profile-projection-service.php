<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-label-localiser.php';

/**
 * Adds catalogue identity and editing metadata to already-visible profile groups.
 */
final class IARF_Profile_Projection_Service {
	private const SUPPORTED_KINDS = [ 'text', 'textarea', 'phone', 'url', 'number', 'date', 'single_choice', 'multi_choice' ];
	private const UNAVAILABLE_MESSAGE = 'Profile fields are unavailable. Please reload the profile.';

	private IARF_Profile_Field_Catalogue $catalogue;
	private ?IARF_Profile_Label_Localiser $localiser;

	/**
	 * @param IARF_Profile_Label_Localiser|null $localiser Labels in the reader's language; the request's when null.
	 */
	public function __construct( IARF_Profile_Field_Catalogue $catalogue, ?IARF_Profile_Label_Localiser $localiser = null ) {
		$this->catalogue = $catalogue;
		$this->localiser = $localiser;
	}

	/**
	 * Decorate the viewer-scoped profile fields without retrieving member values.
	 *
	 * An archived field is retired: its stored values stay, administrators still
	 * see it, and it is left out for the member and for other readers.
	 *
	 * @return array|WP_Error
	 */
	public function project_visible_groups( array $groups, int $owner_id, string $context ): array|WP_Error {
		if ( $owner_id <= 0 || ! in_array( $context, [ 'public', 'profile', 'admin' ], true ) || ! array_is_list( $groups ) ) {
			return $this->unavailable();
		}

		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || ! is_array( $group['fields'] ?? null ) || ! array_is_list( $group['fields'] ) ) {
				return $this->unavailable();
			}
			foreach ( $group['fields'] as $field ) {
				if ( ! is_array( $field ) || ! is_int( $field['id'] ?? null ) || $field['id'] <= 0 ) {
					return $this->unavailable();
				}
			}
		}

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

		$fields_by_id = [];
		$semantics_managed = false;
		foreach ( $snapshot['fields'] as $field_key => $definition ) {
			$source = is_array( $definition ) ? ( $definition['source'] ?? null ) : null;
			$field_id = is_array( $source ) ? ( $source['field_id'] ?? null ) : null;
			if ( ! is_string( $field_key ) || ! is_array( $definition ) || ! is_array( $source ) || 'buddypress' !== ( $source['provider'] ?? null ) || ! is_int( $field_id ) || $field_id <= 0 || array_key_exists( $field_id, $fields_by_id ) ) {
				return $this->unavailable();
			}
			$fields_by_id[ $field_id ] = [ 'field_key' => $field_key, 'definition' => $definition ];
			$semantics_managed = $semantics_managed || null !== ( $definition['semantic_role'] ?? null );
		}

		$localiser = $this->localiser ?? IARF_Profile_Label_Localiser::for_request();
		$decorated_groups = $groups;
		foreach ( $decorated_groups as $group_index => $group ) {
			if ( is_string( $group['name'] ?? null ) ) {
				$decorated_groups[ $group_index ]['name'] = $localiser->text( $group['name'] );
			}
			foreach ( $group['fields'] as $field_index => $field ) {
				$field_id = $field['id'];
				if ( ! array_key_exists( $field_id, $fields_by_id ) ) {
					$field['field_key'] = null;
					$field['semantic_role'] = null;
					$field['value_kind'] = null;
					if ( 'public' !== $context ) {
						$field['editable'] = false;
					}
					$decorated_groups[ $group_index ]['fields'][ $field_index ] = $field;
					continue;
				}

				$catalogue_field = $fields_by_id[ $field_id ]['definition'];
				if ( 'admin' !== $context && true === ( is_array( $catalogue_field['policy'] ?? null ) ? ( $catalogue_field['policy']['archived'] ?? null ) : null ) ) {
					unset( $decorated_groups[ $group_index ]['fields'][ $field_index ] );
					continue;
				}
				$semantic_role = $catalogue_field['semantic_role'] ?? null;
				if ( null !== $semantic_role && ! is_string( $semantic_role ) ) {
					return $this->unavailable();
				}
				$kind = $catalogue_field['kind'] ?? null;
				$value_kind = is_string( $kind ) && in_array( $kind, self::SUPPORTED_KINDS, true ) ? $kind : null;
				$field['field_key'] = $fields_by_id[ $field_id ]['field_key'];
				$field['semantic_role'] = $semantic_role;
				$field['value_kind'] = $value_kind;
				// Without bound roles the app finds fields by their English names, so those stay as stored.
				foreach ( $semantics_managed ? [ 'name', 'description' ] : [ 'description' ] as $label_key ) {
					if ( is_string( $field[ $label_key ] ?? null ) ) {
						$field[ $label_key ] = $localiser->text( $field[ $label_key ] );
					}
				}
				// Stored values stay authoritative; the reader's labels are an extra, display-only key.
				$display_value = $localiser->display_value( $field['value'] ?? null, $catalogue_field );
				if ( null !== $display_value ) {
					$field['display_value'] = $display_value;
				}

				if ( 'public' !== $context ) {
					$policy = $catalogue_field['policy'] ?? null;
					$validation = is_array( $policy ) ? ( $policy['validation'] ?? null ) : null;
					$retired_choices = is_array( $policy ) ? ( $policy['retired_choices'] ?? [] ) : null;
					$choices = $catalogue_field['choices'] ?? null;
					if ( ! is_array( $policy ) || ! is_bool( $policy['archived'] ?? null ) || ! is_array( $validation ) || ! is_array( $retired_choices ) || ! array_is_list( $retired_choices ) || ! is_array( $choices ) || ! array_is_list( $choices ) ) {
						return $this->unavailable();
					}
					foreach ( $retired_choices as $retired_choice ) {
						if ( ! is_string( $retired_choice ) ) {
							return $this->unavailable();
						}
					}

					$options = [];
					foreach ( $choices as $choice ) {
						if ( ! is_array( $choice ) || ! is_int( $choice['id'] ?? null ) || $choice['id'] < 0 || ! is_string( $choice['value'] ?? null ) || '' === $choice['value'] || ! is_string( $choice['label'] ?? null ) || '' === $choice['label'] ) {
							return $this->unavailable();
						}
						$label = $localiser->choice_label( $choice['value'], $catalogue_field ) ?? $choice['label'];
						$option = [ 'id' => $choice['id'], 'name' => $label ];
						if ( 0 === $choice['id'] || $choice['value'] !== $label ) {
							$option['value'] = $choice['value'];
						}
						$options[] = $option;
					}

					try {
						$editable = $this->catalogue->allows_edit( $catalogue_field, $context, $owner_id );
						$applicable = $this->catalogue->is_applicable( $catalogue_field, $owner_id );
					} catch ( Throwable $error ) {
						return $this->unavailable();
					}
					$field['editable'] = $editable;
					$field['archived'] = $policy['archived'];
					$field['applicable'] = $applicable;
					$field['validation'] = $validation;
					$field['retired_choices'] = $retired_choices;
					$field['options'] = $options;
					$presentation = $catalogue_field['presentation'] ?? null;
					if ( null !== $presentation && [] !== $presentation ) {
						if ( ! is_array( $presentation ) || ( [] !== array_diff( array_keys( $presentation ), [ 'widget', 'width' ] ) )
							|| ( array_key_exists( 'widget', $presentation ) && ( ! is_string( $presentation['widget'] ) || ! in_array( $presentation['widget'], [ 'auto', 'select', 'searchable_select', 'tiles', 'checkboxes', 'chips' ], true ) ) )
							|| ( array_key_exists( 'width', $presentation ) && ( ! is_string( $presentation['width'] ) || ! in_array( $presentation['width'], [ 'full', 'half' ], true ) ) )
						) {
							return $this->unavailable();
						}
						$field['presentation'] = $presentation;
					}
				}
				$decorated_groups[ $group_index ]['fields'][ $field_index ] = $field;
			}
			if ( [] === $decorated_groups[ $group_index ]['fields'] && [] !== $group['fields'] ) {
				unset( $decorated_groups[ $group_index ] );
				continue;
			}
			$decorated_groups[ $group_index ]['fields'] = array_values( $decorated_groups[ $group_index ]['fields'] );
		}

		return [
			'groups' => array_values( $decorated_groups ),
			'catalogue_revision' => $snapshot['catalogue_revision'],
			'native_signature' => $snapshot['native_signature'],
			'semantics_managed' => $semantics_managed,
		];
	}

	private function unavailable(): WP_Error {
		return new WP_Error( 'profile_projection_unavailable', self::UNAVAILABLE_MESSAGE, [ 'status' => 503 ] );
	}
}
