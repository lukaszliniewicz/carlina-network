<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Resolve only the image frozen into the active published LMS snapshot bound to a Calendar event. */
final class IARF_LMS_Published_Calendar_Image_Service {
    /** Published snapshots read for the calendar listing being built, keyed by course id; null outside one. */
    private static $listing_snapshots = null;

    /**
     * Read the published snapshot of each LMS course in a calendar listing once,
     * before the listing resolves its events. A course whose read fails is left
     * unread, so its events still fail closed through the ordinary read.
     *
     * @param iterable $events Events of the listing.
     */
    public static function remember_listing_snapshots( $events ) {
        self::$listing_snapshots = array();
        if ( ! class_exists( 'IARF_LMS_Published_Snapshot_Reader' ) ) return;
        $course_ids = array();
        foreach ( (array) $events as $event ) {
            if ( 'iarf_lms' !== (string) self::event_value( $event, 'source_type' ) ) continue;
            $course_id = self::positive_id( self::event_value( $event, 'source_id' ) );
            if ( $course_id > 0 ) $course_ids[ $course_id ] = true;
        }
        foreach ( array_keys( $course_ids ) as $course_id ) {
            try {
                self::$listing_snapshots[ $course_id ] = ( new IARF_LMS_Published_Snapshot_Reader() )->get( $course_id );
            } catch ( Throwable $error ) {
                unset( $error );
            }
        }
    }

    /** Ends the listing's snapshot memo, so later resolutions in this process read again. */
    public static function forget_listing_snapshots() {
        self::$listing_snapshots = null;
    }

    /** The course's published snapshot: the listing's copy when one was read, else a fresh read. */
    private static function snapshot_for_course( $course_id ) {
        if ( is_array( self::$listing_snapshots ) && array_key_exists( $course_id, self::$listing_snapshots ) ) {
            return self::$listing_snapshots[ $course_id ];
        }
        return ( new IARF_LMS_Published_Snapshot_Reader() )->get( $course_id );
    }

    /**
     * Resolve a public image for an event whose current source tuple is bound to a published LMS item.
     *
     * @param mixed $event Calendar event object or associative array.
     * @return array|null Null for non-LMS, unbound, inactive, or invalid published events.
     */
    public static function resolve_bound_event( $event ) {
        $event_id = self::positive_id( self::event_value( $event, 'id' ) );
        $source_type = (string) self::event_value( $event, 'source_type' );
        $course_id = self::positive_id( self::event_value( $event, 'source_id' ) );
        $item_id = self::positive_id( self::event_value( $event, 'source_sub_id' ) );

        if ( 'iarf_lms' !== $source_type || $event_id < 1 || $course_id < 1 || $item_id < 1 ) {
            return null;
        }
        if ( ! class_exists( 'IARF_LMS_Published_Snapshot_Reader' ) ) return null;

        try {
            $snapshot = self::snapshot_for_course( $course_id );
        } catch ( Throwable $error ) {
            return null;
        }

        $parent_event_id = self::positive_id( self::event_value( $event, 'parent_id' ) );
        $bound = self::bound_published_item( $snapshot, $course_id, $item_id, $event_id, $parent_event_id );
        if ( ! $bound ) return null;

        $image = self::resolve_snapshot_image( $bound['course'], $bound['item'] );
        if ( ! is_array( $image ) || empty( $image['review_required'] ) ) return $image;
        // A positive immutable attachment binding takes precedence even when
        // its public projection is unavailable; do not replace it from the event.
        if ( self::positive_id( $bound['item']['image_attachment_id'] ?? 0 ) > 0
            || self::positive_id( $bound['course']['image_attachment_id'] ?? 0 ) > 0
        ) {
            return $image;
        }

        // Retain an existing event image only when the immutable published URL
        // independently proves that exact attachment family and current public access.
        $event_image_id = self::positive_id( self::event_value( $event, 'image_id' ) );
        if ( $event_image_id < 1 ) return $image;

        foreach ( [ $bound['item']['image_url'] ?? '', $bound['course']['image_url'] ?? '' ] as $legacy_url ) {
            if ( ! is_string( $legacy_url ) || '' === trim( $legacy_url )
                || ! self::legacy_url_matches_attachment_family( $legacy_url, $event_image_id )
            ) {
                continue;
            }

            $existing = self::resolve_attachment( $event_image_id );
            if ( is_array( $existing ) ) return $existing;
        }

        return $image;
    }

    /** Resolve candidate image values through current public delivery authority. */
    public static function resolve_snapshot_image( array $course, array $item ) {
        $attachment_ids = [
            self::positive_id( $item['image_attachment_id'] ?? 0 ),
            self::positive_id( $course['image_attachment_id'] ?? 0 ),
        ];
        $has_attachment_binding = false;
        foreach ( $attachment_ids as $attachment_id ) {
            if ( $attachment_id < 1 ) continue;
            $has_attachment_binding = true;
            $image = self::resolve_attachment( $attachment_id );
            if ( is_array( $image ) ) return $image;
        }

        $legacy_urls = [
            (string) ( $item['image_url'] ?? '' ),
            (string) ( $course['image_url'] ?? '' ),
        ];
        $has_legacy_reference = false;
        foreach ( $legacy_urls as $legacy_url ) {
            if ( '' !== trim( $legacy_url ) ) $has_legacy_reference = true;
            $attachment_id = self::legacy_upload_attachment_id( $legacy_url );
            if ( $attachment_id < 1 ) {
                // The item's URL still outranks the course's: try its Library
                // cover before moving on to the next candidate.
                $cover = self::resolve_library_cover( $legacy_url );
                if ( is_array( $cover ) ) return $cover;
                continue;
            }
            // Legacy URLs may identify only ordinary public uploads. In particular,
            // never turn a Network-owned protected attachment back into its raw URL.
            if ( false !== self::is_network_attachment( $attachment_id ) ) continue;
            $image = self::resolve_native_attachment( $attachment_id, true );
            if ( is_array( $image ) ) return $image;
        }

        $blank = self::blank_image();
        if ( $has_legacy_reference && ! $has_attachment_binding ) {
            $blank['review_required'] = true;
            $blank['review_reason'] = 'legacy_image_unresolved';
        }
        return $blank;
    }

    /**
     * A Library item cover stored as a plain public upload.
     *
     * Most courses take their cover from their own Library item. The Library
     * writes it to `uploads/free-library/items/<folder>/cover.<ext>` or
     * `cover-thumb.<ext>` without registering an attachment, and keeps private
     * media in a separate protected root outside uploads. A regular image file
     * at exactly that public path is therefore public by construction. Other
     * names, other folders, symlinks and files that are not images stay
     * unresolved.
     *
     * @param mixed $url Legacy course or item image URL.
     * @return array|null Public projection, or null when the URL is not such a cover.
     */
    private static function resolve_library_cover( $url ) {
        $url = trim( (string) $url );
        $relative = self::public_upload_relative_path( $url );
        if ( ! is_string( $relative )
            || 1 !== preg_match( '#\Afree-library/items/[A-Za-z0-9][A-Za-z0-9_-]{0,190}/cover(?:-thumb)?\.(?:jpe?g|png|webp|gif)\z#D', $relative )
            || ! self::is_public_http_url( $url )
            || ! function_exists( 'wp_upload_dir' )
        ) {
            return null;
        }

        $uploads = wp_upload_dir();
        if ( ! empty( $uploads['error'] ) ) return null;
        $items_root = realpath( rtrim( (string) $uploads['basedir'], '/\\' ) . '/free-library/items' );
        $file = rtrim( (string) $uploads['basedir'], '/\\' ) . '/' . $relative;
        if ( ! $items_root || is_link( $file ) || is_link( dirname( $file ) ) ) return null;
        $real_file = realpath( $file );
        if ( ! $real_file || ! is_file( $real_file ) || ! is_readable( $real_file ) ) return null;
        $normalized_root = rtrim( self::normalize_path( $items_root ), '/' ) . '/';
        if ( 0 !== strpos( self::normalize_path( $real_file ), $normalized_root ) ) return null;

        // The bytes must really be an image, whatever the extension says.
        $size = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $real_file ) : @getimagesize( $real_file );
        if ( ! is_array( $size ) || 0 !== strpos( (string) $size['mime'], 'image/' ) ) return null;

        $source_hash = hash_file( 'sha256', $real_file );
        if ( ! is_string( $source_hash ) || ! preg_match( '/\A[a-f0-9]{64}\z/i', $source_hash ) ) return null;

        return [
            'image_id' => 0,
            'attachment_id' => 0,
            'image_url' => $url,
            'image_identity' => 'library-cover:' . strtolower( $source_hash ),
            'width' => self::positive_dimension( $size[0] ),
            'height' => self::positive_dimension( $size[1] ),
            'profiles' => [],
            'source_generation' => 0,
            'policy_generation' => 0,
        ];
    }

    private static function event_value( $event, $field ) {
        if ( is_array( $event ) ) return $event[ $field ] ?? null;
        if ( is_object( $event ) ) return $event->{$field} ?? null;
        return null;
    }

    private static function positive_id( $value ) {
        if ( ! is_int( $value ) && ! ( is_string( $value ) && '' !== trim( $value ) ) ) return 0;
        $validated = filter_var( $value, FILTER_VALIDATE_INT );
        return false === $validated || $validated < 1 ? 0 : (int) $validated;
    }

    private static function positive_dimension( $value ) {
        return self::positive_id( $value );
    }

    /**
     * Match an event to its published session. A time slot has no Calendar ID of
     * its own in the snapshot, only its session has, so a slot is matched through
     * its parent event and takes the session's picture.
     */
    private static function bound_published_item( $snapshot, $course_id, $item_id, $event_id, $parent_event_id = 0 ) {
        if ( ! is_array( $snapshot ) || ! isset( $snapshot['course'] ) || ! is_array( $snapshot['course'] ) ) return null;
        if ( self::positive_id( $snapshot['course']['id'] ?? 0 ) !== (int) $course_id ) return null;
        if ( ! isset( $snapshot['syllabus'] ) || ! is_array( $snapshot['syllabus'] ) ) return null;

        $match = self::published_row( $snapshot['syllabus'], (int) $item_id );
        if ( null === $match || ! self::is_integer_value( $match['parent_id'] ?? null ) ) return null;

        $session_id = self::positive_id( $match['parent_id'] );
        if ( $session_id > 0 ) {
            if ( $parent_event_id < 1 || empty( $match['publish_to_calendar'] ) ) return null;
            $match = self::published_row( $snapshot['syllabus'], $session_id );
            $event_id = $parent_event_id;
        }

        if ( null === $match
            || 0 !== self::zero_or_positive_id( $match['parent_id'] ?? null )
            || ! self::is_integer_value( $match['parent_id'] ?? null )
            || empty( $match['publish_to_calendar'] )
            || self::positive_id( $match['calendar_event_id'] ?? 0 ) !== (int) $event_id
        ) {
            return null;
        }

        return [ 'course' => $snapshot['course'], 'item' => $match ];
    }

    /** The one syllabus row with this ID, or null when it is missing or repeated. */
    private static function published_row( array $syllabus, int $item_id ) {
        $match = null;
        foreach ( $syllabus as $row ) {
            if ( ! is_array( $row ) || self::positive_id( $row['id'] ?? 0 ) !== $item_id ) continue;
            if ( null !== $match ) return null;
            $match = $row;
        }
        return $match;
    }

    private static function resolve_attachment( $attachment_id ) {
        if ( 'attachment' !== get_post_type( $attachment_id ) ) return null;
        if ( 0 !== strpos( (string) get_post_mime_type( $attachment_id ), 'image/' ) ) return null;
        $network_ownership = self::is_network_attachment( $attachment_id );
        if ( true === $network_ownership ) {
            return self::resolve_network_attachment( $attachment_id );
        }
        if ( null === $network_ownership ) return null;

        return self::resolve_native_attachment( $attachment_id, true );
    }

    private static function resolve_native_attachment( $attachment_id, $ownership_confirmed = false ) {
        if ( $attachment_id < 1 || 'attachment' !== get_post_type( $attachment_id ) ) return null;
        if ( 0 !== strpos( (string) get_post_mime_type( $attachment_id ), 'image/' ) ) return null;
        if ( self::has_active_protection_flag( $attachment_id ) ) return null;
        if ( ! $ownership_confirmed && false !== self::is_network_attachment( $attachment_id ) ) return null;
        if ( ! function_exists( 'get_post_status' ) || ! in_array( (string) get_post_status( $attachment_id ), [ 'inherit', 'publish' ], true ) ) return null;

        if ( ! function_exists( 'get_attached_file' ) || ! function_exists( 'wp_upload_dir' ) ) return null;
        $attached_file = get_attached_file( $attachment_id );
        if ( is_link( $attached_file ) ) return null;
        $real_file = realpath( $attached_file );
        $uploads = wp_upload_dir();
        $upload_root = empty( $uploads['error'] ) ? realpath( $uploads['basedir'] ) : false;
        if ( ! $real_file || ! $upload_root || ! is_file( $real_file ) || ! is_readable( $real_file ) ) return null;

        $normalized_file = self::normalize_path( $real_file );
        $normalized_root = rtrim( self::normalize_path( $upload_root ), '/' ) . '/';
        if ( 0 !== strpos( $normalized_file, $normalized_root ) ) return null;

        $source_hash = hash_file( 'sha256', $real_file );
        if ( ! is_string( $source_hash ) || ! preg_match( '/\A[a-f0-9]{64}\z/i', $source_hash ) ) return null;

        $candidates = [];
        if ( function_exists( 'wp_get_attachment_image_src' ) ) {
            $large = wp_get_attachment_image_src( $attachment_id, 'large' );
            if ( is_array( $large ) && ! empty( $large[0] ) ) {
                $candidates[] = [
                    'url' => (string) $large[0],
                    'width' => self::positive_dimension( $large[1] ),
                    'height' => self::positive_dimension( $large[2] ),
                ];
            }
        }
        if ( function_exists( 'wp_get_attachment_url' ) ) {
            $original = wp_get_attachment_url( $attachment_id );
            if ( is_string( $original ) && '' !== $original ) {
                $metadata = function_exists( 'wp_get_attachment_metadata' ) ? wp_get_attachment_metadata( $attachment_id ) : null;
                $candidates[] = [
                    'url' => $original,
                    'width' => is_array( $metadata ) ? self::positive_dimension( $metadata['width'] ?? 0 ) : 0,
                    'height' => is_array( $metadata ) ? self::positive_dimension( $metadata['height'] ?? 0 ) : 0,
                ];
            }
        }

        foreach ( $candidates as $candidate ) {
            $url = $candidate['url'];
            if ( ! self::is_public_http_url( $url ) || ! self::is_public_upload_url( $url ) ) continue;
            return [
                'image_id' => (int) $attachment_id,
                'attachment_id' => (int) $attachment_id,
                'image_url' => $url,
                'image_identity' => 'native:' . (int) $attachment_id . ':' . strtolower( $source_hash ),
                'width' => (int) $candidate['width'],
                'height' => (int) $candidate['height'],
                'profiles' => [],
                'source_generation' => 0,
                'policy_generation' => 0,
            ];
        }

        return null;
    }

    private static function resolve_network_attachment( $attachment_id ) {
        if ( ! class_exists( 'IARF_Media_Registry' )
            || ! class_exists( 'IARF_Media_Access_Policy' )
            || ! class_exists( 'IARF_Media_Delivery_Service' )
            || ! self::has_method( 'IARF_Media_Registry', 'get_object_by_attachment_id' )
            || ! self::has_method( 'IARF_Media_Registry', 'get_references' )
            || ! self::has_method( 'IARF_Media_Registry', 'get_variant' )
            || ! self::has_method( 'IARF_Media_Access_Policy', 'is_public' )
            || ! self::has_method( 'IARF_Media_Delivery_Service', 'url_for' )
        ) {
            return null;
        }

        try {
            $object = IARF_Media_Registry::get_object_by_attachment_id( (int) $attachment_id );
            if ( ! is_array( $object )
                || (int) ( $object['legacy_attachment_id'] ?? 0 ) !== (int) $attachment_id
                || 'ready' !== (string) ( $object['state'] ?? '' )
                || 0 !== strpos( (string) ( $object['mime_type'] ?? '' ), 'image/' )
            ) {
                return null;
            }

            $object_id = self::positive_id( $object['id'] ?? 0 );
            $source_generation = self::positive_id( $object['source_generation'] ?? 0 );
            $policy_generation = self::positive_id( $object['policy_generation'] ?? 0 );
            $uuid = (string) ( $object['uuid'] ?? '' );
            if ( $object_id < 1 || $source_generation < 1 || $policy_generation < 1
                || ! preg_match( '/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/i', $uuid )
            ) {
                return null;
            }

            $references = IARF_Media_Registry::get_references( $object_id );
            if ( ! is_array( $references ) || ! IARF_Media_Access_Policy::is_public( $object, $references ) ) return null;

            $variant_results = [];
            foreach ( [ 'thumbnail', 'card', 'large', 'medium' ] as $profile ) {
                try {
                    $variant = IARF_Media_Registry::get_variant( $object_id, $profile );
                    $known = ( null === $variant || is_array( $variant ) ) && ! self::media_registry_query_failed();
                    $variant_results[ $profile ] = [ 'known' => $known, 'variant' => $known ? $variant : null ];
                } catch ( Throwable $error ) {
                    $variant_results[ $profile ] = [ 'known' => false, 'variant' => null ];
                }
            }

            $primary = null;
            foreach ( [ 'large', 'medium' ] as $profile ) {
                $variant = $variant_results[ $profile ]['variant'] ?? null;
                if ( ! self::is_current_ready_variant( $variant, $source_generation ) ) continue;
                $url = IARF_Media_Delivery_Service::url_for( $object, $profile, 0 );
                if ( is_string( $url ) && '' !== $url && self::is_public_http_url( $url, true ) ) {
                    $primary = [ 'url' => $url, 'variant' => $variant ];
                    break;
                }
            }

            if ( null === $primary ) {
                $url = IARF_Media_Delivery_Service::url_for( $object, 'original', 0 );
                if ( ! is_string( $url ) || '' === $url || ! self::is_public_http_url( $url, true ) ) return null;
                $primary = [ 'url' => $url, 'variant' => null ];
            }

            $profiles = self::network_profiles( $object, $object_id, $source_generation, $variant_results );
            $primary_dimensions = self::projection_dimensions( $primary['variant'], $object );
            return self::network_projection(
                $primary['url'],
                $uuid,
                $source_generation,
                $policy_generation,
                $attachment_id,
                $primary_dimensions['width'],
                $primary_dimensions['height'],
                $profiles
            );
        } catch ( Throwable $error ) {
            return null;
        }
    }

    private static function is_current_ready_variant( $variant, $source_generation ) {
        return is_array( $variant ) && 'ready' === (string) ( $variant['state'] ?? '' )
            && self::positive_id( $variant['source_generation'] ?? 0 ) === (int) $source_generation;
    }

    private static function network_profiles( $object, $object_id, $source_generation, $variant_results ) {
        $profile_map = [
            'list' => [ 'profile' => 'thumbnail', 'result' => $variant_results['thumbnail'] ?? [] ],
            'card' => [ 'profile' => 'card', 'result' => $variant_results['card'] ?? [] ],
        ];
        $large_result = $variant_results['large'] ?? [];
        if ( ! empty( $large_result['known'] ) && null === ( $large_result['variant'] ?? null ) ) {
            $profile_map['hero'] = [ 'profile' => 'medium', 'result' => $variant_results['medium'] ?? [] ];
        } else {
            $profile_map['hero'] = [ 'profile' => 'large', 'result' => $large_result ];
        }

        $profiles = [];
        foreach ( $profile_map as $key => $mapping ) {
            $profile = $mapping['profile'];
            $variant = $mapping['result']['variant'] ?? null;
            if ( empty( $mapping['result']['known'] ) || ! self::is_current_ready_variant( $variant, $source_generation ) ) continue;
            $width = self::positive_dimension( $variant['width'] ?? 0 );
            $height = self::positive_dimension( $variant['height'] ?? 0 );
            if ( $width < 1 || $height < 1 ) continue;

            try {
                $url = IARF_Media_Delivery_Service::url_for( $object, $profile, 0 );
            } catch ( Throwable $error ) {
                continue;
            }
            if ( ! is_string( $url ) || '' === $url || ! self::is_public_http_url( $url, true ) ) continue;
            $profiles[ $key ] = [ 'url' => (string) $url, 'width' => $width, 'height' => $height ];
        }
        return $profiles;
    }

    private static function projection_dimensions( $variant, $object ) {
        $width = self::positive_dimension( is_array( $variant ) ? ( $variant['width'] ?? 0 ) : 0 );
        $height = self::positive_dimension( is_array( $variant ) ? ( $variant['height'] ?? 0 ) : 0 );
        if ( $width > 0 && $height > 0 ) return [ 'width' => $width, 'height' => $height ];
        return [
            'width' => self::positive_dimension( $object['width'] ?? 0 ),
            'height' => self::positive_dimension( $object['height'] ?? 0 ),
        ];
    }

    private static function media_registry_query_failed() {
        global $wpdb;
        return is_object( $wpdb ) && isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error;
    }

    private static function network_projection( $url, $uuid, $source_generation, $policy_generation, $attachment_id, $width, $height, $profiles ) {
        return [
            'image_id' => 0,
            'attachment_id' => (int) $attachment_id,
            'image_url' => (string) $url,
            'image_identity' => 'network:' . strtolower( (string) $uuid ) . ':' . (int) $source_generation . ':' . (int) $policy_generation,
            'width' => (int) $width,
            'height' => (int) $height,
            'profiles' => is_array( $profiles ) ? $profiles : [],
            'source_generation' => (int) $source_generation,
            'policy_generation' => (int) $policy_generation,
        ];
    }

    private static function legacy_upload_attachment_id( $url ) {
        $url = trim( (string) $url );
        if ( '' === $url || ! function_exists( 'attachment_url_to_postid' ) || ! self::is_public_upload_url( $url ) ) return 0;

        $attachment_id = self::positive_id( attachment_url_to_postid( $url ) );
        if ( $attachment_id > 0 && self::legacy_url_matches_attachment_family( $url, $attachment_id ) ) return $attachment_id;

        $canonical_url = preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $url );
        if ( ! is_string( $canonical_url ) || $canonical_url === $url ) return 0;

        $canonical_attachment_id = self::positive_id( attachment_url_to_postid( $canonical_url ) );
        return $canonical_attachment_id > 0 && self::legacy_url_matches_attachment_family( $url, $canonical_attachment_id )
            ? $canonical_attachment_id
            : 0;
    }

    private static function is_public_upload_url( $url ) {
        return false !== self::public_upload_relative_path( $url );
    }

    /** Return a decoded path relative to the configured public uploads URL, or false. */
    private static function public_upload_relative_path( $url ) {
        if ( ! is_string( $url ) || '' === $url || preg_match( '/[\x00-\x20\x7f]/', $url ) ) return false;
        $parsed = parse_url( $url );
        $uploads = function_exists( 'wp_upload_dir' ) ? wp_upload_dir() : null;
        $base = is_array( $uploads ) && empty( $uploads['error'] ) ? parse_url( $uploads['baseurl'] ) : false;
        if ( ! is_array( $parsed ) || ! is_array( $base ) || isset( $parsed['user'] ) || isset( $parsed['pass'] )
            || isset( $parsed['query'] ) || isset( $parsed['fragment'] )
            || ! in_array( strtolower( (string) ( $parsed['scheme'] ?? '' ) ), [ 'http', 'https' ], true )
            || ! in_array( strtolower( (string) ( $base['scheme'] ?? '' ) ), [ 'http', 'https' ], true )
            || strtolower( (string) ( $parsed['host'] ?? '' ) ) !== strtolower( (string) ( $base['host'] ?? '' ) )
            || strtolower( (string) ( $parsed['scheme'] ?? '' ) ) !== strtolower( (string) ( $base['scheme'] ?? '' ) )
            || self::effective_port( $parsed ) !== self::effective_port( $base )
        ) {
            return false;
        }

        $path = rawurldecode( (string) ( $parsed['path'] ?? '' ) );
        $base_path = rtrim( rawurldecode( (string) ( $base['path'] ?? '' ) ), '/' );
        if ( '' === $base_path || false !== strpos( $path, '\\' ) || false !== strpos( $path, "\0" ) ) return false;
        foreach ( explode( '/', $path ) as $segment ) {
            if ( '.' === $segment || '..' === $segment ) return false;
        }
        if ( $path === $base_path ) return '';
        if ( 0 !== strpos( $path, $base_path . '/' ) ) return false;
        return substr( $path, strlen( $base_path ) + 1 );
    }

    /** Confirm a legacy URL is the attachment file or a filename recorded in its own metadata family. */
    private static function legacy_url_matches_attachment_family( $url, $attachment_id ) {
        if ( function_exists( 'wp_get_attachment_url' ) ) {
            $authoritative_url = wp_get_attachment_url( (int) $attachment_id );
            if ( is_string( $authoritative_url ) && $authoritative_url === $url ) return true;
        }

        $relative_url = self::public_upload_relative_path( $url );
        if ( false === $relative_url || '' === $relative_url
            || ! function_exists( 'get_post_meta' )
        ) {
            return false;
        }

        $attached_file = get_post_meta( (int) $attachment_id, '_wp_attached_file', true );
        if ( ! self::is_safe_relative_upload_path( $attached_file ) ) return false;
        if ( $relative_url === $attached_file ) return true;

        $parent = dirname( $attached_file );
        if ( '.' === $parent ) $parent = '';
        // Keep this value mixed so malformed persisted metadata is rejected below.
        $metadata = get_post_meta( (int) $attachment_id, '_wp_attachment_metadata', true );
        if ( ! is_array( $metadata ) ) return false;

        $recorded_names = [];
        if ( self::is_safe_upload_filename( $metadata['original_image'] ?? null ) ) {
            $recorded_names[] = $metadata['original_image'];
        }
        if ( isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
            foreach ( $metadata['sizes'] as $size ) {
                if ( is_array( $size ) && self::is_safe_upload_filename( $size['file'] ?? null ) ) {
                    $recorded_names[] = $size['file'];
                }
            }
        }

        foreach ( $recorded_names as $filename ) {
            $recorded_path = '' === $parent ? $filename : $parent . '/' . $filename;
            if ( $relative_url === $recorded_path ) return true;
        }
        return false;
    }

    private static function is_safe_relative_upload_path( $path ) {
        if ( ! is_string( $path ) || '' === $path || false !== strpos( $path, '\\' )
            || false !== strpos( $path, "\0" ) || preg_match( '/[\x00-\x1f\x7f]/', $path )
            || '/' === $path[0] || false !== strpos( $path, ':' )
        ) {
            return false;
        }
        foreach ( explode( '/', $path ) as $segment ) {
            if ( '' === $segment || '.' === $segment || '..' === $segment ) return false;
        }
        return true;
    }

    private static function is_safe_upload_filename( $filename ) {
        return is_string( $filename ) && '' !== $filename && false === strpos( $filename, '/' )
            && false === strpos( $filename, '\\' ) && false === strpos( $filename, "\0" )
            && ! preg_match( '/[\x00-\x1f\x7f]/', $filename ) && '.' !== $filename && '..' !== $filename;
    }

    private static function effective_port( $parts ) {
        if ( isset( $parts['port'] ) ) return (int) $parts['port'];
        return 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) ? 443 : 80;
    }

    private static function is_public_http_url( $url, $network_delivery = false ) {
        if ( ! is_string( $url ) || '' === trim( $url ) || preg_match( '/[\x00-\x20\x7f]/', $url ) ) return false;
        $parsed = parse_url( trim( $url ) );
        if ( ! is_array( $parsed ) || ! in_array( strtolower( (string) ( $parsed['scheme'] ?? '' ) ), [ 'http', 'https' ], true )
            || empty( $parsed['host'] ) || isset( $parsed['user'] ) || isset( $parsed['pass'] )
            || isset( $parsed['fragment'] )
        ) {
            return false;
        }

        $query = [];
        if ( isset( $parsed['query'] ) ) parse_str( (string) $parsed['query'], $query );
        $safe_network_query_keys = [ 'hash', 'policy', 'rest_route', 'v' ];
        $private_query_keys = [
            'access_token', 'auth', 'auth_key', 'authorization', 'awsaccesskeyid', 'credential',
            'expires', 'exp', 'key', 'nonce', 'password', 'private', 'se', 'sig', 'signature',
            'sigv', 'sp', 'sv', 'token', 'viewer', 'x-amz-credential', 'x-amz-expires', 'x-amz-signature',
        ];
        foreach ( array_keys( $query ) as $query_key ) {
            $query_key = strtolower( (string) $query_key );
            if ( $network_delivery && ! in_array( $query_key, $safe_network_query_keys, true ) ) return false;
            if ( in_array( $query_key, $private_query_keys, true )
                || preg_match( '/(?:^|[^a-z0-9])(sigv?|signature|token|auth(?:orization)?|expires?|nonce|credential|key|password|private)(?:$|[^a-z0-9])/i', $query_key )
            ) {
                return false;
            }
        }
        return true;
    }

    private static function zero_or_positive_id( $value ) {
        if ( ! self::is_integer_value( $value ) ) return -1;
        $validated = filter_var( $value, FILTER_VALIDATE_INT );
        return false === $validated || $validated < 0 ? -1 : (int) $validated;
    }

    private static function is_integer_value( $value ) {
        return is_int( $value ) || ( is_string( $value ) && '' !== trim( $value ) && false !== filter_var( $value, FILTER_VALIDATE_INT ) );
    }

    private static function has_active_protection_flag( $attachment_id ) {
        if ( function_exists( 'get_post_meta' ) && get_post_meta( $attachment_id, '_iarf_protected_source_quarantined', true ) ) return true;

        if ( ! function_exists( 'get_post_meta' ) ) return true;
        $calendar_protection = get_post_meta( $attachment_id, '_iarf_cal_protected_media', true );
        if ( empty( $calendar_protection ) ) return false;
        if ( ! is_array( $calendar_protection ) || ! array_key_exists( 'public_removed', $calendar_protection ) ) return true;
        return ! empty( $calendar_protection['public_removed'] );
    }

    /** Return true for Network ownership, false for confirmed native ownership, or null when ownership is unknown. */
    private static function is_network_attachment( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id < 1 ) return null;

        $marker_owned = false;
        if ( function_exists( 'get_post_meta' ) ) {
            if ( get_post_meta( $attachment_id, '_iarf_app_media', true ) ) $marker_owned = true;
            $attached_file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
            if ( 0 === strpos( $attached_file, 'iarf-app-media/' ) || 0 === strpos( $attached_file, 'iarf-activity/' ) ) $marker_owned = true;
        }

        $service_available = class_exists( 'IARF_LMS_Course_Image_Media_Service' )
            && self::has_method( 'IARF_LMS_Course_Image_Media_Service', 'is_network_attachment' );
        $service_failed = false;
        $service_owned = false;
        if ( $service_available ) {
            try {
                $service_owned = (bool) IARF_LMS_Course_Image_Media_Service::is_network_attachment( $attachment_id );
            } catch ( Throwable $error ) {
                $service_failed = true;
            }
        }

        $registry_available = class_exists( 'IARF_Media_Registry' )
            && self::has_method( 'IARF_Media_Registry', 'get_object_by_attachment_id' );
        $registry_failed = false;
        $registry_owned = false;
        if ( $registry_available ) {
            try {
                $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
                if ( is_array( $object ) ) {
                    // Registry identity is authoritative even if the legacy marker helper missed it.
                    $registry_owned = true;
                } elseif ( is_object( $object ) || ( null !== $object && false !== $object ) ) {
                    $registry_failed = true;
                }

                if ( self::media_registry_query_failed() ) $registry_failed = true;
            } catch ( Throwable $error ) {
                $registry_failed = true;
            }
        }

        if ( $marker_owned || $service_owned || $registry_owned ) return true;
        if ( $service_failed || $registry_failed || ! $registry_available ) return null;
        return false;
    }

    private static function normalize_path( $path ) {
        if ( function_exists( 'wp_normalize_path' ) ) return wp_normalize_path( (string) $path );
        return str_replace( '\\', '/', (string) $path );
    }

    /** Check runtime API availability without baking analyzed classes into this guard. */
    private static function has_method( string $class, string $method ): bool {
        return is_callable( [ $class, $method ] );
    }

    private static function blank_image() {
        return [
            'image_id' => 0,
            'attachment_id' => 0,
            'image_url' => '',
            'image_identity' => 'none',
            'width' => 0,
            'height' => 0,
            'profiles' => [],
            'source_generation' => 0,
            'policy_generation' => 0,
        ];
    }
}
