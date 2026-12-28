<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../services/class-recording-plan.php';
require_once __DIR__ . '/../services/class-lms-migration-gate.php';

require_once __DIR__ . '/../services/class-resource-reader-service.php';
require_once __DIR__ . '/../../services/activity/class-activity-response-fields.php';
require_once __DIR__ . '/class-syllabus-controller.php';
require_once __DIR__ . '/class-course-download-controller.php';
require_once __DIR__ . '/class-course-media-upload-controller.php';
require_once __DIR__ . '/class-course-media-track-controller.php';
require_once __DIR__ . '/class-course-cover-controller.php';
require_once __DIR__ . '/class-cover-upload-controller.php';

class IARF_LMS_API_Controller {
    private $course_service;
    private $enrollment_service;
    private $zoom_service;
    private $library_service;
    private $contributor_service;
    private $localization_service;
    private $publication_service;
    private $translation_invitation_service;
    private $source_subtitle_revision_service;
    private $subtitle_workspace_service;
    private $global_authorization_service;
    private $partner_learning_service;
    /** @var IARF_LMS_Syllabus_Controller|null */
    private $syllabus_controller = null;
    /** @var IARF_LMS_Course_Resource_Controller|null */
    private $course_resource_controller = null;
    private $course_resource_library_controller = null;
    private $course_resource_workflow_controller = null;
    /** @var IARF_LMS_Course_Download_Controller|null */
    private $course_download_controller = null;
    /** @var IARF_LMS_Course_Media_Upload_Controller|null */
    private $course_media_upload_controller = null;
    /** @var IARF_LMS_Course_Media_Track_Controller|null */
    private $course_media_track_controller = null;
    private $course_cover_controller = null;
    private $cover_upload_controller = null;

    public function __construct() {
        $this->course_service = new IARF_Course_Service();
        $this->enrollment_service = new IARF_LMS_Enrollment_Service();
        $this->zoom_service = new IARF_LMS_Zoom_Service();
        $this->library_service = new IARF_LMS_Library_Sync_Service();
        $this->contributor_service = new IARF_LMS_Contributor_Service();
        $this->localization_service = class_exists( 'IARF_LMS_Localization_Service' ) ? new IARF_LMS_Localization_Service() : null;
        $this->publication_service = class_exists( 'IARF_LMS_Publication_Service' ) ? new IARF_LMS_Publication_Service() : null;
        $this->translation_invitation_service = class_exists( 'IARF_LMS_Translation_Invitation_Service' ) ? new IARF_LMS_Translation_Invitation_Service() : null;
        $this->source_subtitle_revision_service = class_exists( 'IARF_LMS_Source_Subtitle_Revision_Service' ) ? new IARF_LMS_Source_Subtitle_Revision_Service() : null;
        $this->subtitle_workspace_service = class_exists( 'IARF_LMS_Subtitle_Workspace_Service' ) ? new IARF_LMS_Subtitle_Workspace_Service() : null;
        $this->global_authorization_service = class_exists( 'IARF_LMS_Global_Authorization_Service' ) ? new IARF_LMS_Global_Authorization_Service() : null;
        $this->partner_learning_service = class_exists( 'IARF_LMS_Partner_Learning_Service' ) ? new IARF_LMS_Partner_Learning_Service() : null;
    }

    public function get_courses( $request ) {
        $staff_repository_available = class_exists( 'IARF_LMS_Course_Staff_Repository' );
        try {
            if ( $staff_repository_available ) IARF_LMS_Course_Staff_Repository::begin_read_scope();
            if ( class_exists( 'IARF_LMS_Course_Preview_Grant_Repository' ) ) IARF_LMS_Course_Preview_Grant_Repository::begin_read_scope();

            $scope = $request->get_param('scope');
            $user_id = get_current_user_id();
            $course_records = [];
            // fields=card asks for the catalogue's card answer; the default answer is unchanged.
            $card_answer = 'card' === $request->get_param( 'fields' );
            $courses = $this->course_service->get_courses( $scope, $user_id, $card_answer ? [ 'fields' => 'card' ] : [], $course_records );
            if ( ! $this->migration_ready() ) {
                foreach ( $courses as $course ) {
                    unset( $course->_iarf_published_languages, $course->_iarf_published_localizations, $course->_iarf_published_media_tracks, $course->_iarf_published_syllabus, $course->_iarf_working_media_tracks, $course->_iarf_occurrence_localizations );
                }
                return rest_ensure_response( $card_answer ? IARF_LMS_Course_Card::response_list( $courses ) : $courses );
            }
            $requested = $request->get_param( 'lang' );
            $site_default_fallback = 'site' === (string) $request->get_param( 'locale_fallback' );
            $translation_scope = 'translations' === (string) $scope;
            // Only a language-prefixed catalogue asks for equivalents.
            $annotate_equivalents = function_exists( 'iarf_network_list_read_wants_equivalents' )
                && iarf_network_list_read_wants_equivalents( $request->get_param( 'equivalents' ), $requested );
            foreach ( $courses as $course ) {
                // Before enrichment, which drops the published records the
                // answer is derived from.
                if ( $annotate_equivalents ) {
                    iarf_network_annotate_course_equivalents( $course );
                }
                $course_record = $course_records[(int) $course->id] ?? null;
                $can_edit = $this->check_edit_perm( (int) $course->id, $course_record );
                $can_translate = $translation_scope && ! $can_edit && ! empty( $course->capabilities['can_translate'] );
                $this->localization_service->enrich_course_response( $course, $requested, $can_edit || $can_translate, $site_default_fallback );
                if ( $can_translate ) {
                    $assigned_languages = array_values( (array) ( $course->capabilities['assigned_translation_languages'] ?? [] ) );
                    $source_language = IARF_LMS_Localization_Service::normalize_language( $course->source_language ?? 'und' );
                    $course->available_languages = array_values( array_filter( (array) ( $course->available_languages ?? [] ), static function( $row ) use ( $assigned_languages, $source_language ) {
                        $code = IARF_LMS_Localization_Service::normalize_language( $row['language'] ?? $row['language_code'] ?? '' );
                        return $code === $source_language || in_array( $code, $assigned_languages, true );
                    } ) );
                    unset( $course->localizations );
                    $course->media_tracks = [];
                    $this->redact_translator_provider_fields( $course );
                } elseif ( ! $can_edit ) {
                    $course->available_languages = array_map( [ $this, 'format_public_language' ], (array) ( $course->available_languages ?? [] ) );
                    $course->media_tracks = array_map( [ $this, 'format_public_media_track' ], (array) ( $course->media_tracks ?? [] ) );
                    unset( $course->localizations );
                }
                $course->feature_flags = $this->course_feature_flags( (int) $course->id );
            }
            return rest_ensure_response( $card_answer ? IARF_LMS_Course_Card::response_list( $courses ) : $courses );
        } finally {
            if ( $staff_repository_available ) IARF_LMS_Course_Staff_Repository::end_read_scope();
            if ( class_exists( 'IARF_LMS_Course_Preview_Grant_Repository' ) ) IARF_LMS_Course_Preview_Grant_Repository::end_read_scope();
        }
    }

    public function get_course( $request ) {
        // The staff relationships and preview grants of this course are read once for the whole answer, as the list does.
        $staff_repository_available = class_exists( 'IARF_LMS_Course_Staff_Repository' );
        if ( $staff_repository_available ) IARF_LMS_Course_Staff_Repository::begin_read_scope();
        $grant_repository_available = class_exists( 'IARF_LMS_Course_Preview_Grant_Repository' );
        if ( $grant_repository_available ) IARF_LMS_Course_Preview_Grant_Repository::begin_read_scope();
        try {
            return $this->read_course( $request );
        } finally {
            if ( $grant_repository_available ) IARF_LMS_Course_Preview_Grant_Repository::end_read_scope();
            if ( $staff_repository_available ) IARF_LMS_Course_Staff_Repository::end_read_scope();
        }
    }

    private function read_course( $request ) {
        // This handler serves two routes: /courses/{id} and
        // /courses/by-slug/{slug}. Each names its course with its own segment,
        // and that segment alone decides the read. The by-slug route cannot
        // rely on the route-parameter conflict check for this, because `id`
        // is not one of its segments, so a query or body id must never be
        // consulted there; likewise a slug must not redirect the id route.
        // Callers that carry no URL parameters keep the merged-bag read.
        $url_params = is_object( $request ) && method_exists( $request, 'get_url_params' )
            ? (array) $request->get_url_params()
            : array();
        if ( isset( $url_params['slug'] ) && is_scalar( $url_params['slug'] ) && '' !== (string) $url_params['slug'] ) {
            $identifier = $url_params['slug'];
        } elseif ( isset( $url_params['id'] ) && is_scalar( $url_params['id'] ) && '' !== (string) $url_params['id'] ) {
            $identifier = $url_params['id'];
        } else {
            $identifier = $request->get_param( 'id' ) ?: $request->get_param( 'slug' );
        }
        $preview_service = class_exists( 'IARF_LMS_Course_Preview_Service' ) ? new IARF_LMS_Course_Preview_Service() : null;
        $requested_view = $preview_service ? $preview_service->normalize_view( $request->get_param( 'view' ) ) : '';
        if ( is_wp_error( $requested_view ) ) return $requested_view;
        $course = $this->course_service->get_course( $identifier, get_current_user_id(), $requested_view, (string) $request->get_param( 'lang' ), true );
        if ( is_wp_error( $course ) ) return $course;
        if ( ! $course ) return new WP_Error( 'not_found', 'Course not found', ['status' => 404] );
        if ( get_current_user_id() > 0 && IARF_LMS_Share_Access::enabled() && IARF_LMS_Access_Policy::is_published_lifecycle( $course ) ) {
            $share_rights = IARF_LMS_Share_Link_Service::rights( $course, get_current_user_id() );
            if ( $share_rights['whole'] || $share_rights['units'] ) $course->capabilities['share_links'] = $share_rights;
        }
		if ( ! $this->migration_ready() ) {
			// Localization normally consumes these service-only inputs. Never
			// serialize them when migration readiness skips that formatter.
			unset( $course->_iarf_published_languages, $course->_iarf_published_localizations, $course->_iarf_published_media_tracks, $course->_iarf_published_syllabus, $course->_iarf_working_media_tracks, $course->_iarf_share_grant );
			$course = IARF_LMS_Recording_Plan::annotate( $course );
			return rest_ensure_response( $course );
		}
        $can_edit = $this->check_edit_perm( (int) $course->id );
        $can_translate = ! $can_edit && ! empty( $course->capabilities['can_translate'] );

		$media_view = ! empty( $course->is_draft_preview ) ? 'working_draft' : '';
        // An authorized draft preview reads working localization content
        // (text and media) through the same public-safe shape as published
        // reads: public formatting below, localizations unset, and never the
        // manager candidate/editor branch.
        $include_working = $preview_service
            ? $preview_service->working_content_included( $can_edit, $can_translate, ! empty( $course->is_draft_preview ) )
            : ( $can_edit || $can_translate );
        $course = $this->localization_service->enrich_course_response(
            $course,
            $request->get_param( 'lang' ),
            $include_working,
            'site' === (string) $request->get_param( 'locale_fallback' )
        );
        $course = IARF_LMS_Resource_Reader_Service::annotate_download_sources( $course );
        if ( $can_translate ) {
            $assigned_languages = $this->assigned_translation_languages( (int) $course->id );
            $course->capabilities['assigned_translation_languages'] = $assigned_languages;
            $course->localizations = array_values( array_filter( (array) $course->localizations, static function( $row ) use ( $assigned_languages ) {
                return in_array( (string) ( $row['language'] ?? $row['language_code'] ?? '' ), $assigned_languages, true );
            } ) );
            $source_language = IARF_LMS_Localization_Service::normalize_language( $course->source_language ?? 'und' );
            $course->available_languages = array_values( array_filter( (array) ( $course->available_languages ?? [] ), static function( $row ) use ( $assigned_languages, $source_language ) {
                $code = IARF_LMS_Localization_Service::normalize_language( $row['language'] ?? $row['language_code'] ?? '' );
                return $code === $source_language || in_array( $code, $assigned_languages, true );
            } ) );
            // Provider administration remains manager-only. Translators get a
            // read-only player projection for the source and their assigned
            // targets, never raw Drive IDs, version IDs, lineage or ownership.
            $allowed_media_languages = array_values( array_unique( array_merge( [ $source_language ], $assigned_languages ) ) );
            $translator_tracks = [];
            foreach ( (array) ( $course->media_tracks ?? [] ) as $track ) {
                $track = (array) $track;
				$language = IARF_LMS_Localization_Service::normalize_language( $track['language_code'] ?? 'und' );
                if ( ! in_array( $language, $allowed_media_languages, true ) ) continue;
                if ( ! in_array( sanitize_key( $track['role'] ?? '' ), [ 'main', 'dub', 'subtitle', 'transcript' ], true ) ) continue;
				$safe_track = $this->format_translator_media_track( $track, $media_view );
                if ( ! empty( $safe_track['sources'] ) ) $translator_tracks[] = $safe_track;
            }
            $course->media_tracks = $translator_tracks;
            $this->redact_translator_provider_fields( $course );
        } elseif ( ! $can_edit ) {
            $course->available_languages = array_map( [ $this, 'format_public_language' ], (array) ( $course->available_languages ?? [] ) );
			$course->media_tracks        = array_map(
				function ( $track ) use ( $media_view ) {
					return $this->format_public_media_track( $track, $media_view );
				},
				(array) ( $course->media_tracks ?? array() )
			);
            unset( $course->localizations );
        }
        if ( $can_edit ) {
            // Editors retain the complete administration contract, with an
            // additional request-time URL so working local/Drive dubs can be
            // previewed before publication.
			$course->media_tracks                   = array_map(
				function ( $track ) use ( $media_view ) {
					return $this->hydrate_working_media_delivery_urls( $track, $media_view );
				},
				(array) ( $course->media_tracks ?? array() )
			);
            $candidate_id = $this->publication_service->get_active_candidate_revision_id( (int) $course->id );
            $course->candidate_revision_id = $candidate_id;
            $course->active_publication_revision_id = $candidate_id;
            if ( class_exists( 'IARF_LMS_Draft_Status' ) ) {
                $course->draft_status = IARF_LMS_Draft_Status::for_course( (int) $course->id );
            }
            // Editors hydrate the plan form from this read, so its syllabus
            // token must come with it. Managers never read the published
            // snapshot above (resolve_read_source keeps them on the working
            // draft), and this is the same write snapshot get_syllabus_edit
            // hashes; omit the token rather than fail the read if it cannot
            // be taken from that snapshot.
            $syllabus_revision = $this->syllabus_controller()->syllabus_revision_for_course( (int) $course->id );
            if ( is_string( $syllabus_revision ) ) {
                $course->syllabus_revision = $syllabus_revision;
            }
            // Same for the sections token the plan outline was built from:
            // the plan save and the structure save after it fence with it.
            $structure_revision = $this->syllabus_controller()->structure_revision_for_course( (int) $course->id );
            if ( is_string( $structure_revision ) ) {
                $course->structure_revision = $structure_revision;
            }
        }
        $course->feature_flags = $this->course_feature_flags( (int) $course->id );
        $course = IARF_LMS_Resource_Reader_Service::enrich_course( $course );
        if ( $preview_service && ! empty( $course->is_draft_preview ) ) {
            if ( ! $can_edit ) $preview_service->apply_grantee_read_projection( $course );
            $course = IARF_LMS_Recording_Plan::annotate( $course );
            $course = function_exists( 'iarf_network_annotate_course_equivalents' )
                ? iarf_network_annotate_course_equivalents( $course )
                : $course;
            $response = rest_ensure_response( $course );
            if ( $response instanceof WP_REST_Response ) $response->header( 'Cache-Control', 'no-store, private' );
            return $response;
        }
        $course = IARF_LMS_Recording_Plan::annotate( $course );
        $course = function_exists( 'iarf_network_annotate_course_equivalents' )
            ? iarf_network_annotate_course_equivalents( $course )
            : $course;
        return rest_ensure_response( $course );
    }

    public function get_instructors( $request = null ) {
        if ( ! $this->global_authorization_service ) {
            return new WP_Error( 'lms_authorization_unavailable', 'Global LMS authorization is unavailable.', [ 'status' => 503 ] );
        }
        $search = $request && method_exists( $request, 'get_param' )
            ? (string) $request->get_param( 'search' )
            : (string) ( $_GET['search'] ?? '' );
        $per_page = $request && method_exists( $request, 'get_param' )
            ? (int) $request->get_param( 'per_page' )
            : (int) ( $_GET['per_page'] ?? 100 );
        $page = $request && method_exists( $request, 'get_param' )
            ? (int) $request->get_param( 'page' )
            : (int) ( $_GET['page'] ?? 1 );
        $result = $this->global_authorization_service->list_grants( $search, $per_page, $page );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function get_instructor_candidates( $request ) {
        if ( ! $this->global_authorization_service ) {
            return new WP_Error( 'lms_authorization_unavailable', 'Global LMS authorization is unavailable.', [ 'status' => 503 ] );
        }
        $result = $this->global_authorization_service->list_candidates(
            (string) $request->get_param( 'search' ),
            (int) $request->get_param( 'per_page' ),
            (int) $request->get_param( 'page' )
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function add_instructor( $request ) {
        if ( ! $this->global_authorization_service ) {
            return new WP_Error( 'lms_authorization_unavailable', 'Global LMS authorization is unavailable.', [ 'status' => 503 ] );
        }
        $params = (array) $request->get_json_params();
        $result = $this->global_authorization_service->grant(
            (int) ( $params['user_id'] ?? 0 ),
            get_current_user_id(),
            (string) ( $params['reason'] ?? '' )
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function remove_instructor( $request ) {
        if ( ! $this->global_authorization_service ) {
            return new WP_Error( 'lms_authorization_unavailable', 'Global LMS authorization is unavailable.', [ 'status' => 503 ] );
        }
        $params = (array) $request->get_json_params();
        $result = $this->global_authorization_service->revoke(
            (int) $request['id'],
            get_current_user_id(),
            (string) ( $params['reason'] ?? '' )
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function create_course( $request ) {
        $started_at = microtime( true );
        if ( ! $this->migration_ready() ) return $this->migration_pending_error();
        if ( ! function_exists('iarf_user_can_manage_lms_courses') || ! iarf_user_can_manage_lms_courses() ) {
            return new WP_Error( 'forbidden', 'Access denied', ['status' => 403] );
        }

        $params = $this->normalize_identity_params( $request->get_json_params(), true, 0, get_current_user_id() );
        if ( is_wp_error( $params ) ) return $params;
        $id = $this->course_service->create_course( $params );
        if ( is_wp_error( $id ) ) return $id;

        $created_course = IARF_LMS_Permalink_Service::resolve_course( $id );
        $response = [
            'success' => true,
            'id' => $id,
            'slug' => $created_course ? $created_course->slug : '',
            'permalink' => $created_course ? IARF_LMS_Permalink_Service::course_url( $created_course ) : '',
            'activity_id' => $this->course_service->get_publication_activity_id( $id ),
            'content_revision' => (int) ( $this->course_service->get_course_record( $id )->content_revision ?? 1 ),
            'save_state' => 'saved',
            'queued_work' => [],
        ];
        $warning = $this->course_service->get_publication_warning();
        if ( $warning ) $response['warnings'] = [ $warning ];
        if ( class_exists( 'IARF_LMS_Metrics_Service' ) ) IARF_LMS_Metrics_Service::record( 'course_draft_save', IARF_LMS_Metrics_Service::elapsed_ms( $started_at ), $id, [ 'operation' => 'create' ] );
        return $response;
    }

    public function update_course( $request ) {
        $started_at = microtime( true );
        if ( ! $this->migration_ready() ) return $this->migration_pending_error();
        $id = $request['id'];
        // Perm check handled in routes or here
        if ( ! $this->check_edit_perm( $id ) ) return new WP_Error( 'forbidden', 'Access denied', ['status' => 403] );

        $params = $this->normalize_identity_params( $request->get_json_params(), false, (int) $id, get_current_user_id() );
        if ( is_wp_error( $params ) ) return $params;
        $revision_check = $this->localization_service->assert_expected_revision( $id, $params['expected_revision'] ?? null );
        if ( is_wp_error( $revision_check ) ) return $revision_check;
        if ( isset( $params['status'] ) && $params['status'] === 'published' ) {
            return new WP_Error( 'publication_request_required', 'Publish through /publication-requests so integrations are gated.', [ 'status' => 409 ] );
        }
        $existing_course = $this->course_service->get_course_record( $id );
        if ( isset( $params['status'] ) && $existing_course && ! empty( $existing_course->published_revision_id ) && $params['status'] !== $existing_course->status ) {
            return new WP_Error( 'publication_lifecycle_required', 'A published course cannot be archived or unpublished through a draft metadata save.', [ 'status' => 409 ] );
        }
        $result = $this->course_service->update_course( $id, $params );
        if ( is_wp_error( $result ) ) return $result;

        $response = [
            'success' => true,
            'activity_id' => $this->course_service->get_publication_activity_id( $id ),
            'content_revision' => (int) $this->course_service->get_course_record( $id )->content_revision,
            'save_state' => 'saved',
            'queued_work' => [],
        ];
        $warning = $this->course_service->get_publication_warning();
        if ( $warning ) $response['warnings'] = [ $warning ];
        if ( class_exists( 'IARF_LMS_Metrics_Service' ) ) IARF_LMS_Metrics_Service::record( 'course_draft_save', IARF_LMS_Metrics_Service::elapsed_ms( $started_at ), $id, [ 'operation' => 'update' ] );
        return $response;
    }

    public function delete_course( $request ) {
        if ( ! $this->migration_ready() ) return $this->migration_pending_error();
        $id = $request['id'];
        if ( ! $this->check_edit_perm( $id ) ) return new WP_Error( 'forbidden', 'Access denied', ['status' => 403] );
        $result = $this->course_service->delete_course( $id );
        if ( is_wp_error( $result ) ) return $result;
        return ['success' => true];
    }

    public function update_syllabus( $request ) {
        return $this->syllabus_controller()->update_syllabus( $request );
    }

    public function preview_syllabus( $request ) {
        return $this->syllabus_controller()->preview_syllabus( $request );
    }

    public function get_syllabus_edit( $request ) {
        return $this->syllabus_controller()->get_syllabus_edit( $request );
    }

    public function get_syllabus_schema( $request ) {
        return $this->syllabus_controller()->get_syllabus_schema( $request );
    }

    public function patch_syllabus_item( $request ) {
        return $this->syllabus_controller()->patch_syllabus_item( $request );
    }

    public function patch_syllabus_items( $request ) {
        return $this->syllabus_controller()->patch_syllabus_items( $request );
    }

    public function create_syllabus_item( $request ) {
        return $this->syllabus_controller()->create_syllabus_item( $request );
    }

    public function reorder_syllabus( $request ) {
        return $this->syllabus_controller()->reorder_syllabus( $request );
    }

    public function list_course_resources( $request ) {
        return $this->course_resource_controller()->list_resources( $request );
    }

    public function get_course_resource( $request ) {
        return $this->course_resource_controller()->get_resource( $request );
    }

    public function create_course_resource( $request ) {
        return $this->course_resource_controller()->create_resource( $request );
    }

    public function update_course_resource( $request ) {
        return $this->course_resource_controller()->update_resource( $request );
    }

    public function detach_course_resource( $request ) {
        return $this->course_resource_controller()->detach_resource( $request );
    }

    public function search_course_resource_library( $request ) {
        return $this->course_resource_library_controller()->search_library( $request );
    }

    public function read_course_resource_navigation( $request ) {
        return $this->course_resource_library_controller()->read_navigation( $request );
    }

    public function prepare_course_resource_navigation( $request ) {
        return $this->course_resource_library_controller()->prepare_navigation( $request );
    }

    public function resolve_course_resource_start( $request ) {
        return $this->course_resource_library_controller()->resolve_selection( $request );
    }

    public function prepare_course_resource_upload( $request ) {
        return $this->course_resource_workflow_controller()->prepare_upload( $request );
    }

    public function inspect_course_resource_upload( $request ) {
        return $this->course_resource_workflow_controller()->inspect_upload( $request );
    }

    public function complete_course_resource_upload( $request ) {
        return $this->course_resource_workflow_controller()->complete_upload( $request );
    }

    public function cancel_course_resource_upload( $request ) {
        return $this->course_resource_workflow_controller()->cancel_upload( $request );
    }

    private function course_resource_controller() {
        if ( null === $this->course_resource_controller ) {
            $this->course_resource_controller = new IARF_LMS_Course_Resource_Controller(
                function( $course_id ) { return $this->check_edit_perm( (int) $course_id ); },
                $this->course_service
            );
        }
        return $this->course_resource_controller;
    }

    private function course_resource_library_controller() {
        if ( null === $this->course_resource_library_controller ) {
            $this->course_resource_library_controller = new IARF_LMS_Course_Resource_Library_Controller(
                function( $course_id ) { return $this->check_edit_perm( (int) $course_id ); },
                null,
                function() { return $this->migration_ready(); }
            );
        }
        return $this->course_resource_library_controller;
    }

    private function course_resource_workflow_controller() {
        if ( null === $this->course_resource_workflow_controller ) {
            $this->course_resource_workflow_controller = new IARF_LMS_Course_Resource_Workflow_Controller(
                function( $course_id ) { return $this->check_edit_perm( (int) $course_id ); },
                $this->course_resource_controller(),
                $this->course_media_upload_controller(),
                null,
                function( $feature, $course_id = 0 ) { return $this->feature_enabled( $feature, $course_id ); },
                function() { return $this->migration_ready(); }
            );
        }
        return $this->course_resource_workflow_controller;
    }

    private function syllabus_controller() {
        if ( null === $this->syllabus_controller ) {
            $this->syllabus_controller = new IARF_LMS_Syllabus_Controller(
                $this->course_service,
                $this->localization_service,
                function() { return $this->migration_ready(); },
                function() { return $this->migration_pending_error(); },
                function( $course_id ) { return $this->check_edit_perm( $course_id ); }
            );
        }
        return $this->syllabus_controller;
    }

    public function import_course_image( $request ) {
        $service = new IARF_LMS_Course_Image_Import_Service();
        $result = $service->import( (int) $request['id'], (array) $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function get_course_covers( $request ) { return $this->course_cover_controller()->get_cover( $request ); }
    public function get_course_cover_schema( $request ) {
        $operation = $request->get_param( 'operation' );
        if ( in_array( $operation, [ 'start_upload', 'complete_upload' ], true ) ) {
            $schema = 'start_upload' === $operation
                ? IARF_LMS_Cover_Upload_Controller::start_schema()
                : IARF_LMS_Cover_Upload_Controller::complete_schema();
            return rest_ensure_response( $schema );
        }
        return $this->course_cover_controller()->schema( $request );
    }
    public function update_course_covers( $request ) { return $this->course_cover_controller()->update( $request ); }
    public function import_course_cover( $request ) { return $this->course_cover_controller()->import_image( $request ); }
    public function start_course_cover_upload( $request ) { return $this->cover_upload_controller()->start( $request ); }
    public function receive_course_cover_upload( $request ) { return $this->cover_upload_controller()->receive( $request ); }
    public function complete_course_cover_upload( $request ) { return $this->cover_upload_controller()->complete( $request ); }

    private function course_cover_controller() {
        if ( null === $this->course_cover_controller ) {
            $this->course_cover_controller = new IARF_LMS_Course_Cover_Controller(
                $this->course_service,
                function( $course_id ) { return $this->check_edit_perm( $course_id ); }
            );
        }
        return $this->course_cover_controller;
    }

    private function cover_upload_controller() {
        if ( null === $this->cover_upload_controller ) {
            $this->cover_upload_controller = new IARF_LMS_Cover_Upload_Controller(
                function( $course_id ) { return $this->check_edit_perm( $course_id ); },
                null,
                $this->course_service
            );
        }
        return $this->cover_upload_controller;
    }

    public function get_content_languages( $request ) {
        $include_disabled = ! empty( $request['include_disabled'] ) && current_user_can( 'manage_options' );
        return rest_ensure_response( $this->localization_service->get_languages( ! $include_disabled ) );
    }

    public function create_content_language( $request ) {
        $params = (array) $request->get_json_params();
        $result = $this->localization_service->save_registry_language( $params['language_code'] ?? '', $params, true );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function update_content_language( $request ) {
        $result = $this->localization_service->save_registry_language( $request['language'], (array) $request->get_json_params(), false );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function get_course_languages( $request ) {
        $course_id = (int) $request['id'];
        $can_edit = $this->check_edit_perm( $course_id );
        $assigned_languages = $can_edit ? [] : $this->assigned_translation_languages( $course_id );
        $include_working = $can_edit || ! empty( $assigned_languages );
        if ( ! $include_working ) {
            $snapshot = $this->publication_service->get_published_snapshot( $course_id );
            $languages = $this->localization_service->add_learning_content_coverage(
                $course_id,
                (array) ( $snapshot['languages'] ?? [] ),
                false,
                (array) ( $snapshot['localizations'] ?? [] ),
                (array) ( $snapshot['syllabus'] ?? [] ),
                (array) ( $snapshot['media_tracks'] ?? [] )
            );
            $languages = array_values( array_filter( (array) $languages, static function( $row ) {
                return ! empty( $row['source'] ) || ! empty( $row['has_translated_session'] );
            } ) );
            $languages = array_map( [ $this, 'format_public_language' ], $languages );
            return rest_ensure_response( [ 'languages' => $languages, 'content_revision' => (int) ( $snapshot['course']['content_revision'] ?? 0 ) ] );
        }
        $languages = $this->localization_service->get_course_languages( $course_id, true );
        if ( ! $can_edit ) {
            $languages = array_values( array_filter( (array) $languages, static function( $row ) use ( $assigned_languages ) {
                return ! empty( $row['source'] ) || in_array( (string) ( $row['language'] ?? $row['language_code'] ?? '' ), $assigned_languages, true );
            } ) );
        }
        $course = $this->course_service->get_course_record( $course_id );
        return rest_ensure_response( [
            'languages' => $languages,
            'content_revision' => (int) ( $course->content_revision ?? 0 ),
        ] );
    }

    public function replace_course_languages( $request ) {
        if ( ! $this->feature_enabled( 'localization_editor', (int) $request['id'] ) ) return $this->feature_disabled( 'Localization editor' );
        $params = (array) $request->get_json_params();
        $result = $this->localization_service->replace_course_languages( (int) $request['id'], $params['languages'] ?? [], $params['expected_revision'] ?? null );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function get_translation_assignees( $request ) {
        $course_id = (int) $request['id'];
        if ( ! $this->feature_enabled( 'localization_editor', $course_id ) ) return $this->feature_disabled( 'Localization editor' );
        // Pending and suspended accounts cannot be assigned. When the approval
        // lookup fails, nobody is offered.
        $unapproved = iarf_unapproved_user_ids();
        if ( false === $unapproved ) return rest_ensure_response( [ 'users' => [], 'truncated' => false ] );
        $limit  = 20;
        $search = trim( sanitize_text_field( (string) $request->get_param( 'search' ) ) );
        $keep   = array_slice( array_values( array_unique( array_filter( array_map( 'absint', explode( ',', (string) $request->get_param( 'include' ) ) ) ) ) ), 0, 5 );
        $base   = [
            'fields' => [ 'ID', 'display_name', 'user_login' ],
            'orderby' => 'display_name',
            'order' => 'ASC',
            'exclude' => $unapproved,
        ];
        // Names only: an address or a login never matches, so a search cannot show who holds one.
        $matches = get_users( $base + [ 'number' => $limit + 1 ] + ( '' === $search ? [] : [
            'search' => '*' . $search . '*',
            'search_columns' => [ 'display_name' ],
        ] ) );
        // A person already chosen stays in the list, so a saved choice keeps its name beyond the first matches.
        $kept = $keep ? get_users( $base + [ 'include' => $keep ] ) : [];
        $seen  = [];
        $users = [];
        foreach ( array_merge( (array) $kept, array_slice( (array) $matches, 0, $limit ) ) as $user ) {
            if ( isset( $seen[ (int) $user->ID ] ) ) continue;
            $seen[ (int) $user->ID ] = true;
            $users[] = [
                'id' => (int) $user->ID,
                'display_name' => (string) ( $user->display_name ?: $user->user_login ),
            ];
        }
        return rest_ensure_response( [
            'users' => $users,
            'truncated' => count( (array) $matches ) > $limit,
        ] );
    }

    public function get_localizations( $request ) {
        $course_id = (int) $request['id'];
        $filters = [
            'entity_type' => $request->get_param( 'entity_type' ),
            'entity_id' => $request->get_param( 'entity_id' ),
            'language' => $request->get_param( 'language' ),
        ];
        $can_edit = $this->check_edit_perm( $course_id );
        $can_translate = $this->is_assigned_translator( $course_id, $filters['language'] );
        if ( ! $can_edit && ! $can_translate ) {
            $snapshot = $this->publication_service->get_published_snapshot( $course_id );
            $rows = array_values( array_filter( (array) ( $snapshot['localizations'] ?? [] ), function( $row ) use ( $filters ) {
                return ( empty( $filters['entity_type'] ) || $row['entity_type'] === $filters['entity_type'] )
                    && ( empty( $filters['entity_id'] ) || (int) $row['entity_id'] === (int) $filters['entity_id'] )
                    && ( empty( $filters['language'] ) || ( $row['language'] ?? $row['language_code'] ) === IARF_LMS_Localization_Service::normalize_language( $filters['language'] ) );
            } ) );
            $rows = $this->public_localization_rows( $course_id, $snapshot, $rows );
            $rows = array_map( [ $this, 'format_public_localization' ], $rows );
            return rest_ensure_response( [ 'localizations' => $rows, 'content_revision' => (int) ( $snapshot['course']['content_revision'] ?? 0 ) ] );
        }
        $rows = $this->localization_service->get_localizations( $course_id, $filters, true );
        if ( ! $can_edit ) {
            $assigned_languages = $this->assigned_translation_languages( $course_id );
            $rows = array_values( array_filter( $rows, static function( $row ) use ( $assigned_languages ) {
                return in_array( (string) ( $row['language'] ?? $row['language_code'] ?? '' ), $assigned_languages, true );
            } ) );
            // A session-scoped grant reads only its own session's working
            // translations; the source entities below stay readable context.
            if ( class_exists( 'IARF_LMS_Translation_Access' ) ) {
                $reader_id = get_current_user_id();
                $rows = array_values( array_filter( $rows, static function( $row ) use ( $course_id, $reader_id ) {
                    return IARF_LMS_Translation_Access::can_read_entity(
                        $reader_id,
                        $course_id,
                        (string) ( $row['language'] ?? $row['language_code'] ?? '' ),
                        (string) ( $row['entity_type'] ?? '' ),
                        (int) ( $row['entity_id'] ?? 0 )
                    );
                } ) );
            }
        }
        $rows = $this->add_localization_actor_names( $rows );
        $source_entities = $this->localization_service->get_source_entities( $course_id );
        if ( is_wp_error( $source_entities ) ) return $source_entities;
        return rest_ensure_response( [
            'localizations' => $rows,
            'source_entities' => $source_entities,
            'content_revision' => (int) $this->course_service->get_course_record( $course_id )->content_revision,
        ] );
    }

    /**
     * Attach translator and approver display names to working rows in one
     * users query for the whole response, never one per row.
     */
    private function add_localization_actor_names( $rows ) {
        $ids = [];
        foreach ( (array) $rows as $row ) {
            foreach ( [ 'translator_user_id', 'reviewer_user_id' ] as $field ) {
                $id = (int) ( $row[ $field ] ?? 0 );
                if ( $id > 0 ) $ids[ $id ] = true;
            }
        }
        $names = class_exists( 'IARF_LMS_Localization_Service' )
            ? IARF_LMS_Localization_Service::actor_display_names( array_keys( $ids ) )
            : [];
        foreach ( $rows as &$row ) {
            $row = (array) $row;
            $row['translator_name'] = $names[ (int) ( $row['translator_user_id'] ?? 0 ) ] ?? null;
            $row['reviewer_name'] = $names[ (int) ( $row['reviewer_user_id'] ?? 0 ) ] ?? null;
        }
        unset( $row );
        return $rows;
    }

    public function list_translation_invitations( $request ) {
        if ( ! $this->translation_invitation_service ) return new WP_Error( 'translation_invites_unavailable', 'Translator invitations are unavailable until the LMS migration completes.', [ 'status' => 503 ] );
        $result = $this->translation_invitation_service->list_for_course( (int) $request['id'], get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( [ 'invitations' => $result ] );
    }

    public function create_translation_invitation( $request ) {
        if ( ! $this->translation_invitation_service ) return new WP_Error( 'translation_invites_unavailable', 'Translator invitations are unavailable until the LMS migration completes.', [ 'status' => 503 ] );
        $params = (array) $request->get_json_params();
        // Until the translation-access step is applied the recipient and
        // end-date columns do not exist, so a new invitation would silently
        // be stored as an open link. Refuse instead for the few minutes
        // between deploy and apply on release day.
        if ( class_exists( 'IARF_LMS_DB_Installer' ) && ! IARF_LMS_DB_Installer::translation_access_ready() ) {
            return new WP_Error( 'translation_access_schema_pending', 'Translator invitations are not available until the LMS update finishes. Try again shortly.', [ 'status' => 503 ] );
        }
        $recipient_user_id = isset( $params['recipient_user_id'] ) ? absint( $params['recipient_user_id'] ) : 0;
        if ( ! $recipient_user_id ) {
            return new WP_Error( 'translation_invite_recipient_required', 'Choose the person this invitation is for.', [ 'status' => 400 ] );
        }
        $result = $this->translation_invitation_service->create(
            (int) $request['id'],
            $params['language'] ?? '',
            $params['capabilities'] ?? [],
            $params['expires_in_hours'] ?? IARF_LMS_Translation_Invitation_Service::DEFAULT_EXPIRY_HOURS,
            get_current_user_id(),
            $request->get_header( 'Idempotency-Key' ),
            [
                'recipient_user_id' => $recipient_user_id,
                'access_until' => $params['access_until'] ?? null,
            ]
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function revoke_translation_invitation( $request ) {
        if ( ! $this->translation_invitation_service ) return new WP_Error( 'translation_invites_unavailable', 'Translator invitations are unavailable until the LMS migration completes.', [ 'status' => 503 ] );
        $result = $this->translation_invitation_service->revoke( (int) $request['id'], (int) $request['invite_id'], get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function claim_translation_invitation( $request ) {
        if ( ! is_user_logged_in() ) return new WP_Error( 'login_required', 'Sign in before claiming a translator invitation.', [ 'status' => 401 ] );
        if ( ! $this->translation_invitation_service ) return new WP_Error( 'translation_invites_unavailable', 'Translator invitations are unavailable until the LMS migration completes.', [ 'status' => 503 ] );
        $params = (array) $request->get_json_params();
        $result = $this->translation_invitation_service->claim( $params['token'] ?? '', get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function get_translation_workspace( $request ) {
        $course_id = (int) $request['id'];
        if ( ! $this->feature_enabled( 'localization_editor', $course_id ) ) return $this->feature_disabled( 'Localization editor' );
        $result = $this->localization_service->get_translation_workspace(
            $course_id,
            $request['language'],
            [
                'page' => $request->get_param( 'page' ),
                'per_page' => $request->get_param( 'per_page' ),
                'entity_type' => $request->get_param( 'entity_type' ),
                'entity_id' => $request->get_param( 'entity_id' ),
                'status' => $request->get_param( 'status' ),
                'search' => $request->get_param( 'search' ),
            ],
            get_current_user_id()
        );
        if ( is_wp_error( $result ) ) return $result;
        $response = new WP_REST_Response( $result, 200 );
        $response->header( 'X-WP-Total', (int) $result['total'] );
        $response->header( 'X-WP-TotalPages', (int) $result['total_pages'] );
        return $response;
    }

    public function get_subtitle_workspace( $request ) {
        $course_id = (int) $request['id'];
        if ( ! $this->feature_enabled( 'localization_editor', $course_id ) ) return $this->feature_disabled( 'Localization editor' );
        if ( ! $this->subtitle_workspace_service ) return new WP_Error( 'subtitle_workspace_unavailable', 'The subtitle workspace service is unavailable.', [ 'status' => 503 ] );
        $timeline = $this->subtitle_workspace_service->resolve_timeline( $course_id, $request['entity_type'], (int) $request['entity_id'], $request['language'], $request->get_param( 'timeline_group' ), $request->get_param( 'target_language' ) ?: '', get_current_user_id() );
        if ( is_wp_error( $timeline ) ) return $timeline;
        $mode = (string) ( $request->get_param( 'response_mode' ) ?: 'full' );
        if ( ! in_array( $mode, [ 'full', 'summary', 'cues' ], true ) ) return new WP_Error( 'subtitle_response_mode_invalid', 'response_mode must be full, summary, or cues.', [ 'status' => 400 ] );
        $offset = $request->get_param( 'cue_offset' );
        $limit = $request->get_param( 'cue_limit' );
        if ( 'cues' === $mode && ( null === $offset || null === $limit || (int) $offset < 0 || (int) $limit < 1 || (int) $limit > 200 ) ) return new WP_Error( 'subtitle_cue_page_invalid', 'cues mode requires cue_offset and cue_limit from 1 to 200.', [ 'status' => 400 ] );
        $result = $this->subtitle_workspace_service->get_workspace(
            $course_id,
            $request['entity_type'],
            (int) $request['entity_id'],
            $request['language'],
            $timeline,
            $request->get_param( 'target_language' ) ?: '',
            get_current_user_id()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $this->subtitle_workspace_service->project_workspace( $result, $mode, (int) $offset, (int) $limit ) );
    }

    public function save_subtitle_workspace( $request ) {
        $course_id = (int) $request['id'];
        if ( ! $this->feature_enabled( 'localization_editor', $course_id ) ) return $this->feature_disabled( 'Localization editor' );
        if ( ! $this->subtitle_workspace_service ) return new WP_Error( 'subtitle_workspace_unavailable', 'The subtitle workspace service is unavailable.', [ 'status' => 503 ] );
        $params = (array) $request->get_json_params();
        $timeline = $this->subtitle_workspace_service->resolve_timeline( $course_id, $request['entity_type'], (int) $request['entity_id'], $request['language'], $request->get_param( 'timeline_group' ) ?: ( $params['timeline_group'] ?? null ), $request->get_param( 'target_language' ) ?: ( $params['target_language'] ?? '' ), get_current_user_id() );
        if ( is_wp_error( $timeline ) ) return $timeline;
        $result = $this->subtitle_workspace_service->save_workspace(
            $course_id,
            $request['entity_type'],
            (int) $request['entity_id'],
            $request['language'],
            $timeline,
            $request->get_param( 'target_language' ) ?: ( $params['target_language'] ?? '' ),
            $params['expected_draft_revision'] ?? null,
            $params['expected_source_hash'] ?? '',
            $params['cues'] ?? null,
            get_current_user_id(),
            $params['expected_timing_hash'] ?? '',
            $params['expected_target_hash'] ?? ''
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    /** Bootstrap one new canonical subtitle track from bounded timed-text JSON input. */
    public function import_subtitle_text( $request ) {
        return $this->course_media_upload_controller()->import_subtitle_text( $request );
    }

    /** Apply one saved subtitle workspace draft without accepting binary MCP input. */
    public function apply_subtitle_workspace( $request ) {
        $course_id = (int) $request['id'];
        if ( ! $this->feature_enabled( 'localization_editor', $course_id ) ) return $this->feature_disabled( 'Localization editor' );
        if ( ! $this->subtitle_workspace_service ) return new WP_Error( 'subtitle_workspace_unavailable', 'The subtitle workspace service is unavailable.', [ 'status' => 503 ] );
        $params = (array) $request->get_json_params();
        $timeline_group = $this->subtitle_workspace_service->resolve_timeline( $course_id, $request['entity_type'], (int) $request['entity_id'], $request['language'], $request->get_param( 'timeline_group' ) ?: ( $params['timeline_group'] ?? null ), $request->get_param( 'target_language' ) ?: ( $params['target_language'] ?? '' ), get_current_user_id() );
        if ( is_wp_error( $timeline_group ) ) return $timeline_group;
        $target_language = $request->get_param( 'target_language' ) ?: ( $params['target_language'] ?? '' );
        $workspace = $this->subtitle_workspace_service->get_workspace(
            $course_id,
            $request['entity_type'],
            (int) $request['entity_id'],
            $request['language'],
            $timeline_group,
            $target_language,
            get_current_user_id()
        );
        if ( is_wp_error( $workspace ) ) return $workspace;
        // A bound target track refuses apply for everyone (TR-63a3);
        // unbinding lifts the refusal.
        if ( ! empty( $workspace['pandrator_bound'] ) ) {
            $bound_ref = is_array( $workspace['pandrator_bound'] ) ? (string) ( $workspace['pandrator_bound']['ref'] ?? '' ) : '';
            return new WP_Error( 'pandrator_bound_track', 'These subtitles are reviewed in Pandrator and cannot be applied from here.', [ 'status' => 409, 'ref' => $bound_ref ] );
        }

        $expected_draft_revision = isset( $params['expected_draft_revision'] ) ? (int) $params['expected_draft_revision'] : -1;
        $expected_revision = isset( $params['expected_revision'] ) ? (int) $params['expected_revision'] : 0;
        $expected_source_hash = strtolower( trim( (string) ( $params['expected_source_hash'] ?? '' ) ) );
        if ( $expected_draft_revision < 1 || $expected_draft_revision !== (int) ( $workspace['draft_revision'] ?? 0 ) ) {
            return new WP_Error( 'subtitle_draft_revision_conflict', 'Reload the subtitle workspace before applying its saved draft.', [ 'status' => 409, 'draft_revision' => (int) ( $workspace['draft_revision'] ?? 0 ) ] );
        }
        if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected_source_hash ) || ! hash_equals( (string) ( $workspace['source_hash'] ?? '' ), $expected_source_hash ) ) {
            return new WP_Error( 'subtitle_draft_source_conflict', 'The canonical source subtitle changed. Reload before applying this draft.', [ 'status' => 409, 'source_hash' => (string) ( $workspace['source_hash'] ?? '' ) ] );
        }
        // Target-basis applies pin the exact canonical target the draft was
        // written against: any target replacement (text or timing) conflicts.
        // The guard is required whenever a canonical target exists and may be
        // absent only for source-mode or first-translation applies.
        $expected_timing_hash = strtolower( trim( (string) ( $params['expected_timing_hash'] ?? '' ) ) );
        $expected_target_hash = strtolower( trim( (string) ( $params['expected_target_hash'] ?? '' ) ) );
        foreach ( [ 'timing' => $expected_timing_hash, 'target' => $expected_target_hash ] as $kind => $hash ) {
            if ( '' !== $hash && ! preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
                return new WP_Error( 'subtitle_draft_timing_hash_required', 'expected_' . $kind . '_hash must be a SHA-256 hash.', [ 'status' => 400 ] );
            }
        }
        $workspace_target_hash = strtolower( (string) ( $workspace['target_hash'] ?? '' ) );
        if ( '' !== $workspace_target_hash ) {
            if ( '' === $expected_target_hash ) {
                return new WP_Error( 'subtitle_draft_target_hash_required', 'expected_target_hash must be the current canonical target subtitle hash.', [ 'status' => 400, 'target_hash' => $workspace_target_hash ] );
            }
            if ( ! hash_equals( $workspace_target_hash, $expected_target_hash ) ) {
                return new WP_Error( 'subtitle_draft_target_conflict', 'The canonical target subtitle changed. Reload before applying this draft.', [ 'status' => 409, 'target_hash' => $workspace_target_hash ] );
            }
        }
        if ( '' !== $expected_timing_hash && '' !== (string) ( $workspace['draft_timing_hash'] ?? '' )
            && ! hash_equals( strtolower( (string) $workspace['draft_timing_hash'] ), $expected_timing_hash ) ) {
            return new WP_Error( 'subtitle_draft_timing_conflict', 'The subtitle timing changed. Reload before applying this draft.', [ 'status' => 409, 'timing_hash' => (string) ( $workspace['draft_timing_hash'] ?? '' ) ] );
        }
        if ( $expected_revision < 1 || $expected_revision !== (int) ( $workspace['content_revision'] ?? 0 ) ) {
            return new WP_Error( 'course_revision_conflict', 'The course changed. Reload before applying this subtitle draft.', [ 'status' => 409, 'content_revision' => (int) ( $workspace['content_revision'] ?? 0 ) ] );
        }
        if ( ! empty( $workspace['is_stale'] ) ) return new WP_Error( 'subtitle_draft_source_conflict', 'The saved subtitle draft is stale. Reload before applying it.', [ 'status' => 409 ] );
        if ( empty( $workspace['can_apply'] ) ) return new WP_Error( 'forbidden', 'This actor may save this subtitle draft but may not apply it to the course.', [ 'status' => 403 ] );
        foreach ( (array) ( $workspace['draft_cues'] ?? [] ) as $cue ) {
            if ( '' === trim( (string) ( $cue['text'] ?? '' ) ) ) return new WP_Error( 'subtitle_draft_incomplete', 'Every subtitle cue must contain text before the draft can be applied.', [ 'status' => 409 ] );
        }

        $vtt = $this->subtitle_workspace_service->render_vtt( (array) ( $workspace['draft_cues'] ?? [] ) );
        if ( is_wp_error( $vtt ) ) return $vtt;
        // WordPress loads this file in wp-admin only.
        if ( ! function_exists( 'wp_tempnam' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
        $temporary_file = wp_tempnam( 'lms-subtitle-workspace.vtt' );
        if ( ! $temporary_file || false === file_put_contents( $temporary_file, $vtt ) ) {
            if ( $temporary_file ) @unlink( $temporary_file );
            return new WP_Error( 'subtitle_apply_file_write_failed', 'The saved subtitle draft could not be staged for canonical application.', [ 'status' => 500 ] );
        }
        $file = [
            'name' => 'source-' . sanitize_file_name( (string) $request['language'] ) . '.vtt',
            'tmp_name' => $temporary_file,
            'type' => 'text/vtt',
            'size' => strlen( $vtt ),
            'error' => UPLOAD_ERR_OK,
        ];
        try {
            $source_mode = (string) ( $workspace['language'] ?? '' ) === (string) ( $workspace['source_language'] ?? '' );
            if ( $source_mode ) {
                if ( ! $this->source_subtitle_revision_service || empty( $workspace['source_revision_context'] ) ) {
                    return new WP_Error( 'source_subtitles_not_available', 'The source subtitle revision context is unavailable.', [ 'status' => 503 ] );
                }
                $source_context = (array) $workspace['source_revision_context'];
                $result = $this->source_subtitle_revision_service->replace(
                    $course_id,
                    [
                        'target_language' => $target_language ?: (string) $request['language'],
                        'track_id' => (int) ( $source_context['track_id'] ?? 0 ),
                        'source_id' => (int) ( $source_context['source_id'] ?? 0 ),
                        'expected_revision' => $expected_revision,
                        'expected_library_version_id' => (int) ( $source_context['expected_library_version_id'] ?? 0 ),
                        'expected_source_hash' => $expected_source_hash,
                        'idempotency_key' => (string) ( $params['idempotency_key'] ?? '' ),
                    ],
                    $file,
                    get_current_user_id()
                );
            } else {
                if ( ! $this->check_edit_perm( $course_id ) ) return new WP_Error( 'forbidden', 'Only a course manager may apply translated subtitles.', [ 'status' => 403 ] );
                $upload = new WP_REST_Request( 'POST', '/iarf-lms/v1/courses/' . $course_id . '/media-uploads/file' );
                $upload->set_url_params( [ 'id' => $course_id ] );
                $upload_body = [
                    'entity_type' => (string) $request['entity_type'],
                    'entity_id' => (int) $request['entity_id'],
                    'role' => 'subtitle',
                    'language' => (string) $request['language'],
                    'timeline_group' => (string) ( $workspace['timeline_group'] ?? $timeline_group ),
                    'expected_revision' => $expected_revision,
                ];
                if ( ! empty( $workspace['target_track_id'] ) ) $upload_body['track_id'] = (int) $workspace['target_track_id'];
                $upload->set_body_params( $upload_body );
                $upload->set_file_params( [ 'file' => $file ] );
                $result = $this->upload_course_media_file( $upload );
            }
        } finally {
            @unlink( $temporary_file );
        }
        if ( is_wp_error( $result ) ) return $result;
        // The saved draft moves onto the file just written, so the window reopens on what the server holds.
        $rebound = $this->subtitle_workspace_service->rebind_draft(
            $course_id,
            $request['entity_type'],
            (int) $request['entity_id'],
            $request['language'],
            $timeline_group,
            $target_language,
            get_current_user_id()
        );
        if ( is_wp_error( $rebound ) ) {
            return new WP_Error( 'subtitle_draft_rebind_failed', 'The subtitles were applied, but the saved draft could not be moved to them. Reload the subtitle workspace before saving.', [ 'status' => 500 ] );
        }
        return rest_ensure_response( $result );
    }

    /** Staff-only Pandrator connection settings (secrets are flags, never values). */
    public function get_pandrator_settings( $request = null ) {
        if ( ! class_exists( 'IARF_Pandrator_Settings' ) ) return new WP_Error( 'pandrator_settings_unavailable', 'The Pandrator connection settings are unavailable.', [ 'status' => 503 ] );
        return rest_ensure_response( IARF_Pandrator_Settings::public_settings() );
    }

    public function update_pandrator_settings( $request ) {
        if ( ! class_exists( 'IARF_Pandrator_Settings' ) ) return new WP_Error( 'pandrator_settings_unavailable', 'The Pandrator connection settings are unavailable.', [ 'status' => 503 ] );
        $params = method_exists( $request, 'get_json_params' ) ? (array) $request->get_json_params() : [];
        if ( [] === $params && method_exists( $request, 'get_params' ) ) $params = (array) $request->get_params();
        $saved = IARF_Pandrator_Settings::save( $params );
        if ( is_wp_error( $saved ) ) return $saved;
        // Record the connection token's own id now, so attribution from
        // Pandrator heads can be trusted only from our own token (fix 11).
        if ( ! empty( $saved['enabled'] ) && '' !== (string) ( $saved['origin'] ?? '' ) && class_exists( 'IARF_Pandrator_Client' ) ) {
            $token_id = ( new IARF_Pandrator_Client( $saved ) )->get_current_token_id();
            if ( null !== $token_id ) IARF_Pandrator_Settings::record_token_id( $token_id );
        }
        return rest_ensure_response( IARF_Pandrator_Settings::public_settings() );
    }

    /** N3 pandrator_status: connection state and bindings, staff only. */
    public function get_pandrator_status( $request = null ) {
        if ( ! class_exists( 'IARF_LMS_Pandrator_Binding_Service' ) ) return new WP_Error( 'pandrator_bindings_unavailable', 'Pandrator bindings are unavailable.', [ 'status' => 503 ] );
        $status = ( new IARF_LMS_Pandrator_Binding_Service() )->status();
        return is_wp_error( $status ) ? $status : rest_ensure_response( $status );
    }

    /** N3 pandrator_retry: send waiting outbox entries at once (staff only). */
    public function retry_pandrator( $request ) {
        if ( ! class_exists( 'IARF_LMS_Pandrator_Binding_Service' ) ) return new WP_Error( 'pandrator_bindings_unavailable', 'Pandrator bindings are unavailable.', [ 'status' => 503 ] );
        $params = method_exists( $request, 'get_json_params' ) ? (array) $request->get_json_params() : [];
        if ( [] === $params && method_exists( $request, 'get_params' ) ) $params = (array) $request->get_params();
        $entry_id = isset( $params['entry_id'] ) && null !== $params['entry_id'] && '' !== $params['entry_id'] ? (int) $params['entry_id'] : null;
        $result = ( new IARF_LMS_Pandrator_Binding_Service() )->retry( $entry_id, get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    /** Bind one course recording to a Pandrator translation project (staff only). */
    public function bind_pandrator( $request ) {
        if ( ! class_exists( 'IARF_LMS_Pandrator_Binding_Service' ) ) return new WP_Error( 'pandrator_bindings_unavailable', 'Pandrator bindings are unavailable.', [ 'status' => 503 ] );
        $params = method_exists( $request, 'get_json_params' ) ? (array) $request->get_json_params() : [];
        $params['course_id'] = (int) $request['id'];
        $result = ( new IARF_LMS_Pandrator_Binding_Service() )->bind( $params, get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    /** Remove one language, or the whole binding (staff only). */
    public function unbind_pandrator( $request ) {
        if ( ! class_exists( 'IARF_LMS_Pandrator_Binding_Service' ) ) return new WP_Error( 'pandrator_bindings_unavailable', 'Pandrator bindings are unavailable.', [ 'status' => 503 ] );
        $params = method_exists( $request, 'get_json_params' ) ? (array) $request->get_json_params() : [];
        $params['course_id'] = (int) $request['id'];
        $result = ( new IARF_LMS_Pandrator_Binding_Service() )->unbind( $params, get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    /** N3 fetch_pandrator_outputs: import a Pandrator head on request and list dubs (staff only). */
    public function fetch_pandrator_outputs( $request ) {
        if ( ! class_exists( 'IARF_LMS_Pandrator_Binding_Service' ) ) return new WP_Error( 'pandrator_bindings_unavailable', 'Pandrator bindings are unavailable.', [ 'status' => 503 ] );
        $params = method_exists( $request, 'get_json_params' ) ? (array) $request->get_json_params() : [];
        $params['course_id'] = (int) $request['id'];
        $result = ( new IARF_LMS_Pandrator_Binding_Service() )->fetch_pandrator_outputs( $params, get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function check_pandrator_binding_permission( $request ) {
        unset( $request );
        if ( current_user_can( 'manage_options' ) ) return true;
        return new WP_Error( 'forbidden', 'Only administrators may change Pandrator bindings.', [ 'status' => 403 ] );
    }

    public function save_translation_drafts( $request ) {
        $course_id = (int) $request['id'];
        if ( ! $this->feature_enabled( 'localization_editor', $course_id ) ) return $this->feature_disabled( 'Localization editor' );
        $params = (array) $request->get_json_params();
        $result = $this->localization_service->save_translation_drafts(
            $course_id,
            $request['language'],
            $params['units'] ?? [],
            $params['expected_revision'] ?? null,
            $params['source_language'] ?? '',
            $params['provenance'] ?? 'manual'
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( self::project_translation_drafts_reply( $result ) );
    }

    /**
     * Project a draft-save reply onto revisions and statuses only.
     *
     * Translated titles and descriptions stay in the workspace read; a batch
     * save confirms which units moved, in the order they were requested.
     */
    public static function project_translation_drafts_reply( array $result ): array {
        $localizations = [];
        foreach ( is_array( $result['localizations'] ?? null ) ? $result['localizations'] : [] as $row ) {
            if ( ! is_array( $row ) ) continue;
            $localizations[] = [
                'entity_type' => (string) ( $row['entity_type'] ?? '' ),
                'entity_id' => (int) ( $row['entity_id'] ?? 0 ),
                'status' => (string) ( $row['status'] ?? '' ),
                'revision' => (int) ( $row['revision'] ?? 0 ),
                'is_stale' => (bool) ( $row['is_stale'] ?? false ),
            ];
        }
        return [
            'localizations' => $localizations,
            'updated' => (int) ( $result['updated'] ?? 0 ),
            'unchanged' => (int) ( $result['unchanged'] ?? 0 ),
            'content_revision' => (int) ( $result['content_revision'] ?? 0 ),
        ];
    }

    public function transition_translation_batch( $request ) {
        $course_id = (int) $request['id'];
        if ( ! $this->feature_enabled( 'localization_editor', $course_id ) ) return $this->feature_disabled( 'Localization editor' );
        $params = (array) $request->get_json_params();
        $status = sanitize_key( $params['status'] ?? '' );
        if ( 'approved' === $status ) {
            $user_id = get_current_user_id();
            foreach ( (array) ( $params['units'] ?? [] ) as $unit ) {
                if ( ! is_array( $unit ) ) continue;
                $may_approve = class_exists( 'IARF_LMS_Translation_Access' )
                    && IARF_LMS_Translation_Access::can_approve_entity( $user_id, $course_id, (string) $request['language'], sanitize_key( (string) ( $unit['entity_type'] ?? '' ) ), (int) ( $unit['entity_id'] ?? 0 ) );
                if ( ! $may_approve ) {
                    return new WP_Error( 'reviewer_required', 'Only a course manager, the declared reviewer or a shared editor may approve localizations.', [ 'status' => 403 ] );
                }
            }
        }
        $result = $this->localization_service->transition_translation_batch(
            $course_id,
            $request['language'],
            $params['units'] ?? [],
            $status,
            $params['expected_revision'] ?? null,
            $params['source_language'] ?? '',
            $params['review_notes'] ?? null
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function save_localization( $request ) {
        if ( ! $this->feature_enabled( 'localization_editor', (int) $request['id'] ) ) return $this->feature_disabled( 'Localization editor' );
        $params = (array) $request->get_json_params();
        $result = $this->localization_service->save_localization(
            (int) $request['id'], sanitize_key( $request['entity_type'] ), (int) $request['entity_id'],
            $request['language'], $params
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function update_translation_source( $request ) {
        $course_id = (int) $request['id'];
        if ( ! $this->check_edit_perm( $course_id ) ) {
            return new WP_Error( 'forbidden', 'Only course managers may edit canonical source text.', [ 'status' => 403 ] );
        }
        $result = $this->course_service->update_translation_source(
            $course_id,
            (string) $request['entity_type'],
            (int) $request['entity_id'],
            (array) $request->get_json_params()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function transition_localization( $request ) {
        if ( ! $this->feature_enabled( 'localization_editor', (int) $request['id'] ) ) return $this->feature_disabled( 'Localization editor' );
        $params = (array) $request->get_json_params();
        $status = sanitize_key( $params['status'] ?? '' );
        if ( in_array( $status, [ 'approved', 'published' ], true ) ) {
            $may_approve = class_exists( 'IARF_LMS_Translation_Access' )
                && IARF_LMS_Translation_Access::can_approve_entity( get_current_user_id(), (int) $request['id'], (string) $request['language'], sanitize_key( (string) $request['entity_type'] ), (int) $request['entity_id'] );
            if ( ! $may_approve ) {
                return new WP_Error( 'reviewer_required', 'Only a course manager, the declared reviewer or a shared editor may approve or publish a localization.', [ 'status' => 403 ] );
            }
        }
        $result = $this->localization_service->transition_localization(
            (int) $request['id'], sanitize_key( $request['entity_type'] ), (int) $request['entity_id'], $request['language'],
            $status, $params['expected_revision'] ?? null, $params['review_notes'] ?? null, $params['source_hash'] ?? null
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function get_media_tracks( $request ) { return $this->course_media_track_controller()->get_media_tracks( $request ); }


    public function save_media_track( $request ) { return $this->course_media_track_controller()->save_media_track( $request ); }

    public function delete_media_track( $request ) { return $this->course_media_track_controller()->delete_media_track( $request ); }

    public function delivery_preflight( $request ) {
        return ( new IARF_LMS_Session_Delivery_Controller( [ $this, 'check_edit_permission' ] ) )->preflight( $request );
    }

    public function request_publication( $request ) {
        $started_at = microtime( true );
        if ( ! $this->feature_enabled( 'async_publication', (int) $request['id'] ) ) return $this->feature_disabled( 'Asynchronous publication' );
        $params = (array) $request->get_json_params();
        $result = $this->publication_service->request_publication(
            (int) $request['id'],
            $params['expected_revision'] ?? null,
            get_current_user_id(),
            $params['zoom_policy'] ?? null,
            $params['notification_policy'] ?? null,
            $params['expected_preview_token'] ?? null,
            $params['acknowledge_published_translation_removal'] ?? false
        );
        if ( is_wp_error( $result ) ) return $result;
        if ( class_exists( 'IARF_LMS_Metrics_Service' ) ) IARF_LMS_Metrics_Service::record( 'publication_request', IARF_LMS_Metrics_Service::elapsed_ms( $started_at ), (int) $request['id'] );
        $response = new WP_REST_Response( $result, 202 );
        return $response;
    }

    public static function publication_request_schema() {
        return [ 'type' => 'object', 'required' => [ 'expected_revision' ], 'additionalProperties' => false,
            'properties' => [
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1 ],
                'expected_preview_token' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'minLength' => 64, 'maxLength' => 64 ],
                'acknowledge_published_translation_removal' => [ 'type' => 'boolean', 'default' => false, 'description' => 'Only after reviewing the publication preview, explicitly accept removal of previously published translations; requires expected_preview_token.' ],
                'zoom_policy' => [ 'type' => 'string', 'enum' => [ 'required', 'defer' ], 'default' => 'required',
                    'description' => 'New requests default to required, which preflights Zoom; defer retains meeting intent for later reconciliation. Omit on a reviewed retry to retain its immutable policy.' ],
                'notification_policy' => [ 'type' => 'object', 'additionalProperties' => false,
                    'description' => 'Frozen on the publication request. Omit on retries to preserve the original policy; explicit changes for the same revision conflict.',
                    'properties' => [
                        'announcements' => [ 'type' => 'string', 'enum' => [ 'default', 'suppress' ], 'description' => 'suppress publishes calendar listings without course, resource or calendar announcements.' ],
                        'reminders' => [ 'type' => 'string', 'enum' => [ 'inherit', 'suppress' ], 'description' => 'Independent of announcements. inherit respects existing reminder opt-ins; suppress also blocks pending reminders.' ],
                    ] ],
            ] ];
    }

    public function get_publication_schema( $request ) {
        return rest_ensure_response( self::publication_request_schema() );
    }

    public function cancel_publication_request( $request ) {
        $params = (array) $request->get_json_params();
        $result = $this->publication_service->cancel_publication_request( (int) $request['id'], (int) $request['revision_id'], $params['expected_revision'] ?? null, get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function get_publication_request( $request ) {
        return rest_ensure_response( $this->publication_service->publication_status( (int) $request['id'], (int) $request['revision_id'] ) );
    }

    public function get_current_publication( $request ) {
        return rest_ensure_response( $this->publication_service->current_publication_status( (int) $request['id'] ) );
    }

    public function get_publication_preview( $request ) {
        if ( ! $this->feature_enabled( 'async_publication', (int) $request['id'] ) ) return $this->feature_disabled( 'Asynchronous publication' );
        $query = $request->get_query_params();
        $result = $this->publication_service->preview_publication(
            (int) $request['id'], $request->get_param( 'expected_revision' ), rest_sanitize_boolean( $request->get_param( 'include_values' ) ),
            $request->get_param( 'notification_policy' ), $query['zoom_policy'] ?? null
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function withdraw_publication( $request ) {
        $params = (array) $request->get_json_params();
        $result = $this->publication_service->withdraw_publication(
            (int) $request['id'],
            $params['expected_revision'] ?? null,
            get_current_user_id()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    /**
     * Dedicated source-subtitle write boundary. This is intentionally not a
     * variant of media-uploads or media-tracks: no provider, entity, role,
     * source URL, or timeline field is accepted from the browser.
     */
    public function replace_source_subtitle_revision( $request ) {
        if ( ! is_user_logged_in() ) return new WP_Error( 'login_required', 'Sign in before replacing a source subtitle.', [ 'status' => 401 ] );
        if ( ! $this->source_subtitle_revision_service ) return new WP_Error( 'source_subtitles_not_available', 'The LMS source subtitle revision service is unavailable.', [ 'status' => 503 ] );
        $rejected = $this->source_subtitle_request_shape_error( $request );
        if ( is_wp_error( $rejected ) ) return $rejected;
        $files = (array) $request->get_file_params();
        $result = $this->source_subtitle_revision_service->replace(
            (int) $request['id'],
            [
                'target_language' => $request->get_param( 'target_language' ),
                'track_id' => $request->get_param( 'track_id' ),
                'source_id' => $request->get_param( 'source_id' ),
                'expected_revision' => $request->get_param( 'expected_revision' ),
                'expected_library_version_id' => $request->get_param( 'expected_library_version_id' ),
                'expected_source_hash' => $request->get_param( 'expected_source_hash' ),
                'idempotency_key' => $request->get_header( 'Idempotency-Key' ),
            ],
            (array) ( $files['subtitle_file'] ?? [] ),
            get_current_user_id()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function retry_sync_job( $request ) {
        $result = $this->publication_service->retry_job( (int) $request['id'], (int) $request['job_id'] );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function get_sync_metrics( $request ) {
        return rest_ensure_response( ( new IARF_LMS_Metrics_Service() )->dashboard( (int) $request['id'] ) );
    }

    public function enroll_user( $request ) {
        $result = $this->enrollment_service->enroll_user( $request['id'], get_current_user_id() );
        if ( is_wp_error($result) ) return $result;
        return rest_ensure_response($result);
    }

    /** Leave the current account's enrollment without accepting a target user ID. */
    public function leave_user( $request ) {
        if ( ! is_user_logged_in() ) {
            return new WP_Error( 'login_required', 'Please sign in to leave this course.', [ 'status' => 401 ] );
        }
        $user_id = (int) get_current_user_id();
        if ( $user_id <= 0 ) {
            return new WP_Error( 'login_required', 'Please sign in to leave this course.', [ 'status' => 401 ] );
        }

        // Deliberately ignore JSON/body user_id. This endpoint is a self action.
        $result = $this->enrollment_service->leave_user( (int) $request['id'], $user_id );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function update_progress( $request ) {
        $params = $request->get_json_params();
        $result = $this->enrollment_service->update_progress( 
            $request['id'], 
            get_current_user_id(), 
            (int)$params['syllabus_id'], 
            !empty($params['completed'])
        );
        if ( is_wp_error($result) ) return $result;
        return ['success' => true, 'progress' => $result];
    }

    public function get_enrollments( $request ) {
        $course_id = $request['id'];
        $user_id = get_current_user_id();
        $is_admin = $this->check_edit_perm($course_id);
        
        // If not admin/instructor, must be enrolled
        if ( ! $is_admin ) {
            // Re-use logic to check enrollment
            $c = $this->course_service->get_course($course_id, $user_id);
            if ( !$c || !$c->is_enrolled ) return new WP_Error('forbidden', 'Access denied', ['status' => 403]);
        }

        $data = $this->enrollment_service->get_enrollments( $course_id, $user_id, $is_admin );
        return rest_ensure_response($data);
    }

    /** Members a course manager adds. Each is answered on their own. */
    public function add_enrollments( $request ) {
        $result = ( new IARF_LMS_Participant_Adding_Service( $this->enrollment_service ) )->add( (int) $request['id'], (array) $request['user_ids'], get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function check_add_participants_permission( $request ) {
        if ( IARF_LMS_Access_Policy::can_add_participants( IARF_LMS_Access_Policy::course( (int) $request['id'] ), get_current_user_id() ) ) return true;
        return new WP_Error( 'forbidden', 'Access denied', [ 'status' => 403 ] );
    }

    public function update_enrollment( $request ) {
        if ( ! $this->check_edit_perm( $request['id'] ) ) return new WP_Error( 'forbidden', 'Access denied', ['status' => 403] );
        $params = $request->get_json_params();
        $status = sanitize_key( $params['status'] ?? '' );
        if ( ! in_array( $status, [ 'active', 'pending', 'completed', 'dropped' ], true ) ) {
            return new WP_Error( 'invalid_enrollment_status', 'Invalid enrolment status.', [ 'status' => 400 ] );
        }

        $result = $this->enrollment_service->update_enrollment_status( $request['id'], $request['user_id'], $status );
        if ( is_wp_error( $result ) ) return $result;
        return rest_ensure_response( [ 'success' => true, 'status' => $status ] );
    }

    public function get_course_activity( $request ) {
        $course_id = (int) $request['id'];
        // Match a complete tag: course-1 must never include course-10.
        $tag_pattern = '(^|,)[[:space:]]*course-' . $course_id . '[[:space:]]*(,|$)';
        $page = $request->get_param('page') ?: 1;
        $per_page = $request->get_param('per_page') ?: 10;
        $user_id = get_current_user_id();

        $course = $this->course_service->get_course_record( $course_id );
        if ( ! $course ) return new WP_Error( 'not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! $user_id ) {
            return new WP_Error( 'login_required', 'Please sign in to view and join this discussion.', [ 'status' => 401 ] );
        }
        if ( ! IARF_LMS_Access_Policy::can_read_discussion( $course, $user_id ) ) {
            return new WP_Error( 'forbidden', 'Enrolment is required to access this discussion.', [ 'status' => 403 ] );
        }

        $meta_query = [
            [
                'key' => 'iarf_activity_tags',
                'value' => $tag_pattern,
                'compare' => 'REGEXP'
            ]
        ];
        // Announcements are asked of the server, so that the page reaches them however old they are.
        if ( 'announcement' === $request->get_param( 'type' ) ) {
            $meta_query[] = [
                'key' => 'iarf_activity_tags',
                'value' => '(^|,)[[:space:]]*type:announcement[[:space:]]*(,|$)',
                'compare' => 'REGEXP'
            ];
        }

        // Standard BP Activity Call with Tag filtering
        $args = [
            'page' => $page,
            'per_page' => $per_page,
            'show_hidden' => true, 
            'display_comments' => 'threaded',
            'meta_query' => $meta_query
        ];

        $activities = bp_activity_get($args);
        // BuddyPress asks for one post more than the page to know whether another page exists. That
        // count is taken before the visibility check below may drop posts the reader cannot see.
        $has_more = ! empty( $activities['has_more_items'] );

        // Formatter Closure (Same as old file logic)
        $format_activity = function($activity_obj) use (&$format_activity) {
            if ( ! iarf_user_can_view_activity( $activity_obj, get_current_user_id() ) ) return null;
            $item = IARF_Activity_Response_Fields::from( $activity_obj );

            // Enrich User Info
            if ( !empty($item['user_id']) ) {
                $u = get_userdata($item['user_id']);
                if ( $u ) {
                    $item['user_name'] = $u->display_name; 
                    $item['user_nicename'] = $u->user_nicename;
                    $item['user_avatar'] = [
                        'full' => bp_core_fetch_avatar(['item_id' => $item['user_id'], 'type' => 'full', 'html' => false]),
                        'thumb' => bp_core_fetch_avatar(['item_id' => $item['user_id'], 'type' => 'thumb', 'html' => false]),
                    ];
                }
            }

            // Normalize content fields
            if ( empty($item['title']) ) $item['title'] = $activity_obj->action;
            if ( is_array($item['title']) && isset($item['title']['rendered']) ) $item['title'] = $item['title']['rendered'];
            if ( is_array($item['content']) && isset($item['content']['rendered']) ) $item['content'] = $item['content']['rendered'];
            if ( empty($item['date']) && !empty($item['date_recorded']) ) $item['date'] = date('c', strtotime($item['date_recorded']));
            
            // Meta
            $item['id'] = (int) $item['id'];
            $item['favorite_count'] = (int) bp_activity_get_meta( $activity_obj->id, 'favorite_count', true );
            $my_favs = bp_activity_get_user_favorites( get_current_user_id() );
            $item['favorited'] = in_array( $activity_obj->id, (array)$my_favs );

            // Inject Favoriters Preview
            $favoriters = bp_activity_get_meta( $activity_obj->id, 'iarf_favoriters', true );
            if ( ! is_array( $favoriters ) ) $favoriters = [];
            
            $preview = [];
            if ( iarf_activity_liker_identities_visible( $activity_obj, get_current_user_id() ) ) {
                foreach( $favoriters as $uid ) {
                    if ( count($preview) >= 3 ) break;
                    $u = get_userdata($uid);
                    if ($u) {
                        $preview[] = [
                            'id' => $uid,
                            'name' => $u->display_name,
                            'avatar' => get_avatar_url($uid, ['size' => 48])
                        ];
                    }
                }
            }
            $item['favoriters_preview'] = $preview;

            $item['iarf_topic_title'] = bp_activity_get_meta( $activity_obj->id, 'iarf_topic_title', true );
            $tags = bp_activity_get_meta( $activity_obj->id, 'iarf_activity_tags', true );
            $item['iarf_activity_tags'] = is_array( $tags ) ? $tags : ( $tags ? explode(',', $tags) : [] );
            $item['iarf_attachments'] = iarf_get_activity_attachments( $activity_obj->id );
            if ( 'activity_share' === $activity_obj->type ) {
                $item['shared_activity'] = IARF_API_Enrichment::instance()->shared_activity_for_response( $activity_obj );
                if ( iarf_activity_share_course_id( $activity_obj ) ) {
                    $item['title'] = iarf_activity_share_action( $activity_obj );
                    $item['action'] = $item['title'];
                }
            }

            // Comments
            $item['comments'] = [];
            if ( !empty($activity_obj->children) ) {
                foreach ($activity_obj->children as $child) {
                    $formatted_child = $format_activity($child);
                    if ( null !== $formatted_child ) $item['comments'][] = $formatted_child;
                }
            }

            return $item;
        };

        $data = [];
        if ( !empty($activities['activities']) ) {
            foreach ($activities['activities'] as $activity) {
                $formatted_activity = $format_activity($activity);
                if ( null !== $formatted_activity ) $data[] = $formatted_activity;
            }
        }
        
        // The posts stay a plain list, as an app window opened earlier expects them; the header says whether more exist.
        $response = new WP_REST_Response( $data );
        $response->header( 'X-IARF-Has-More', $has_more ? 'true' : 'false' );
        return $response;
    }

    public function download_attachment( $request ) {
        return $this->course_download_controller()->download_attachment( $request );
    }

    public function download_syllabus_file( $request ) {
        return $this->course_download_controller()->download_syllabus_file( $request );
    }

    private function course_download_controller() {
        if ( null === $this->course_download_controller ) {
            $this->course_download_controller = new IARF_LMS_Course_Download_Controller( $this->course_service );
        }
        return $this->course_download_controller;
    }

    // Zoom & Settings
    public function get_zoom_settings() {
        return rest_ensure_response( $this->zoom_service->get_settings() );
    }

    public function update_zoom_settings( $request ) {
        return rest_ensure_response( iarf_dispatch_admin_rest_command(
            'lms.zoom-settings.update',
            $request
        ) );
    }

    public function zoom_webhook( $request ) {
        return $this->zoom_service->handle_webhook_request( $request );
    }

    public function verify_zoom_webhook_request( $request ) {
        return $this->zoom_service->verify_webhook_request( $request );
    }

    // Library Integration
    public function get_importable_courses( $request ) {
        $page     = max( 1, (int) $request->get_param( 'page' ) );
        $per_page = max( 1, min( 50, (int) $request->get_param( 'per_page' ) ) );
        $search   = sanitize_text_field( (string) $request->get_param( 'search' ) );
        $result   = $this->library_service->get_importable_courses( get_current_user_id(), $search, $page, $per_page );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        $response = rest_ensure_response( $result['items'] );
        $response->header( 'X-WP-Total', (string) $result['total'] );
        $response->header( 'X-WP-TotalPages', (string) (int) ceil( $result['total'] / $per_page ) );
        return $response;
    }

    public function import_course( $request ) {
        $params = $request->get_json_params();
        if ( ! function_exists('iarf_user_can_manage_lms_courses') || ! iarf_user_can_manage_lms_courses() ) {
            return new WP_Error('forbidden', 'Access denied', ['status' => 403]);
        }
        
        $res = $this->course_service->import_from_library( $params['library_item_id'], get_current_user_id() );
        if ( is_wp_error($res) ) return $res;

        $course = IARF_LMS_Permalink_Service::resolve_course( $res['id'] );
        return [
            'success' => true,
            'id' => $res['id'],
            'slug' => $course ? $course->slug : '',
            'permalink' => $course ? IARF_LMS_Permalink_Service::course_url( $course ) : '',
            'skipped' => $res['skipped'],
        ];
    }

    /** Upload a binary and immediately persist its canonical typed LMS source. */
    public function upload_course_media_file( $request ) {
        return $this->course_media_upload_controller()->upload_course_media_file( $request );
    }

    /** Create a pending Drive version and processing LMS source before the caller PUTs bytes. */
    public function start_course_media_drive_upload( $request ) {
        return $this->course_media_upload_controller()->start_course_media_drive_upload( $request );
    }

    /** Adopt an existing Drive object into the canonical Library/LMS lifecycle. */
    public function adopt_course_media_drive_file( $request ) {
        return $this->course_media_upload_controller()->adopt_course_media_drive_file( $request );
    }

    /** Complete the same staged Drive identity; a replacement version is never silently accepted. */
    public function complete_course_media_drive_upload( $request ) {
        return $this->course_media_upload_controller()->complete_course_media_drive_upload( $request );
    }

    /** Stage a canonical YouTube version before exposing the provider upload URL. */
    public function start_course_media_youtube_upload( $request ) {
        return $this->course_media_upload_controller()->start_course_media_youtube_upload( $request );
    }

    /** Link an existing YouTube video without allocating an unused resumable upload session. */
    public function link_course_media_youtube( $request ) {
        return $this->course_media_upload_controller()->link_course_media_youtube( $request );
    }

    /** Claim the completed provider ID and promote the exact pending source to ready. */
    public function claim_course_media_youtube_upload( $request ) {
        return $this->course_media_upload_controller()->claim_course_media_youtube_upload( $request );
    }

    private function course_media_track_controller() {
        if ( null === $this->course_media_track_controller ) {
            $this->course_media_track_controller = new IARF_LMS_Course_Media_Track_Controller(
                $this->course_service,
                $this->localization_service,
                $this->publication_service,
                function( $course_id ) { return $this->check_edit_perm( $course_id ); },
                function( $feature, $course_id = 0 ) { return $this->feature_enabled( $feature, $course_id ); },
                function( $label ) { return $this->feature_disabled( $label ); }
            );
        }
        return $this->course_media_track_controller;
    }

    private function course_media_upload_controller() {
        if ( null === $this->course_media_upload_controller ) {
            $this->course_media_upload_controller = new IARF_LMS_Course_Media_Upload_Controller(
                $this->localization_service,
                $this->subtitle_workspace_service,
                function( $course_id ) { return $this->check_edit_perm( $course_id ); },
                function( $feature, $course_id = 0 ) { return $this->feature_enabled( $feature, $course_id ); },
                function( $label ) { return $this->feature_disabled( $label ); }
            );
        }
        return $this->course_media_upload_controller;
    }

    public function search_library_authors( $request ) {
        $permission = $this->can_use_author_tools( $request );
        if ( is_wp_error( $permission ) ) return $permission;
        if ( ! $permission ) {
            return new WP_Error( 'forbidden', 'Access denied.', [ 'status' => 403 ] );
        }
        $term = trim( sanitize_text_field( (string) $request->get_param( 'search' ) ) );
        if ( '' === $term ) return new WP_Error( 'missing_search_term', 'A non-empty author search term is required.', [ 'status' => 400 ] );
        $limit = $request->get_param( 'per_page' ) ?: 20;
        $authors = $this->contributor_service->search_authors( $term, $limit );
        if ( is_wp_error( $authors ) ) return $authors;
        if ( ! rest_sanitize_boolean( $request->get_param( 'include_network_candidates' ) ) ) {
            return rest_ensure_response( $authors );
        }
        $network_candidates = $this->contributor_service->search_network_candidates( $term, $limit );
        if ( is_wp_error( $network_candidates ) ) return $network_candidates;
        return rest_ensure_response( [ 'authors' => $authors, 'network_candidates' => $network_candidates ] );
    }

    /** Resolve one Network user through the canonical Library identity route. */
    public function ensure_network_user_author( $request ) {
        $permission = $this->can_use_author_tools( $request );
        if ( is_wp_error( $permission ) ) return $permission;
        if ( ! $permission ) return new WP_Error( 'forbidden', 'Access denied.', [ 'status' => 403 ] );

        $user_id = (int) $request['user_id'];
        if ( $user_id < 1 || ! get_userdata( $user_id ) ) {
            return new WP_Error( 'network_user_not_found', 'The requested Network user does not exist.', [ 'status' => 404 ] );
        }
        $course_id = max( 0, (int) $request->get_param( 'course_id' ) );
        $path = '/free-library/v1/authors/ensure-network-user/' . $user_id;
        if ( ! class_exists( 'WP_REST_Request' ) || ! function_exists( 'rest_do_request' ) ) {
            return new WP_Error( 'library_unavailable', 'The Library author resolver is unavailable.', [ 'status' => 503 ] );
        }
        $library_request = new WP_REST_Request( 'POST', $path );
        $library_request->set_param( 'user_id', $user_id );
        $library_request->set_param( 'course_id', $course_id );
        $response = rest_do_request( $library_request );
        if ( is_wp_error( $response ) ) return $response;
        if ( method_exists( $response, 'is_error' ) && $response->is_error() ) {
            if ( method_exists( $response, 'as_error' ) ) return $response->as_error();
            return new WP_Error( 'library_author_ensure_failed', 'The Library author resolver failed.', [ 'status' => (int) $response->get_status() ] );
        }
        return rest_ensure_response( method_exists( $response, 'get_data' ) ? $response->get_data() : $response );
    }

    public function create_library_author( $request ) {
        $permission = $this->can_use_author_tools( $request );
        if ( is_wp_error( $permission ) ) return $permission;
        if ( ! $permission ) {
            return new WP_Error( 'forbidden', 'Access denied.', [ 'status' => 403 ] );
        }
        $params = (array) $request->get_json_params();
        $preview = $this->contributor_service->preview_author_creation( $params );
        if ( empty( $params['apply'] ) ) return rest_ensure_response( $preview );

        // A supplied Network user is an identity resolution request, rather
        // than a generic author write. Resolve it through the same narrow
        // service used by the dedicated ensure route so custom namesakes are
        // never retyped or merged.
        $network_user_id = absint( $params['network_user_id'] ?? 0 );
        if ( $network_user_id > 0 ) {
            if ( ! function_exists( 'get_userdata' ) || ! get_userdata( $network_user_id ) ) {
                return new WP_Error( 'network_user_not_found', 'The requested Network user does not exist.', [ 'status' => 404 ] );
            }
            if ( ! method_exists( $request, 'set_param' ) ) {
                return new WP_Error( 'library_unavailable', 'The Library author resolver is unavailable.', [ 'status' => 503 ] );
            }
            $request->set_param( 'user_id', $network_user_id );
            $request->set_param( 'course_id', max( 0, (int) $request->get_param( 'course_id' ) ) );
            $resolved_response = $this->ensure_network_user_author( $request );
            if ( is_wp_error( $resolved_response ) ) return $resolved_response;
            $resolved = $resolved_response instanceof WP_REST_Response
                ? $resolved_response->get_data()
                : $resolved_response;
            if ( ! is_array( $resolved ) || ! isset( $resolved['identity'] ) || ! is_array( $resolved['identity'] ) ) {
                return new WP_Error( 'library_author_ensure_failed', 'The canonical Library author resolver returned an invalid identity.', [ 'status' => 502 ] );
            }
            $canonical_id = isset( $resolved['identity']['library_author_id'] ) ? (int) $resolved['identity']['library_author_id'] : 0;
            $author = $resolved['author'] ?? null;
            $returned_id = is_array( $author )
                ? (int) ( $author['id'] ?? 0 )
                : ( is_object( $author ) ? (int) ( $author->id ?? 0 ) : 0 );
            if ( $canonical_id < 1 || $returned_id !== $canonical_id ) {
                return new WP_Error( 'library_author_ensure_failed', 'The canonical Library author resolver returned a mismatched identity.', [ 'status' => 502 ] );
            }
            $response = [
                'success' => true,
                'author' => $author,
                'duplicate_preview' => $preview['likely_duplicates'],
                'created' => ! empty( $resolved['created'] ),
                'identity' => $resolved['identity'],
            ];
            return rest_ensure_response( $response );
        }

        if ( ! empty( $preview['network_mapping_conflict'] ) ) {
            return new WP_Error( 'duplicate_network_author', 'That network user already has a Library author.', [
                'status' => 409,
                'existing_author' => $preview['network_mapping_conflict'],
            ] );
        }
        if ( empty( $params['name'] ) ) {
            return new WP_Error( 'missing_author_name', 'Author name is required.', [ 'status' => 400 ] );
        }
        if ( ! class_exists( 'Free_Library_Author_Service' ) ) {
            return new WP_Error( 'library_unavailable', 'The Library author service is unavailable.', [ 'status' => 503 ] );
        }
        $author_data = [
            'name' => sanitize_text_field( $params['name'] ),
            'type' => ! empty( $params['network_user_id'] ) ? 'network' : 'custom',
            'network_user_id' => (int) ( $params['network_user_id'] ?? 0 ),
            'entity_type' => sanitize_key( $params['entity_type'] ?? 'person' ),
            'bio' => wp_kses_post( $params['bio'] ?? '' ),
            'override_bio' => ! empty( $params['network_user_id'] ) ? ! empty( $params['override_bio'] ) : true,
            'is_structured' => ! empty( $params['is_structured'] ),
        ];
        foreach ( [ 'honorific_prefix', 'first_name', 'middle_name', 'last_name_prefix', 'last_name', 'honorific_suffix' ] as $field ) {
            if ( isset( $params[$field] ) ) $author_data[$field] = sanitize_text_field( $params[$field] );
        }
        $created = ( new Free_Library_Author_Service() )->save_author_details( $author_data );
        if ( is_wp_error( $created ) ) return $created;
        return rest_ensure_response( [
            'success' => true,
            'author' => $created,
            'duplicate_preview' => $preview['likely_duplicates'],
        ] );
    }

    public function can_use_author_tools( $request ) {
        $course_id = $request && method_exists( $request, 'get_param' )
            ? max( 0, (int) $request->get_param( 'course_id' ) )
            : 0;
        $actor_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        if ( ! class_exists( 'IARF_LMS_Library_Author_Identity_Gateway' ) || ! is_callable( [ 'IARF_LMS_Library_Author_Identity_Gateway', 'authorize' ] ) ) {
            return new WP_Error( 'lms_author_identity_unavailable', 'The LMS author identity authority is unavailable.', [ 'status' => 503 ] );
        }
        try {
            $decision = IARF_LMS_Library_Author_Identity_Gateway::authorize( $course_id, $actor_id );
        } catch ( Throwable $error ) {
            return new WP_Error( 'lms_author_identity_unavailable', 'The LMS author identity authority is unavailable.', [ 'status' => 503 ] );
        }
        if ( ! is_array( $decision ) || array( 'contract_version', 'decision', 'course_id', 'actor_id' ) !== array_keys( $decision ) || ! is_int( $decision['contract_version'] ?? null ) || 1 !== $decision['contract_version'] || ! is_string( $decision['decision'] ?? null ) || ! in_array( $decision['decision'], [ 'allow', 'deny', 'unavailable' ], true ) || ! is_int( $decision['course_id'] ?? null ) || $decision['course_id'] !== $course_id || ! is_int( $decision['actor_id'] ?? null ) || $decision['actor_id'] !== $actor_id ) {
            return new WP_Error( 'lms_author_identity_unavailable', 'The LMS author identity authority returned an invalid decision.', [ 'status' => 503 ] );
        }
        if ( 'allow' === $decision['decision'] ) return true;
        if ( 'unavailable' === $decision['decision'] ) return new WP_Error( 'lms_author_identity_unavailable', 'The LMS author identity authority is unavailable.', [ 'status' => 503 ] );
        return false;
    }

    public function get_settings( $request = null ) {
        $share_links_ready = class_exists( 'IARF_LMS_Share_Link_Schema' ) && IARF_LMS_Share_Link_Schema::ready();
        $settings = [
            'intro_html' => get_option('iarf_lms_intro_html', ''),
            'recording_plan_default' => IARF_LMS_Recording_Plan::site_default(),
            'async_publication_enabled' => $this->feature_enabled( 'async_publication' ),
            'course_structure_enabled' => class_exists( 'IARF_LMS_Course_Structure_Gate' ) && IARF_LMS_Course_Structure_Gate::enabled(),
            'localization_editor_enabled' => $this->feature_enabled( 'localization_editor' ),
            'localized_public_reads_enabled' => $this->feature_enabled( 'localized_public_reads' ),
            'localization_migration_ready' => $this->migration_ready(),
            'async_publication_canary_course_ids' => $this->canary_ids( 'async_publication' ),
            'localization_canary_course_ids' => $this->canary_ids( 'localization_editor' ),
            'localized_public_canary_course_ids' => $this->canary_ids( 'localized_public_reads' ),
            'share_links_enabled' => $share_links_ready && '1' === (string) get_option( 'iarf_lms_share_links_enabled', '0' ),
            'share_links_ready' => $share_links_ready,
            'connections' => IARF_LMS_Connections::all(),
            'default_organiser' => IARF_Course_Service::default_organiser_summary(),
        ];

        if ( class_exists( 'IARF_LMS_Catalogue_Header_Service' ) ) {
            // The catalogue page names its interface language; REST requests carry no prefix.
            $catalogue_language = $request && method_exists( $request, 'get_param' ) ? $request->get_param( 'lang' ) : null;
            $settings = array_merge( $settings, IARF_LMS_Catalogue_Header_Service::settings_projection( is_string( $catalogue_language ) ? substr( $catalogue_language, 0, 35 ) : '' ) );
        } else {
            $settings = array_merge( $settings, [
                'catalogue_title' => 'E-Learning Platform',
                'catalogue_title_display' => 'E-Learning Platform',
                'catalogue_title_language' => 'en',
                'intro_html_display' => (string) $settings['intro_html'],
                'intro_language' => 'en',
                'catalogue_image_attachment_id' => 0,
                'catalogue_image_position' => [ 'x' => 50, 'y' => 50 ],
                'catalogue_image_url' => '',
                'catalogue_overlay_color' => '#000000',
                'catalogue_overlay_intensity' => 80,
            ] );
        }

        if ( class_exists( 'IARF_LMS_Learning_Feature_Gate' ) ) {
            $settings = array_merge( $settings, IARF_LMS_Learning_Feature_Gate::settings_projection() );
        }

        if ( class_exists( 'IARF_LMS_Partner_Learning_Service' ) ) {
            $settings = array_merge( $settings, $this->partner_learning_service()->settings_projection( $request && method_exists( $request, 'get_param' ) && rest_sanitize_boolean( $request->get_param( 'inspect_partner_learning' ) ) ) );
        }

        return $settings;
    }

    public function update_settings( $request ) {
        return rest_ensure_response( iarf_dispatch_admin_rest_command(
            'lms.settings.update',
            $request
        ) );
    }

    public function apply_settings_payload( array $params ) {
        $catalogue_overrides = null;
        if ( isset( $params['catalogue_group_update'] ) ) {
            $update = $params['catalogue_group_update'];
            $course = $this->course_service->get_course_record( (int) $update['course_id'] );
            if ( ! $course ) return new WP_Error( 'course_not_found', 'The course does not exist.', [ 'status' => 404 ] );
            $catalogue_overrides = IARF_LMS_Catalogue_Presentation::overrides();
            if ( 'auto' === $update['group'] ) unset( $catalogue_overrides[ $update['course_id'] ] );
            else $catalogue_overrides[ $update['course_id'] ] = $update['group'];
            if ( count( $catalogue_overrides ) > 1000 ) return new WP_Error( 'catalogue_override_limit', 'Too many catalogue overrides.', [ 'status' => 400 ] );
        }
        $feature_options = [
            'async_publication_enabled' => 'iarf_lms_async_publication_enabled',
            'course_structure_enabled' => 'iarf_lms_course_structure_enabled',
            'localization_editor_enabled' => 'iarf_lms_localization_editor_enabled',
            'localized_public_reads_enabled' => 'iarf_lms_localized_public_reads_enabled',
        ];
        $canary_options = [
            'async_publication_canary_course_ids' => 'iarf_lms_async_publication_canary_course_ids',
            'localization_canary_course_ids' => 'iarf_lms_localization_canary_course_ids',
            'localized_public_canary_course_ids' => 'iarf_lms_localized_public_canary_course_ids',
        ];
        $learning_feature_options = [];
        $learning_canary_options = [];
        if ( class_exists( 'IARF_LMS_Learning_Feature_Gate' ) ) {
            foreach ( IARF_LMS_Learning_Feature_Gate::features() as $feature ) {
                $learning_feature_options[ $feature . '_enabled' ] = "iarf_lms_{$feature}_enabled";
                $learning_canary_options[ $feature . '_canary_course_ids' ] = "iarf_lms_{$feature}_canary_course_ids";
            }
        }

        // Validate the whole settings request before writing anything. Turning
        // features off (or clearing canaries) remains available during a
        // pending migration, but no global/canary activation can bypass it.
        $activates_feature = false;
        foreach ( $feature_options as $field => $_option ) {
            if ( array_key_exists( $field, $params ) && ! empty( $params[$field] ) ) $activates_feature = true;
        }
        foreach ( $canary_options as $field => $_option ) {
            if ( ! array_key_exists( $field, $params ) ) continue;
            $ids = is_array( $params[$field] ) ? $params[$field] : explode( ',', (string) $params[$field] );
            if ( array_filter( array_map( 'absint', $ids ) ) ) $activates_feature = true;
        }
        if ( $activates_feature && ! $this->migration_ready() ) return $this->migration_pending_error();

        $activates_learning_feature = false;
        foreach ( $learning_feature_options as $field => $_option ) {
            if ( array_key_exists( $field, $params ) && ! empty( $params[$field] ) ) $activates_learning_feature = true;
        }
        foreach ( $learning_canary_options as $field => $_option ) {
            if ( ! array_key_exists( $field, $params ) ) continue;
            $ids = is_array( $params[$field] ) ? $params[$field] : explode( ',', (string) $params[$field] );
            if ( array_filter( array_map( 'absint', $ids ) ) ) $activates_learning_feature = true;
        }
        if ( $activates_learning_feature && ! IARF_LMS_Learning_Feature_Gate::migration_ready() ) {
            return new WP_Error(
                'lms_learning_migration_pending',
                'Learning Operations writes are paused until `wp iarf-lms learning-migration apply --yes` completes.',
                [ 'status' => 503 ]
            );
        }

        if ( array_key_exists( 'share_links_enabled', $params ) && ! empty( $params['share_links_enabled'] ) ) {
            $share_links_ready = class_exists( 'IARF_LMS_Share_Link_Schema' ) && IARF_LMS_Share_Link_Schema::ready();
            if ( ! $share_links_ready ) {
                return new WP_Error(
                    'share_links_not_ready',
                    'Share links are unavailable until the share-links schema is installed.',
                    [ 'status' => 409 ]
                );
            }
        }

        $catalogue_header_fields = [
            'catalogue_title',
            'catalogue_image_attachment_id',
            'catalogue_image_position',
            'catalogue_overlay_color',
            'catalogue_overlay_intensity',
        ];
        $catalogue_header_payload = array_intersect_key( $params, array_fill_keys( $catalogue_header_fields, true ) );
        if ( $catalogue_header_payload ) {
            if ( ! class_exists( 'IARF_LMS_Catalogue_Header_Service' ) ) {
                return new WP_Error( 'lms_catalogue_header_unavailable', 'Catalogue header settings are unavailable.', [ 'status' => 503 ] );
            }
            $header_result = IARF_LMS_Catalogue_Header_Service::apply_settings_payload( $catalogue_header_payload );
            if ( is_wp_error( $header_result ) ) return $header_result;
        }

        if ( isset($params['intro_html']) && update_option('iarf_lms_intro_html', $params['intro_html']) && is_callable( [ 'IARF_LMS_Catalogue_Text_Localiser', 'announce_change' ] ) ) {
            IARF_LMS_Catalogue_Text_Localiser::announce_change();
        }
        if ( $catalogue_header_payload && isset( $params['intro_html'] ) ) {
            $intro_result = IARF_LMS_Catalogue_Header_Service::verify_intro_write( $params['intro_html'] );
            if ( is_wp_error( $intro_result ) ) return $intro_result;
        }
        foreach ( $feature_options as $field => $option ) {
            if ( array_key_exists( $field, $params ) ) update_option( $option, ! empty( $params[$field] ) ? '1' : '0', false );
        }
        foreach ( $canary_options as $field => $option ) {
            if ( ! array_key_exists( $field, $params ) ) continue;
            $ids = is_array( $params[$field] ) ? $params[$field] : explode( ',', (string) $params[$field] );
            $ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
            update_option( $option, $ids, false );
        }
        foreach ( $learning_feature_options as $field => $option ) {
            if ( array_key_exists( $field, $params ) ) update_option( $option, ! empty( $params[$field] ) ? '1' : '0', false );
        }
        foreach ( $learning_canary_options as $field => $option ) {
            if ( ! array_key_exists( $field, $params ) ) continue;
            $ids = is_array( $params[$field] ) ? $params[$field] : explode( ',', (string) $params[$field] );
            $ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
            update_option( $option, $ids, false );
        }
        if ( null !== $catalogue_overrides ) update_option( IARF_LMS_Catalogue_Presentation::OVERRIDES_OPTION, $catalogue_overrides, false );
        $partner_settings_changed = array_key_exists( 'partner_learning_enabled', $params ) || array_key_exists( 'partner_learning_collection_id', $params );
        $previous_partner_collection_id = (int) get_option( 'iarf_lms_partner_learning_collection_id', 0 );
        if ( array_key_exists( 'partner_learning_enabled', $params ) ) {
            update_option( 'iarf_lms_partner_learning_enabled', ! empty( $params['partner_learning_enabled'] ) ? '1' : '0', false );
        }
        if ( array_key_exists( 'partner_learning_collection_id', $params ) ) {
            update_option( 'iarf_lms_partner_learning_collection_id', max( 0, (int) $params['partner_learning_collection_id'] ), false );
        }
        if ( $partner_settings_changed && class_exists( 'IARF_LMS_Partner_Learning_Service' ) ) {
            IARF_LMS_Partner_Learning_Service::invalidate_cache( $previous_partner_collection_id );
        }
        if ( array_key_exists( 'share_links_enabled', $params ) ) {
            update_option( 'iarf_lms_share_links_enabled', ! empty( $params['share_links_enabled'] ) ? '1' : '0', false );
        }
        return ['success' => true];
    }

    /** Public, failure-tolerant Partner Learning catalogue projection. */
    public function get_partner_learning( $request = null ) {
        return rest_ensure_response( $this->partner_learning_service()->projection() );
    }

    private function partner_learning_service() {
        if ( ! $this->partner_learning_service && class_exists( 'IARF_LMS_Partner_Learning_Service' ) ) {
            $this->partner_learning_service = new IARF_LMS_Partner_Learning_Service();
        }
        if ( ! $this->partner_learning_service ) {
            return new class {
                public function projection() { return [ 'enabled' => false, 'status' => 'library_unavailable', 'root' => null, 'providers' => [], 'provider_count' => 0, 'item_count' => 0 ]; }
                public function settings_projection() { return [ 'partner_learning_enabled' => false, 'partner_learning_collection_id' => null, 'partner_learning_ready' => false, 'partner_learning_status' => 'library_unavailable', 'partner_learning_provider_count' => 0, 'partner_learning_item_count' => 0 ]; }
            };
        }
        return $this->partner_learning_service;
    }

    private function feature_enabled( $feature, $course_id = 0 ) {
        $options = [
            'async_publication' => 'iarf_lms_async_publication_enabled',
            'localization_editor' => 'iarf_lms_localization_editor_enabled',
            'localized_public_reads' => 'iarf_lms_localized_public_reads_enabled',
        ];
        if ( ! isset( $options[$feature] ) ) return false;
        if ( ! $this->migration_ready() ) return false;
        if ( get_option( $options[$feature], '0' ) === '1' ) return true;
        return $course_id > 0 && in_array( (int) $course_id, $this->canary_ids( $feature ), true );
    }

    private function canary_ids( $feature ) {
        $options = [
            'async_publication' => 'iarf_lms_async_publication_canary_course_ids',
            'localization_editor' => 'iarf_lms_localization_canary_course_ids',
            'localized_public_reads' => 'iarf_lms_localized_public_canary_course_ids',
        ];
        if ( empty( $options[$feature] ) ) return [];
        $value = get_option( $options[$feature], [] );
        if ( ! is_array( $value ) ) $value = explode( ',', (string) $value );
        return array_values( array_unique( array_filter( array_map( 'absint', $value ) ) ) );
    }

    private function course_feature_flags( $course_id ) {
        $flags = [
            'async_publication' => $this->feature_enabled( 'async_publication', $course_id ),
            'localization_editor' => $this->feature_enabled( 'localization_editor', $course_id ),
            'localized_public_reads' => $this->feature_enabled( 'localized_public_reads', $course_id ),
            // Course texts (P2) and their editor (P4): the same switch the page routes use,
            // and only once the pages tables exist.
            'course_structure' => class_exists( 'IARF_LMS_Course_Structure_Gate' ) && IARF_LMS_Course_Structure_Gate::enabled( $course_id ) && class_exists( 'IARF_LMS_Course_Structure_Schema' ) && IARF_LMS_Course_Structure_Schema::pages_ready(),
            'audience' => class_exists( 'IARF_Audience_Recorder' ) && IARF_Audience_Recorder::enabled(),
        ];

        if ( class_exists( 'IARF_LMS_Learning_Feature_Gate' ) ) {
            foreach ( IARF_LMS_Learning_Feature_Gate::features() as $feature ) {
                $flags[ $feature ] = IARF_LMS_Learning_Feature_Gate::enabled( $feature, $course_id );
            }
        }

        return $flags;
    }

    private function feature_disabled( $label ) {
        return new WP_Error( 'lms_feature_disabled', $label . ' is disabled for this environment.', [ 'status' => 503 ] );
    }

    private function migration_ready() {
        return IARF_LMS_Migration_Gate::writes_enabled();
    }

    private function migration_pending_error() {
        return new WP_Error( 'lms_migration_pending', IARF_LMS_Migration_Gate::MESSAGE, [ 'status' => 503 ] );
    }

    private function normalize_identity_params( $params, $creating, $course_id = 0, $actor_id = 0 ) {
        $params = is_array( $params ) ? $params : [];
        $had_legacy_instructor = array_key_exists( 'instructor_id', $params );
        $current_user_id = (int) $actor_id ?: (int) get_current_user_id();

        if ( ! $current_user_id ) {
            return $params;
        }

        if ( $creating ) {
            if ( ! current_user_can( 'manage_options' ) || empty( $params['manager_user_id'] ) ) {
                $params['manager_user_id'] = $current_user_id;
            }
        } elseif ( ! current_user_can( 'manage_options' ) ) {
            unset( $params['manager_user_id'] );
        }

        if ( isset( $params['manager_user_id'] ) && ! get_userdata( (int) $params['manager_user_id'] ) ) {
            return new WP_Error( 'invalid_course_manager', 'The selected manager is not a valid WordPress user.', [ 'status' => 400 ] );
        }

        // Translate the deprecated singular field into a canonical Library
        // contributor for legacy clients. It is never interpreted as manager.
        if ( ! array_key_exists( 'contributors', $params ) && array_key_exists( 'instructor_id', $params ) ) {
            $legacy_user_id = (int) $params['instructor_id'];
            if ( $legacy_user_id > 0 ) {
                $identity = $this->authorize_library_author_identity( (int) $course_id, $current_user_id );
                if ( is_wp_error( $identity ) ) return $identity;
                $author_id = $this->ensure_library_author_for_user( $legacy_user_id, (int) $course_id );
                if ( is_wp_error( $author_id ) ) return $author_id;
                $role = in_array( ( $params['type'] ?? '' ), [ 'webinar', 'event' ], true ) ? 'speaker' : ( ( $params['type'] ?? '' ) === 'series' ? 'leader' : 'instructor' );
                $params['contributors'] = [ [ 'library_author_id' => $author_id, 'role' => $role ] ];
            }
        }
        if ( $creating || $had_legacy_instructor || array_key_exists( 'contributors', $params ) ) {
            $params['instructor_id'] = 0;
        } else {
            unset( $params['instructor_id'] );
        }
        return $params;
    }

    private function authorize_library_author_identity( $course_id, $actor_id ) {
        if ( ! class_exists( 'IARF_LMS_Library_Author_Identity_Gateway' ) || ! is_callable( [ 'IARF_LMS_Library_Author_Identity_Gateway', 'authorize' ] ) ) {
            return new WP_Error( 'library_author_identity_unavailable', 'The LMS author identity authority is unavailable.', [ 'status' => 503 ] );
        }
        try {
            $decision = IARF_LMS_Library_Author_Identity_Gateway::authorize( (int) $course_id, (int) $actor_id );
        } catch ( Throwable $error ) {
            return new WP_Error( 'library_author_identity_unavailable', 'The LMS author identity authority is unavailable.', [ 'status' => 503 ] );
        }
        if ( ! is_array( $decision ) || array( 'contract_version', 'decision', 'course_id', 'actor_id' ) !== array_keys( $decision ) || ! is_int( $decision['contract_version'] ?? null ) || 1 !== $decision['contract_version'] || ! is_string( $decision['decision'] ?? null ) || ! in_array( $decision['decision'], [ 'allow', 'deny', 'unavailable' ], true ) || ! is_int( $decision['course_id'] ?? null ) || (int) $decision['course_id'] !== (int) $course_id || ! is_int( $decision['actor_id'] ?? null ) || (int) $decision['actor_id'] !== (int) $actor_id ) {
            return new WP_Error( 'library_author_identity_unavailable', 'The LMS author identity authority returned an invalid decision.', [ 'status' => 503 ] );
        }
        if ( 'allow' === $decision['decision'] ) return true;
        if ( 'unavailable' === $decision['decision'] ) return new WP_Error( 'library_author_identity_unavailable', 'The LMS author identity authority is unavailable.', [ 'status' => 503 ] );
        return new WP_Error( 'library_author_identity_forbidden', 'The current actor cannot resolve a Library author for this course.', [ 'status' => 403 ] );
    }

    /**
     * Ask Library to resolve one user after the Network authority decision.
     * The REST boundary is used in a complete WordPress install so its own
     * callback repeats the explicit actor/course permission check.
     */
    private function ensure_library_author_for_user( $user_id, $course_id ) {
        if ( ! class_exists( 'WP_REST_Request' ) || ! function_exists( 'rest_do_request' ) ) {
            return new WP_Error( 'library_unavailable', 'The Library author resolver is unavailable.', [ 'status' => 503 ] );
        }
        $request = new WP_REST_Request( 'POST', '/free-library/v1/authors/ensure-network-user/' . (int) $user_id );
        $request->set_param( 'user_id', (int) $user_id );
        $request->set_param( 'course_id', max( 0, (int) $course_id ) );
        $response = rest_do_request( $request );
        if ( is_wp_error( $response ) ) return $response;
        if ( method_exists( $response, 'is_error' ) && $response->is_error() ) {
            if ( method_exists( $response, 'as_error' ) ) return $response->as_error();
            return new WP_Error( 'library_author_ensure_failed', 'The Library author resolver failed.', [ 'status' => (int) $response->get_status() ] );
        }
        $data = method_exists( $response, 'get_data' ) ? $response->get_data() : null;
        if ( ! is_array( $data ) || ! isset( $data['identity']['library_author_id'] ) || (int) $data['identity']['library_author_id'] < 1 ) {
            return new WP_Error( 'library_author_ensure_failed', 'The Library author resolver returned no canonical author.', [ 'status' => 502 ] );
        }
        return (int) $data['identity']['library_author_id'];
    }

    public function check_edit_permission( $request ) {
        if ( $this->check_edit_perm( (int) $request['id'] ) ) return true;
        return new WP_Error( 'forbidden', 'Access denied', [ 'status' => 403 ] );
    }

    private function check_edit_perm( $course_id, ?object $course_record = null ) {
        $user_id = get_current_user_id();
        if ( ! $user_id ) return false;
        if ( current_user_can('manage_options') ) return true;

        $c = $course_record;
        if ( null === $c ) $c = $this->course_service->get_course_record( $course_id );
        if ( ! $c ) return false;
        if ( null !== $course_record && (int) ( $course_record->id ?? 0 ) !== (int) $course_id ) return false;
        return IARF_LMS_Access_Policy::can_manage( $c, $user_id );
    }

    public function check_translation_permission( $request ) {
        $course_id = (int) $request['id'];
        if ( $this->translation_access_allows_read( $course_id, $request->get_param( 'language' ) ) ) return true;
        return new WP_Error( 'forbidden', 'You are not assigned to translate this course.', [ 'status' => 403 ] );
    }

    /** Whether the current user may read this course's working translations in one language (any language when none is named). */
    private function translation_access_allows_read( $course_id, $language = '' ) {
        $user_id = get_current_user_id();
        if ( ! $user_id || ! class_exists( 'IARF_LMS_Translation_Access' ) ) return false;
        $language = trim( (string) $language );
        if ( '' !== $language ) {
            return IARF_LMS_Translation_Access::can_read( $user_id, (int) $course_id, $language );
        }
        if ( IARF_LMS_Translation_Access::can_publish_course( $user_id, (int) $course_id ) ) return true;
        return ! empty( IARF_LMS_Translation_Access::read_languages( (int) $course_id, $user_id ) );
    }

    /**
     * Text translations: a course editor, or a translator assigned to the
     * language in the path. The list route has no language, so any assignment
     * of the course admits it; the service still decides what is readable.
     */
    public function check_page_translation_permission( $request ) {
        $course_id = (int) $request['id'];
        if ( $this->translation_access_allows_read( $course_id, $request->get_param( 'language' ) ) ) return true;
        return new WP_Error( 'forbidden', 'You are not assigned to translate this course.', [ 'status' => 403 ] );
    }

    /**
     * Write routes (save and apply): the path's entity must be editable by
     * this user in the workspace language through the translation-access
     * service. Source-language subtitle replacement keeps its own exact
     * source-subtitle grant authority. Reads stay on the read callback.
     */
    public function check_subtitle_workspace_write_permission( $request ) {
        if ( function_exists( 'is_user_logged_in' ) && ! is_user_logged_in() ) {
            return new WP_Error( 'login_required', 'Sign in before saving subtitles.', [ 'status' => 401 ] );
        }
        $course_id = (int) $request['id'];
        $course = $this->course_service ? $this->course_service->get_course_record( $course_id ) : null;
        $source_language = $course ? IARF_LMS_Localization_Service::normalize_language( $course->source_language ?? '' ) : '';
        $requested_language = IARF_LMS_Localization_Service::normalize_language( $request->get_param( 'language' ) );
        $target_language = IARF_LMS_Localization_Service::normalize_language( $request->get_param( 'target_language' ) );
        if ( $source_language && $requested_language === $source_language && $target_language && $this->source_subtitle_revision_service ) {
            $authorization = $this->source_subtitle_revision_service->authorization_for_actor( $course_id, $target_language, get_current_user_id() );
            return is_wp_error( $authorization ) ? $authorization : true;
        }
        if ( ! class_exists( 'IARF_LMS_Translation_Access' ) ) {
            return new WP_Error( 'forbidden', 'You may not save subtitles for this entity.', [ 'status' => 403 ] );
        }
        $may_save = IARF_LMS_Translation_Access::can_save_entity(
            get_current_user_id(),
            $course_id,
            (string) $requested_language,
            sanitize_key( (string) $request->get_param( 'entity_type' ) ),
            (int) $request->get_param( 'entity_id' )
        );
        if ( $may_save ) return true;
        return new WP_Error( 'forbidden', 'You may not save subtitles for this entity.', [ 'status' => 403 ] );
    }

    public function check_subtitle_workspace_permission( $request ) {
        $course_id = (int) $request['id'];
        if ( function_exists( 'is_user_logged_in' ) && ! is_user_logged_in() ) {
            return new WP_Error( 'login_required', 'Sign in before opening the translation workspace.', [ 'status' => 401 ] );
        }
        if ( $this->check_edit_perm( $course_id ) || $this->is_assigned_translator( $course_id, $request->get_param( 'language' ) ) ) return true;
        // A source-language subtitle workspace read/write is authorized by an
        // exact target-language source_subtitles grant. The target_language
        // selector is meaningful only for this source-language mode.
        $requested_language = IARF_LMS_Localization_Service::normalize_language( $request->get_param( 'language' ) );
        $course = $this->course_service->get_course_record( $course_id );
        $source_language = $course ? IARF_LMS_Localization_Service::normalize_language( $course->source_language ?? '' ) : '';
        $target_language = IARF_LMS_Localization_Service::normalize_language( $request->get_param( 'target_language' ) );
        if ( $source_language && $requested_language === $source_language && $target_language && $this->source_subtitle_revision_service ) {
            $authorization = $this->source_subtitle_revision_service->authorization_for_actor( $course_id, $target_language, get_current_user_id() );
            if ( ! is_wp_error( $authorization ) ) return true;
            return $authorization;
        }
        return new WP_Error( 'forbidden', 'You are not assigned to translate this course.', [ 'status' => 403 ] );
    }

    public function check_localization_read_permission( $request ) {
        $course_id = (int) $request['id'];
        if ( $this->check_edit_perm( $course_id ) || $this->is_assigned_translator( $course_id, $request->get_param( 'language' ) ) ) {
            return true;
        }
        if ( ! $this->feature_enabled( 'localized_public_reads', $course_id ) ) {
            return new WP_Error( 'lms_feature_disabled', 'Localized public reads are disabled for this course.', [ 'status' => 404 ] );
        }
        $course = $this->course_service->get_course_record( $course_id );
        if ( $course && IARF_LMS_Access_Policy::can_view_overview( $course, get_current_user_id() ) ) return true;
        return new WP_Error( 'forbidden', 'Access denied', [ 'status' => 403 ] );
    }

    public function check_media_read_permission( $request ) {
        $course_id = (int) $request['id'];
        if ( $this->check_edit_perm( $course_id ) || $this->is_assigned_translator( $course_id ) ) return true;
        if ( class_exists( 'IARF_LMS_Course_Preview_Service' ) ) {
            $preview_service = new IARF_LMS_Course_Preview_Service();
            $normalized_view = $preview_service->normalize_view( $request->get_param( 'view' ) );
            if ( is_wp_error( $normalized_view ) ) return $normalized_view;
            if ( $preview_service->is_preview_request( $normalized_view ) ) {
                $course = $this->course_service->get_course_record( $course_id );
                $resolved = $preview_service->resolve_for_read( $course, get_current_user_id(), $normalized_view );
                if ( is_wp_error( $resolved['error'] ) ) return $resolved['error'];
                // Grant rechecked on every read; expiry/revocation applies on
                // the immediate next request. Learner-level redaction stays in
                // the track formatters and resource resolver/reader paths.
                return true;
            }
        }
        if ( ! $this->feature_enabled( 'localized_public_reads', $course_id ) ) {
            return new WP_Error( 'lms_feature_disabled', 'Localized public reads are disabled for this course.', [ 'status' => 404 ] );
        }
        $course = $this->course_service->get_course_record( $course_id );
        if ( $course && IARF_LMS_Access_Policy::can_view_content( $course, get_current_user_id() ) ) return true;
        return new WP_Error( 'forbidden', 'Access denied', [ 'status' => 403 ] );
    }

    public function check_source_subtitle_revision_permission( $request ) {
        if ( ! is_user_logged_in() ) return new WP_Error( 'login_required', 'Sign in before replacing a source subtitle.', [ 'status' => 401 ] );
        if ( ! $this->source_subtitle_revision_service ) return new WP_Error( 'source_subtitles_not_available', 'The LMS source subtitle revision service is unavailable.', [ 'status' => 503 ] );
        $shape = $this->source_subtitle_request_shape_error( $request );
        if ( is_wp_error( $shape ) ) return $shape;
        $authorization = $this->source_subtitle_revision_service->authorization_for_actor(
            (int) $request['id'],
            (string) $request->get_param( 'target_language' ),
            get_current_user_id()
        );
        return is_wp_error( $authorization ) ? $authorization : true;
    }

    /** Reject a generic-media payload before it reaches the narrow service. */
    private function source_subtitle_request_shape_error( $request ) {
        $allowed = [
            'id',
            'target_language',
            'track_id',
            'source_id',
            'expected_revision',
            'expected_library_version_id',
            'expected_source_hash',
        ];
        foreach ( array_keys( (array) $request->get_params() ) as $key ) {
            if ( ! in_array( (string) $key, $allowed, true ) ) {
                return new WP_Error( 'source_subtitle_payload_rejected', 'This source subtitle endpoint does not accept generic media fields.', [ 'status' => 400 ] );
            }
        }
        $files = (array) $request->get_file_params();
        if ( 1 !== count( $files ) || ! isset( $files['subtitle_file'] ) || ! is_array( $files['subtitle_file'] ) ) {
            return new WP_Error( 'source_subtitle_file_required', 'Upload exactly one VTT or SRT file as subtitle_file.', [ 'status' => 422 ] );
        }
        return true;
    }

    /**
     * Whether the current user is a translator of this course (optionally in
     * one language) under the one access service: staff and managers, the
     * assigned translator, a declared reviewer, a bound in-date invitation,
     * or a shared grant that lets them read the working text.
     */
    private function is_assigned_translator( $course_id, $language = '' ) {
        return $this->translation_access_allows_read( (int) $course_id, $language );
    }

    /** Languages this user may read the working text in, from the access service. */
    private function assigned_translation_languages( $course_id ) {
        $user_id = get_current_user_id();
        if ( ! $user_id || ! class_exists( 'IARF_LMS_Translation_Access' ) ) return [];
        return IARF_LMS_Translation_Access::read_languages( (int) $course_id, $user_id );
    }

    /** Re-apply the translator boundary after localization compatibility code. */
    private function redact_translator_provider_fields( $course ) {
        $provider_fields = [
            'youtube_id', 'gdrive_file_id', 'subtitle_gdrive_id', 'file_version_id',
            'subtitle_version_id', 'media_url', 'subtitle_url', 'recording_url',
            'zoom_mode', 'generate_zoom', 'zoom_meeting_id', 'zoom_join_url',
            'zoom_passcode', 'manual_zoom_url', 'manual_zoom_passcode',
            'calendar_event_id', 'publish_to_calendar', 'reminder_sent',
            'library_item_id', 'library_sync_mode', 'library_sync_error',
        ];
        $redact_materials = static function( $materials ) use ( $provider_fields ) {
            foreach ( (array) $materials as $material ) {
                foreach ( $provider_fields as $field ) unset( $material->{$field} );
                unset( $material->url, $material->is_encrypted );
            }
        };
        $redact_syllabus = function( $items ) use ( &$redact_syllabus, $redact_materials, $provider_fields ) {
            foreach ( (array) $items as $item ) {
                foreach ( $provider_fields as $field ) unset( $item->{$field} );
                $redact_materials( $item->attachments ?? [] );
                $redact_syllabus( $item->occurrences ?? [] );
            }
        };
        foreach ( $provider_fields as $field ) unset( $course->{$field} );
        $redact_materials( $course->course_materials ?? [] );
        $redact_syllabus( $course->syllabus ?? [] );
    }

    /**
     * Keep in a public read only the translated text the course read shows this viewer.
     *
     * Course rows and session titles are public, as the course read shows them.
     * Session descriptions and material rows follow the course read's rule: the
     * viewer may open the content, or a share link opened that session. A
     * locked unit and its time slots keep their translated title and nothing
     * else, as the projection leaves their title to every reader. A share link
     * lifts a lock only where its grant lifts it.
     *
     * @param int   $course_id Course id.
     * @param array $snapshot  Published snapshot the rows come from.
     * @param array $rows      Snapshot localization rows.
     * @return array
     */
    private function public_localization_rows( $course_id, $snapshot, array $rows ) {
        $user_id = get_current_user_id();
        $course  = $this->course_service->get_course_record( $course_id );
        if ( ! $course || ! is_array( $snapshot['course'] ?? null ) ) {
            return array_values( array_filter( $rows, static function( $row ) {
                return 'course' === (string) ( $row['entity_type'] ?? '' );
            } ) );
        }
        $can_view_content = IARF_LMS_Access_Policy::can_view_content( $course, $user_id )
            || IARF_LMS_Unit_Progression::viewer_bypasses( $course, $user_id );
        $share       = ( $can_view_content || ! class_exists( 'IARF_LMS_Share_Access' ) ) ? null : IARF_LMS_Share_Access::grant_for( (int) $course_id, $snapshot );
        $assessment  = IARF_LMS_Unit_Progression::assess_for_course( (object) $snapshot['course'], $user_id, $snapshot );
        $unit_of_row = IARF_LMS_Unit_Progression::unit_map( (array) ( $snapshot['syllabus'] ?? [] ) );
        $owner_row   = [];
        foreach ( (array) ( $snapshot['attachments'] ?? [] ) as $attachment ) {
            $attachment = (array) $attachment;
            if ( (int) ( $attachment['id'] ?? 0 ) > 0 ) $owner_row[ (int) $attachment['id'] ] = (int) ( $attachment['syllabus_id'] ?? 0 );
        }

        $public = [];
        foreach ( $rows as $row ) {
            $type = (string) ( $row['entity_type'] ?? '' );
            if ( 'course' === $type ) {
                $public[] = $row;
                continue;
            }
            $entity_id = (int) ( $row['entity_id'] ?? 0 );
            if ( 'syllabus' === $type && isset( $unit_of_row[ $entity_id ] ) ) {
                $syllabus_id = $entity_id;
            } elseif ( 'attachment' === $type && isset( $owner_row[ $entity_id ] ) ) {
                $syllabus_id = $owner_row[ $entity_id ];
            } else {
                continue;
            }
            $unit_id = (int) ( $unit_of_row[ $syllabus_id ] ?? 0 );
            $lock    = $unit_id > 0 ? ( $assessment['locks'][ $unit_id ] ?? null ) : null;
            if ( 'attachment' === $type ) {
                $opened = $can_view_content || ( $share && $share->opens_attachment( $entity_id ) );
            } else {
                $opened = $can_view_content || ( $share && $share->opens_row( $entity_id ) );
            }
            if ( $opened && ( null === $lock || ( $share && $share->lifts_lock( $syllabus_id, $lock ) ) ) ) {
                $public[] = $row;
                continue;
            }
            // A locked unit, or one this reader may not open, gives its title only:
            // the course read shows a session's title to everyone. Material stays out.
            if ( 'syllabus' !== $type ) continue;
            $row['description'] = '';
            $public[]           = $row;
        }
        return $public;
    }

    /** Public responses expose presentation data, never workflow identities or source hashes. */
    public function format_public_localization( $row ) {
        $row = (array) $row;
        return [
            'entity_type' => sanitize_key( $row['entity_type'] ?? '' ),
            'entity_id' => (int) ( $row['entity_id'] ?? 0 ),
            'language' => (string) ( $row['language'] ?? $row['language_code'] ?? 'und' ),
            'title' => (string) ( $row['title'] ?? '' ),
            'description' => (string) ( $row['description'] ?? '' ),
            'status' => 'published',
        ];
    }

    public function format_public_language( $row ) {
        $row = (array) $row;
        $delivery = sanitize_key( $row['delivery_level'] ?? 'text' );
        return [
            'language' => (string) ( $row['language'] ?? $row['language_code'] ?? 'und' ),
            'delivery_level' => in_array( $delivery, [ 'text', 'subtitled', 'dubbed' ], true ) ? $delivery : 'text',
            'available_delivery_level' => in_array( sanitize_key( $row['available_delivery_level'] ?? '' ), [ 'text', 'subtitled', 'dubbed' ], true )
                ? sanitize_key( $row['available_delivery_level'] )
                : ( in_array( $delivery, [ 'text', 'subtitled', 'dubbed' ], true ) ? $delivery : 'text' ),
            'status' => 'published',
            'completion_percent' => (int) ( $row['completion_percent'] ?? 100 ),
            'source' => ! empty( $row['source'] ),
            'text' => array_key_exists( 'text', $row ) ? ! empty( $row['text'] ) : true,
            'subtitles' => ! empty( $row['subtitles'] ),
            'audio' => ! empty( $row['audio'] ),
            'has_translated_session' => ! empty( $row['has_translated_session'] ),
            'translated_session_count' => max( 0, (int) ( $row['translated_session_count'] ?? 0 ) ),
            'learner_ready_session_count' => max( 0, (int) ( $row['learner_ready_session_count'] ?? 0 ) ),
            'source_recording_count' => max( 0, (int) ( $row['source_recording_count'] ?? 0 ) ),
            'translated_recording_count' => max( 0, (int) ( $row['translated_recording_count'] ?? 0 ) ),
            // Safe public workflow metadata: the approved translation remains
            // live, but readers should not be told that it is the newest text.
            'carried_forward' => ! empty( $row['carried_forward'] ),
            'working_status' => in_array( ( $row['working_status'] ?? '' ), [ 'draft', 'in_review', 'approved', 'published' ], true ) ? (string) $row['working_status'] : null,
            'working_completion_percent' => isset( $row['working_completion_percent'] ) ? max( 0, min( 100, (int) $row['working_completion_percent'] ) ) : null,
        ];
    }

	/**
	 * Format an admitted learner track with its explicit delivery view.
	 *
	 * @param mixed  $track Canonical track.
	 * @param string $view Admitted course view.
	 * @return array
	 */
	public function format_public_media_track( $track, $view = '' ) {
		return $this->course_media_track_controller()->format_public_media_track( $track, $view );
	}

	/**
	 * Format an assigned translator track with its explicit delivery view.
	 *
	 * @param mixed  $track Canonical track.
	 * @param string $view Admitted course view.
	 * @return array
	 */
	public function format_translator_media_track( $track, $view = '' ) {
		return $this->course_media_track_controller()->format_translator_media_track( $track, $view );
	}

	/**
	 * Add request-time delivery to an admitted editor track.
	 *
	 * @param mixed  $track Canonical track.
	 * @param string $view Admitted course view.
	 * @return array
	 */
	public function hydrate_working_media_delivery_urls( $track, $view = '' ) {
		return $this->course_media_track_controller()->hydrate_working_media_delivery_urls( $track, $view );
	}


}
