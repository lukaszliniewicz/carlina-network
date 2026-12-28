<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Closed REST shapes; the domain validator additionally checks bindings and policy. */
final class IARF_Directory_Request_Schemas {
	public static function composition(): array {
		$text = [ 'type' => 'string', 'maxLength' => 200 ];
		$key = [ 'type' => 'string', 'pattern' => '^[a-z][a-z0-9_.-]{1,127}$' ];
		$icon = [ 'type' => 'string', 'enum' => IARF_Directory_Configuration::ICONS ];
		$field = [ 'field_key' => $key, 'label' => $text ];
		$list = static fn( array $item, int $max ): array => [ 'type' => 'array', 'maxItems' => $max, 'items' => $item ];
		$object = static fn( array $properties ): array => [ 'type' => 'object', 'properties' => $properties, 'required' => array_keys( $properties ), 'additionalProperties' => false ];
		return $object( [
			'schema_version' => [ 'type' => 'integer', 'enum' => [ 1 ] ],
			'filters' => $list( $object( $field ), 12 ),
			'details' => $list( $object( $field + [ 'icon' => $icon ] ), 12 ),
			'summary_field' => [ 'type' => [ 'string', 'null' ], 'pattern' => '^[a-z][a-z0-9_.-]{1,127}$' ],
			'member_types' => $list( $object( [ 'slug' => [ 'type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9_-]*$', 'minLength' => 1, 'maxLength' => 200 ], 'label' => $text ] ), 30 ),
			'defaults' => $object( [ 'sort' => [ 'type' => 'string', 'enum' => [ 'active', 'newest', 'alphabetical' ] ], 'view' => [ 'type' => 'string', 'enum' => [ 'grid', 'list' ] ] ] ),
			'value_rules' => $list( $object( [
				'field_key' => $key,
				'excluded_values' => $list( $text + [ 'minLength' => 1 ], 100 ),
				'labels' => $list( $object( [ 'value' => $text + [ 'minLength' => 1 ], 'label' => $text + [ 'minLength' => 1 ] ] ), 100 ),
				'badges' => $list( $object( [ 'value' => $text + [ 'minLength' => 1 ], 'id' => [ 'type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9_-]{0,63}$' ], 'label' => $text + [ 'minLength' => 1 ], 'icon' => $icon ] ), 100 ),
			] ), 100 ),
		] );
	}

	public static function admin_args( bool $save ): array {
		$hash = [ 'type' => 'string', 'required' => true, 'pattern' => '^[a-f0-9]{64}$' ];
		$composition = self::composition();
		$required_properties = $composition['required'];
		$composition['required'] = true;
		$composition['allOf'] = [ [ 'type' => 'object', 'required' => $required_properties ] ];
		$args = [ 'composition' => $composition, 'configuration_revision' => $hash, 'native_signature' => $hash ];
		if ( $save ) $args['impact_token'] = $hash;
		return $args;
	}

	public static function member_args(): array {
		return [
			'page' => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
			'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ],
			'sort' => [ 'type' => 'string', 'enum' => [ 'active', 'newest', 'alphabetical' ] ],
			'search' => [ 'type' => 'string', 'maxLength' => 200 ],
			'member_type' => [ 'type' => 'string', 'maxLength' => 200 ],
			'filters' => [ 'type' => 'object', 'maxProperties' => 12, 'additionalProperties' => [ 'anyOf' => [
				[ 'type' => 'string', 'maxLength' => 200 ],
				[ 'type' => 'array', 'maxItems' => 20, 'items' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ] ],
			] ] ],
			'include' => [ 'type' => 'string', 'enum' => [ 'schema' ] ],
		];
	}
}
