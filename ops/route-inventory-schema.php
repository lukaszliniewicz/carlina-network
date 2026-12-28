<?php
/**
 * Keep the declarative validation parts of a registered REST argument schema.
 *
 * Validation and sanitization callbacks are intentionally excluded: apart from
 * being non-serializable, callback names are implementation details rather than
 * request constraints. The depth and collection limits keep a malformed plugin
 * registration from making the export unbounded.
 *
 * @param mixed $schema Registered REST argument schema.
 * @param int   $depth  Current recursion depth.
 * @return array<string, mixed>
 */
function iarf_inventory_compact_argument_schema( $schema, $depth = 0 ) {
    if ( ! is_array( $schema ) ) {
        return [];
    }

    if ( $depth === 0 ) {
        // Preserve the original export contract and its deterministic key order.
        $compact = [
            'required' => ! empty( $schema['required'] ),
            'type'     => $schema['type'] ?? null,
        ];
    } else {
        $compact = [];
        foreach ( [ 'required', 'type' ] as $key ) {
            if ( array_key_exists( $key, $schema ) ) {
                $compact[ $key ] = $schema[ $key ];
            }
        }
    }

    $scalar_keys = [
        'enum',
        'minimum',
        'maximum',
        'exclusiveMinimum',
        'exclusiveMaximum',
        'minLength',
        'maxLength',
        'minItems',
        'maxItems',
        'uniqueItems',
        'minProperties',
        'maxProperties',
        'pattern',
        'format',
        'additionalProperties',
    ];
    $compact += array_intersect_key( $schema, array_flip( $scalar_keys ) );

    if ( $depth >= 7 ) {
        return $compact;
    }

    if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) {
        $compact['properties'] = [];
        foreach ( array_slice( $schema['properties'], 0, 80, true ) as $name => $property_schema ) {
            $compact['properties'][ (string) $name ] = iarf_inventory_compact_argument_schema(
                $property_schema,
                $depth + 1
            );
        }
    }

    if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
        $compact['items'] = iarf_inventory_compact_argument_schema( $schema['items'], $depth + 1 );
    }

    if ( isset( $schema['propertyNames'] ) && is_array( $schema['propertyNames'] ) ) {
        $compact['propertyNames'] = iarf_inventory_compact_argument_schema( $schema['propertyNames'], $depth + 1 );
    }
    if ( isset( $schema['patternProperties'] ) && is_array( $schema['patternProperties'] ) ) {
        $compact['patternProperties'] = [];
        foreach ( array_slice( $schema['patternProperties'], 0, 80, true ) as $pattern => $property_schema ) {
            $compact['patternProperties'][ (string) $pattern ] = iarf_inventory_compact_argument_schema( $property_schema, $depth + 1 );
        }
    }

    foreach ( [ 'oneOf', 'anyOf', 'allOf' ] as $composition ) {
        if ( empty( $schema[ $composition ] ) || ! is_array( $schema[ $composition ] ) ) {
            continue;
        }

        $compact[ $composition ] = [];
        foreach ( array_slice( $schema[ $composition ], 0, 12 ) as $child_schema ) {
            $compact[ $composition ][] = iarf_inventory_compact_argument_schema( $child_schema, $depth + 1 );
        }
    }

    if ( isset( $schema['required'] ) && is_array( $schema['required'] ) ) {
        $compact['required'] = array_values( $schema['required'] );
    }

    if ( isset( $schema['additionalProperties'] ) && is_array( $schema['additionalProperties'] ) ) {
        $compact['additionalProperties'] = iarf_inventory_compact_argument_schema(
            $schema['additionalProperties'],
            $depth + 1
        );
    }

    return $compact;
}
