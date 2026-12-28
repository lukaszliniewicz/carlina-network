<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Single policy for deciding whether a Library item may become an LMS
 * course.  This consumes only the normalized REST response; it deliberately
 * has no dependency on the Library's tables or implementation classes.
 */
final class IARF_LMS_Library_Import_Eligibility {
    public const ERROR_CODE = 'library_item_not_importable';
    public const SUPPORTED_TYPES = [ 'course', 'webinar', 'event-recording' ];

    /**
     * Return a structured decision so candidate discovery and direct import
     * can share exactly the same content policy.
     */
    public function assess( $item, $mapped_ids = [], $context = 'direct' ) {
        $normalized = $this->normalize_item( $item );
        if ( null === $normalized ) {
            return $this->rejection( 'malformed_item' );
        }

        $item_id = $this->positive_id( $normalized['id'] ?? 0 );
        if ( $item_id < 1 ) {
            return $this->rejection( 'invalid_library_item_id' );
        }

        if ( $this->is_mapped( $item_id, $mapped_ids ) ) {
            return $this->rejection( 'already_imported', 409, $item_id, $normalized );
        }

        $type_slug = $this->item_type_slug( $normalized );
        if ( ! in_array( $type_slug, self::SUPPORTED_TYPES, true ) ) {
            return $this->rejection( 'unsupported_type', 400, $item_id, $normalized );
        }
        // The current Library edit contract exposes the canonical type under
        // terms.type rather than as type_slug.  Give downstream import code one
        // normalized field regardless of which public contract shape supplied
        // it; this is taxonomy normalization, not a guessed type.
        $normalized['type_slug'] = $type_slug;

        // Publication must be explicit in this normalized decision. Candidate
        // discovery receives it from the filtered public route; direct import
        // copies it only from the exact public-list proof, never from edit data.
        $status = $this->scalar_string( $normalized['status'] ?? null );
        if ( '' === $status || ! in_array( $status, [ 'publish', 'published' ], true ) ) {
            return $this->rejection( 'not_published', 400, $item_id, $normalized );
        }

        // Missing recommendation metadata is retained for legacy Library
        // records.  When present, every truthy value is a recommendation and
        // therefore must never cross into the delivery LMS.
        if ( array_key_exists( 'is_recommendation', $normalized ) && $this->is_truthy( $normalized['is_recommendation'] ) ) {
            return $this->rejection( 'recommendation', 400, $item_id, $normalized );
        }

        $visibility = $this->visibility_decision( $normalized );
        if ( ! empty( $visibility['rejected'] ) ) {
            return $this->rejection( $visibility['reason'], 400, $item_id, $normalized );
        }

        $title = $normalized['title'] ?? null;
        if ( ! is_scalar( $title ) || '' === trim( (string) $title ) ) {
            return $this->rejection( 'missing_title', 400, $item_id, $normalized );
        }

        // The importer can safely handle an absent structure/material list,
        // but a supplied non-list value is not a canonical importer payload.
        foreach ( [ 'structure', 'auxiliary' ] as $list_field ) {
            if ( array_key_exists( $list_field, $normalized ) && null !== $normalized[ $list_field ] && ! is_array( $normalized[ $list_field ] ) ) {
                return $this->rejection( 'malformed_' . $list_field, 400, $item_id, $normalized );
            }
        }

        return [
            'eligible' => true,
            'reason' => 'eligible',
            'status' => 200,
            'library_item_id' => $item_id,
            'item' => $normalized,
            'context' => (string) $context,
        ];
    }

    /**
     * Convert REST response objects and nested objects to importer-safe
     * associative arrays. Scalars are preserved; invalid root shapes return
     * null rather than being guessed into a valid item.
     */
    public function normalize_item( $item ) {
        if ( is_object( $item ) ) {
            $item = get_object_vars( $item );
        }
        if ( ! is_array( $item ) ) {
            return null;
        }

        return $this->normalize_value( $item );
    }

    /**
     * Normalize a list response while tolerating a single associative item
     * returned by a legacy endpoint.
     */
    public function normalize_items( $items ) {
        if ( is_object( $items ) ) {
            $items = get_object_vars( $items );
        }
        if ( ! is_array( $items ) ) {
            return [];
        }

        if ( array_key_exists( 'id', $items ) || array_key_exists( 'title', $items ) ) {
            $items = [ $items ];
        }

        $normalized_items = [];
        foreach ( $items as $item ) {
            $normalized = $this->normalize_item( $item );
            if ( null !== $normalized ) {
                $normalized_items[] = $normalized;
            }
        }
        return $normalized_items;
    }

    /**
     * Dispatch a public Library read under the same principal as an anonymous
     * catalogue visitor.  Internal REST requests otherwise inherit the current
     * manager, which would make candidate eligibility actor-dependent.
     */
    public function do_anonymous_request( $request ) {
        $previous_user_id = 0;
        $switched_user = false;
        try {
            if ( function_exists( 'get_current_user_id' ) && function_exists( 'wp_set_current_user' ) ) {
                $previous_user_id = (int) get_current_user_id();
                if ( $previous_user_id > 0 ) {
                    wp_set_current_user( 0 );
                    $switched_user = true;
                }
            }
            return rest_do_request( $request );
        } finally {
            if ( $switched_user ) wp_set_current_user( $previous_user_id );
        }
    }

    /** Return a stable explicit REST error for a rejected item decision. */
    public function to_error( $decision ) {
        $decision = is_array( $decision ) ? $decision : [];
        $reason = (string) ( $decision['reason'] ?? 'malformed_item' );
        $status = (int) ( $decision['status'] ?? 400 );
        if ( $status < 400 ) $status = 400;

        return new WP_Error(
            self::ERROR_CODE,
            'The selected Library item is not eligible for LMS import.',
            [
                'status' => $status,
                'reason' => $reason,
                'library_item_id' => (int) ( $decision['library_item_id'] ?? 0 ),
            ]
        );
    }

    /** Build a structured rejection for callers that have no item payload. */
    public function rejected( $reason, $library_item_id = 0, $status = 400 ) {
        return $this->rejection( $reason, $status, $library_item_id );
    }

    /** Normalize positive numeric Library IDs without accepting booleans or junk strings. */
    public function positive_id( $value ) {
        if ( is_bool( $value ) || null === $value ) {
            return 0;
        }
        if ( is_int( $value ) ) {
            return $value > 0 ? $value : 0;
        }
        if ( is_float( $value ) ) {
            return $value > 0 && floor( $value ) === $value ? (int) $value : 0;
        }
        if ( ! is_string( $value ) ) {
            return 0;
        }

        $value = trim( $value );
        if ( '' === $value || ! preg_match( '/^\d+$/', $value ) ) {
            return 0;
        }
        $id = (int) $value;
        return $id > 0 ? $id : 0;
    }

    private function rejection( $reason, $status = 400, $item_id = 0, $item = null ) {
        return [
            'eligible' => false,
            'reason' => (string) $reason,
            'status' => (int) $status,
            'library_item_id' => $this->positive_id( $item_id ),
            'item' => $item,
        ];
    }

    private function normalize_value( $value ) {
        if ( is_object( $value ) ) {
            $value = get_object_vars( $value );
        }
        if ( is_array( $value ) ) {
            $normalized = [];
            foreach ( $value as $key => $nested ) {
                $normalized[ $key ] = $this->normalize_value( $nested );
            }
            return $normalized;
        }
        return $value;
    }

    private function scalar_string( $value ) {
        return is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
    }

    private function item_type_slug( array $item ) {
        $direct = $this->scalar_string( $item['type_slug'] ?? null );
        if ( '' !== $direct ) return $direct;

        $types = $item['terms']['type'] ?? null;
        if ( ! is_array( $types ) ) return '';
        foreach ( $types as $type ) {
            if ( is_object( $type ) ) $type = get_object_vars( $type );
            if ( ! is_array( $type ) ) continue;
            $slug = $this->scalar_string( $type['slug'] ?? null );
            if ( '' !== $slug ) return $slug;
        }
        return '';
    }

    private function is_truthy( $value ) {
        if ( is_bool( $value ) ) return $value;
        if ( null === $value ) return false;
        if ( is_int( $value ) || is_float( $value ) ) return 0 != $value;
        if ( is_string( $value ) ) {
            $value = strtolower( trim( $value ) );
            if ( in_array( $value, [ '', '0', 'false', 'no', 'off', 'null' ], true ) ) return false;
            if ( in_array( $value, [ '1', 'true', 'yes', 'on' ], true ) ) return true;
            return true;
        }
        return ! empty( $value );
    }

    private function visibility_decision( array $item ) {
        foreach ( [ 'is_unlisted', 'unlisted', 'is_hidden', 'hidden', 'is_private', 'private' ] as $boolean_field ) {
            if ( array_key_exists( $boolean_field, $item ) && $this->is_truthy( $item[ $boolean_field ] ) ) {
                return [ 'rejected' => true, 'reason' => 'not_public' ];
            }
        }

        foreach ( [ 'visibility', 'visibility_status', 'discoverability' ] as $visibility_field ) {
            if ( ! array_key_exists( $visibility_field, $item ) ) continue;
            $value = $this->scalar_string( $item[ $visibility_field ] );
            if ( ! in_array( $value, [ 'public', 'discoverable', 'visible', 'published' ], true ) ) {
                return [ 'rejected' => true, 'reason' => 'not_public' ];
            }
        }

        foreach ( [ 'is_public', 'public', 'discoverable', 'is_discoverable' ] as $boolean_field ) {
            if ( array_key_exists( $boolean_field, $item ) && ! $this->is_truthy( $item[ $boolean_field ] ) ) {
                return [ 'rejected' => true, 'reason' => 'not_public' ];
            }
        }

        return [ 'rejected' => false, 'reason' => 'public_or_unspecified' ];
    }

    private function is_mapped( $item_id, $mapped_ids ) {
        foreach ( (array) $mapped_ids as $mapped ) {
            if ( is_object( $mapped ) ) $mapped = get_object_vars( $mapped );
            if ( is_array( $mapped ) ) {
                $mapped = $mapped['library_item_id'] ?? $mapped['id'] ?? 0;
            }
            $mapped_id = $this->positive_id( $mapped );
            if ( $mapped_id === (int) $item_id ) return true;
        }
        return false;
    }
}
