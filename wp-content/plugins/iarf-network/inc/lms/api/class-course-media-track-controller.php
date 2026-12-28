<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../services/class-unit-progression.php';

final class IARF_LMS_Course_Media_Track_Controller {
    /** @var IARF_Course_Service */
    private $course_service;
    /** @var IARF_LMS_Localization_Service|null */
    private $localization_service;
    /** @var IARF_LMS_Publication_Service|null */
    private $publication_service;
    /** @var callable(int): bool */
    private $check_edit_permission_callback;
    /** @var callable(string, int=): bool */
    private $feature_is_enabled_callback;
    /** @var callable(string): WP_Error */
    private $feature_disabled_error_callback;

    /**
     * @param IARF_Course_Service $course_service
     * @param IARF_LMS_Localization_Service|null $localization_service
     * @param IARF_LMS_Publication_Service|null $publication_service
     * @param callable(int): bool $check_edit_permission
     * @param callable(string, int=): bool $feature_is_enabled
     * @param callable(string): WP_Error $feature_disabled_error
     */
    public function __construct( $course_service, $localization_service, $publication_service, $check_edit_permission, $feature_is_enabled, $feature_disabled_error ) {
        $this->course_service = $course_service;
        $this->localization_service = $localization_service;
        $this->publication_service = $publication_service;
        $this->check_edit_permission_callback = $check_edit_permission;
        $this->feature_is_enabled_callback = $feature_is_enabled;
        $this->feature_disabled_error_callback = $feature_disabled_error;
    }

    public function get_media_tracks( $request ) {
        $course_id = (int) $request['id'];
        $can_edit = null;
		$delivery_view = '';
        if ( class_exists( 'IARF_LMS_Course_Preview_Service' ) ) {
            $preview_service = new IARF_LMS_Course_Preview_Service();
            $normalized_view = $preview_service->normalize_view( $request->get_param( 'view' ) );
            if ( is_wp_error( $normalized_view ) ) return $normalized_view;
            if ( $preview_service->is_preview_request( $normalized_view ) ) {
                $course = $this->course_service->get_course_record( $course_id );
                if ( ! $course ) return new WP_Error( 'not_found', 'Course not found.', [ 'status' => 404 ] );
                $resolved = $preview_service->resolve_for_read( $course, get_current_user_id(), $normalized_view );
                if ( is_wp_error( $resolved['error'] ) ) return $resolved['error'];
				$delivery_view = $normalized_view;
                $can_edit = $this->check_edit_perm( $course_id );
                if ( $can_edit ) {
                    // Managers fall through to the working-track branch below.
                } else {
                    // Grantees receive the working tracks through the public
                    // learner-safe formatter, never raw provider identities.
                    // Working delivery URLs resolve through the same
                    // Library-backed public shape; the manager working
                    // branch below is never entered.
                    $tracks = (array) $this->localization_service->get_media_tracks( $course_id, true );
					$tracks   = array_map(
						function ( $track ) use ( $delivery_view ) {
							return $this->format_public_media_track( $track, $delivery_view );
						},
						$tracks
					);
                    $response = rest_ensure_response( [
                        'media_tracks' => $tracks,
                        'content_revision' => (int) ( $this->course_service->get_course_record( $course_id )->content_revision ?? 0 ),
                        'is_draft_preview' => true,
                    ] );
                    $response->header( 'Cache-Control', 'no-store, private' );
                    return $response;
                }
            }
        }
        // Reuse this invocation's access decision; never cache it between requests.
        $can_edit = $can_edit ?? $this->check_edit_perm( $course_id );
        if ( ! $can_edit ) {
            $snapshot = $this->publication_service->get_published_snapshot( $course_id );
            $raw_tracks = (array) ( $snapshot['media_tracks'] ?? [] );
            if ( is_array( $snapshot ) && is_array( $snapshot['course'] ?? null ) ) {
                // Locked units lose their tracks; bypass viewers (managers,
                // staff, translators, preview grantees) keep every track.
                $assess = IARF_LMS_Unit_Progression::assess_for_course( (object) $snapshot['course'], get_current_user_id(), $snapshot );
                $attachment_syllabus = array();
                foreach ( (array) ( $snapshot['attachments'] ?? [] ) as $attachment_row ) {
                    $attachment_row = (array) $attachment_row;
                    if ( (int) ( $attachment_row['id'] ?? 0 ) > 0 ) $attachment_syllabus[ (int) $attachment_row['id'] ] = (int) ( $attachment_row['syllabus_id'] ?? 0 );
                }
                $raw_tracks = IARF_LMS_Unit_Progression::filter_media_tracks(
                    $raw_tracks,
                    IARF_LMS_Unit_Progression::unit_map( (array) ( $snapshot['syllabus'] ?? [] ) ),
                    $assess['locks'],
                    $attachment_syllabus
                );
            }
            $tracks = array_map( [ $this, 'format_public_media_track' ], $raw_tracks );
            return rest_ensure_response( [ 'media_tracks' => $tracks, 'content_revision' => (int) ( $snapshot['course']['content_revision'] ?? 0 ) ] );
        }
        $tracks = (array) $this->localization_service->get_media_tracks( $course_id, $can_edit );
		$tracks = array_map(
			function ( $track ) use ( $delivery_view ) {
				return $this->hydrate_working_media_delivery_urls( $track, $delivery_view );
			},
			$tracks
		);
        $tracks = $this->add_working_subtitle_source_names( $tracks );
        return rest_ensure_response( [
            'media_tracks' => $tracks,
            'content_revision' => (int) $this->course_service->get_course_record( $course_id )->content_revision,
        ] );
    }

    /** Add current Library basenames to manager-only working subtitle sources. */
    private function add_working_subtitle_source_names( $tracks ) {
        $version_ids = [];
        foreach ( (array) $tracks as $track ) {
            $track = (array) $track;
            if ( 'subtitle' !== (string) ( $track['role'] ?? '' ) ) continue;
            foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
                $source = (array) $source;
                $version_id = (int) ( $source['library_version_id'] ?? 0 );
                if ( $version_id > 0 ) $version_ids[$version_id] = $version_id;
            }
        }
        $version_ids = array_values( $version_ids );
        $resolve_database = [ 'Free_Library_Database', 'instance' ];
        if ( ! $version_ids || ! is_callable( $resolve_database ) ) {
            return $tracks;
        }

        $database = call_user_func( $resolve_database );
        if ( ! is_object( $database ) || ! method_exists( $database, 'get_table_name' ) ) return $tracks;
        $table = $database->get_table_name( 'item_versions' );
        if ( ! is_string( $table ) || '' === $table ) return $tracks;

        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            sprintf( 'SELECT id, original_filename FROM %%i WHERE id IN (%s)', implode( ',', array_fill( 0, count( $version_ids ), '%d' ) ) ),
            array_merge( [ $table ], $version_ids )
        ), ARRAY_A );
        $names = [];
        foreach ( (array) $rows as $row ) {
            $row = (array) $row;
            $version_id = (int) ( $row['id'] ?? 0 );
            $filename = (string) ( $row['original_filename'] ?? '' );
            if ( $version_id < 1 || '' === trim( $filename ) ) continue;
            $name = sanitize_text_field( wp_basename( $filename ) );
            if ( '' !== $name ) $names[$version_id] = $name;
        }

        foreach ( $tracks as &$track ) {
            $track = (array) $track;
            if ( 'subtitle' !== (string) ( $track['role'] ?? '' ) ) continue;
            $sources = (array) ( $track['sources'] ?? [] );
            foreach ( $sources as &$source ) {
                $source = (array) $source;
                unset( $source['name'] );
                $version_id = (int) ( $source['library_version_id'] ?? 0 );
                if ( $version_id > 0 && isset( $names[$version_id] ) ) $source['name'] = $names[$version_id];
            }
            unset( $source );
            $track['sources'] = $sources;
        }
        unset( $track );
        return $tracks;
    }

    public function save_media_track( $request ) {
        if ( ! $this->feature_enabled( 'localization_editor', (int) $request['id'] ) ) return $this->feature_disabled( 'Localized media authoring' );
        $result = $this->localization_service->save_media_track( (int) $request['id'], (int) $request->get_param( 'track_id' ), (array) $request->get_json_params() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function delete_media_track( $request ) {
        if ( ! $this->feature_enabled( 'localization_editor', (int) $request['id'] ) ) return $this->feature_disabled( 'Localized media authoring' );
        $result = $this->localization_service->delete_media_track( (int) $request['id'], (int) $request['track_id'], $request->get_param( 'expected_revision' ) );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    /**
     * Keep only fields needed by the variant-aware player. Raw Drive/provider
     * identifiers and editorial/provider-management metadata stay private;
     * protected binaries are resolved through the Library version endpoint.
     */
	public function format_public_media_track( $track, $view = '' ) {
        $track = (array) $track;
        $sources = [];
        foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
            $source = (array) $source;
            if ( ( $source['readiness_status'] ?? '' ) !== 'ready' ) continue;
            $provider = sanitize_key( $source['provider'] ?? '' );
            $public = [
                'provider' => $provider,
                'library_version_id' => (int) ( $source['library_version_id'] ?? 0 ),
                'readiness_status' => 'ready',
                'is_default' => ! empty( $source['is_default'] ),
            ];
            if ( 'youtube' === $provider ) {
                $public['provider_ref'] = sanitize_text_field( $source['provider_ref'] ?? '' );
			} elseif ( $public['library_version_id'] > 0 && (int) ( $track['course_id'] ?? 0 ) > 0 ) {
                $delivery_args = [
                    'inline' => 1,
                    'lms_course_id' => (int) ( $track['course_id'] ?? 0 ),
                ];
				if ( 'working_draft' === $view ) {
					$delivery_args['view'] = 'working_draft';
				}
                // Native video and track requests cannot set X-WP-Nonce. Add the
                // REST nonce while formatting this response only; never persist
                // an expiring, user-bound URL in an immutable course revision.
                if ( is_user_logged_in() ) $delivery_args['_wpnonce'] = wp_create_nonce( 'wp_rest' );
                $public['source_url'] = add_query_arg(
                    $delivery_args,
                    rest_url( 'free-library/v1/downloads/version/' . (int) $public['library_version_id'] )
                );
            }
            $sources[] = $public;
        }
        return [
            'entity_type' => sanitize_key( $track['entity_type'] ?? '' ),
            'entity_id' => (int) ( $track['entity_id'] ?? 0 ),
            'role' => sanitize_key( $track['role'] ?? '' ),
            'dub_mode' => sanitize_key( $track['dub_mode'] ?? '' ),
            'language_code' => (string) ( $track['language_code'] ?? 'und' ),
            'timeline_group' => (string) ( $track['timeline_group'] ?? 'original' ),
			'readiness_status' => (string) ( $track['readiness_status'] ?? '' ),
            'is_default' => ! empty( $track['is_default'] ),
            'sources' => $sources,
        ];
    }

    /** Safe read-only variant used inside the assigned translator workspace. */
	public function format_translator_media_track( $track, $view = '' ) {
		$safe              = $this->format_public_media_track( $track, $view );
        $safe['sources'] = array_values( array_filter( array_map( static function( $source ) {
            $source = (array) $source;
            unset( $source['library_version_id'] );
            if ( 'youtube' === ( $source['provider'] ?? '' )
                && ! preg_match( '/^[A-Za-z0-9_-]{11}$/', (string) ( $source['provider_ref'] ?? '' ) ) ) {
                return null;
            }
            return ! empty( $source['provider_ref'] ) || ! empty( $source['source_url'] ) ? $source : null;
        }, (array) ( $safe['sources'] ?? [] ) ) ) );
        $safe['read_only'] = true;
        return $safe;
    }

    /** Preserve manager-only fields while adding browser-consumable URLs. */
	public function hydrate_working_media_delivery_urls( $track, $view = '' ) {
        $track = (array) $track;
		$public              = $this->format_public_media_track( $track, $view );
        $delivery_by_version = [];
        foreach ( (array) ( $public['sources'] ?? [] ) as $source ) {
            $version_id = (int) ( $source['library_version_id'] ?? 0 );
            if ( $version_id > 0 && ! empty( $source['source_url'] ) ) $delivery_by_version[$version_id] = $source['source_url'];
        }
        $sources = (array) ( $track['sources'] ?? [] );
        foreach ( $sources as &$source ) {
            $source = (array) $source;
            $version_id = (int) ( $source['library_version_id'] ?? 0 );
            if ( $version_id > 0 && isset( $delivery_by_version[$version_id] ) ) {
                $source['source_url'] = $delivery_by_version[$version_id];
            }
        }
        unset( $source );
        $track['sources'] = $sources;
        return $track;
    }

    /** @param int $course_id @return bool */
    private function check_edit_perm( $course_id ) {
        return call_user_func( $this->check_edit_permission_callback, $course_id );
    }

    /** @param string $feature @param int $course_id @return bool */
    private function feature_enabled( $feature, $course_id = 0 ) {
        return call_user_func( $this->feature_is_enabled_callback, $feature, $course_id );
    }

    /** @param string $label @return WP_Error */
    private function feature_disabled( $label ) {
        return call_user_func( $this->feature_disabled_error_callback, $label );
    }
}
