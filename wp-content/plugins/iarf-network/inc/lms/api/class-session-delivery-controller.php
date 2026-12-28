<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../services/class-session-delivery-preflight.php';

/** Read-only delivery planning through the existing course authorities. */
final class IARF_LMS_Session_Delivery_Controller {
    private $authorize;
    private $courses;
    private $localization;

    public function __construct( callable $authorize, $courses = null, $localization = null ) {
        $this->authorize = $authorize;
        $this->courses = $courses ?: new IARF_Course_Service();
        $this->localization = $localization ?: new IARF_LMS_Localization_Service();
    }

    public function preflight( $request ) {
        $allowed = call_user_func( $this->authorize, $request );
        if ( true !== $allowed ) return is_wp_error( $allowed ) ? $allowed : new WP_Error( 'forbidden', 'Access denied.', [ 'status' => 403 ] );
        $body = $request->get_json_params();
        if ( null === $body ) $body = $request->get_body_params();
        if ( ! is_array( $body ) ) return new WP_Error( 'session_delivery_manifest_invalid', 'A delivery manifest is required.', [ 'status' => 400 ] );
        // The MCP preview transport adds this immutable no-write marker.
        if ( isset( $body['dry_run'] ) && true === $body['dry_run'] ) unset( $body['dry_run'] );
        $id = (int) $request['id'];
        $course = $this->courses->get_course_record( $id );
        if ( is_wp_error( $course ) ) return $course;
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        $revision = (int) ( $course->content_revision ?? 0 );
        $guard = $this->localization->assert_expected_revision( $id, $body['expected_revision'] ?? 0, false );
        if ( is_wp_error( $guard ) ) return $guard;
        $syllabus = $this->courses->get_syllabus_write_snapshot( $id );
        if ( is_wp_error( $syllabus ) ) return $syllabus;
        $tracks = $this->localization->get_media_tracks( $id, true );
        if ( is_wp_error( $tracks ) ) return $tracks;
        $languages = $this->localization->get_course_languages( $id, true, $tracks );
        if ( is_wp_error( $languages ) ) return $languages;
        $entities = $this->localization->get_source_entities( $id );
        if ( is_wp_error( $entities ) ) return $entities;
        $localizations = $this->localization->get_localizations( $id, [], true );
        if ( is_wp_error( $localizations ) ) return $localizations;
        $result = IARF_LMS_Session_Delivery_Preflight::inspect( [
            'course' => (array) $course,
            'syllabus' => $syllabus['items'],
            'languages' => $languages,
            'source_entities' => $entities,
            'localizations' => $localizations,
            'media_tracks' => $tracks,
        ], $body );
        if ( is_wp_error( $result ) ) return $result;
        $guard = $this->localization->assert_expected_revision( $id, $revision, false );
        if ( is_wp_error( $guard ) ) return $guard;
        $allowed = call_user_func( $this->authorize, $request );
        if ( true !== $allowed ) return is_wp_error( $allowed ) ? $allowed : new WP_Error( 'forbidden', 'Access denied.', [ 'status' => 403 ] );
        $response = rest_ensure_response( $result );
        $response->header( 'Cache-Control', 'no-store, private' );
        return $response;
    }
}
