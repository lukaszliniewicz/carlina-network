<?php
/**
 * TR-23a round 2 (R1, R2): the S3 working-text filter in
 * enrich_course_response must only restrict readers whose per-language
 * answer actually lists readable entities, and must reach working media
 * tracks. Patterned on the localization service with its row sources
 * stubbed, as the review probes did.
 */
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
    public function __construct( private string $code, private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function wp_kses_post( $value ): string { return (string) $value; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function get_option( $name, $default = false ) {
    if ( 'iarf_lms_localized_public_canary_course_ids' === $name ) return [];
    if ( 'iarf_lms_localized_public_reads_enabled' === $name ) return '1';
    return $default;
}
function absint( $value ): int { return abs( (int) $value ); }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

final class Translation_Access_Enrich_Stub extends IARF_LMS_Localization_Service {
    public array $languages_list = [
        [ 'language' => 'en', 'source' => true, 'status' => 'published' ],
        [ 'language' => 'de', 'source' => false, 'status' => 'draft' ],
        [ 'language' => 'fr', 'source' => false, 'status' => 'draft' ],
    ];
    public function __construct() {}
    public function get_localizations( $course_id, $filters = [], $include_working = false ) {
        $titles = [
            'de' => [ 'course' => 'Kurs (Entwurf)', 'syllabus:12' => 'Sitzung 12', 'syllabus:13' => 'Sitzung 13' ],
            'fr' => [ 'course' => 'Cours (brouillon)', 'syllabus:12' => 'Séance 12 FR', 'syllabus:13' => 'Séance 13 FR' ],
        ];
        $rows = [];
        foreach ( $titles as $language => $by_entity ) {
            foreach ( $by_entity as $key => $title ) {
                [ $entity_type, $entity_id ] = array_pad( explode( ':', $key === 'course' ? 'course:41' : $key ), 2, '0' );
                $rows[] = [
                    'entity_type' => $entity_type, 'entity_id' => (int) $entity_id,
                    'language' => $language, 'language_code' => $language,
                    'status' => 'draft', 'workflow_status' => 'draft',
                    'title' => $title, 'description' => '', 'source_hash' => str_repeat( 'a', 64 ),
                    'is_stale' => false, 'revision' => 1, 'review_notes' => 'note-' . $language . '-' . $key,
                ];
            }
        }
        if ( ! empty( $filters['language'] ) ) {
            $rows = array_values( array_filter( $rows, static fn( $row ) => $row['language'] === $filters['language'] ) );
        }
        return $rows;
    }
    public function get_course_languages( $course_id, $include_working = false, ?array $prefetched_media_tracks = null ) {
        return $this->languages_list;
    }
    public function get_media_tracks( $course_id, $include_working = false ) { return []; }
}

function enrich_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Translation access enrich test failed: {$message}\n" );
        exit( 1 );
    }
}

function enrich_course( $access ): object {
    $course = (object) [
        'id' => 41, 'title' => 'Course', 'source_language' => 'en', 'content_revision' => 3,
        'published_revision_id' => 0, 'capabilities' => [ 'can_view_content' => true ],
        'syllabus' => [
            (object) [ 'id' => 12, 'title' => 'Session 12', 'attachments' => [], 'occurrences' => [] ],
            (object) [ 'id' => 13, 'title' => 'Session 13', 'attachments' => [], 'occurrences' => [] ],
        ],
        '_iarf_working_media_tracks' => [
            [ 'entity_type' => 'syllabus', 'entity_id' => 12, 'language_code' => 'en', 'role' => 'video', 'id' => 1 ],
            [ 'entity_type' => 'syllabus', 'entity_id' => 13, 'language_code' => 'de', 'role' => 'subtitle', 'id' => 2 ],
        ],
    ];
    if ( null !== $access ) $course->capabilities['translation_access'] = $access;
    return $course;
}

$service = new Translation_Access_Enrich_Stub();

/* No map at all: exactly the pre-S3 behaviour */
$r = $service->enrich_course_response( enrich_course( null ), 'de', true );
enrich_assert( 'Kurs (Entwurf)' === $r->title && 'Sitzung 12' === $r->syllabus[0]->title && 6 === count( $r->localizations ) && [ 1, 2 ] === array_column( $r->media_tracks, 'id' ), 'without an access map the working rows and tracks are unfiltered' );

/* Preview grantee: an empty map must not hide the working text (R1) */
$r = $service->enrich_course_response( enrich_course( [] ), 'de', true );
enrich_assert( 'Kurs (Entwurf)' === $r->title && 'Sitzung 13' === $r->syllabus[1]->title && 6 === count( $r->localizations ), 'a preview grantee still sees the working text' );

/* Manager reading a language that is no longer a target: no slim entry, no restriction (R1) */
$r = $service->enrich_course_response( enrich_course( [ 'de' => [ 'read' => true, 'read_entities' => 'all' ] ] ), 'fr', true );
enrich_assert( 'Cours (brouillon)' === $r->title && 'Séance 13 FR' === $r->syllabus[1]->title, 'a manager in a disabled language still sees its working rows' );

/* Session grant: only their session's working rows, titles and tracks (S3, R2) */
$r = $service->enrich_course_response( enrich_course( [ 'de' => [ 'read' => true, 'read_entities' => [ 'syllabus:12' ] ] ] ), 'de', true );
enrich_assert( 'Course' === $r->title, 'the session holder does not get the course working title' );
enrich_assert( 'Sitzung 12' === $r->syllabus[0]->title && 'Session 13' === $r->syllabus[1]->title, 'the session holder gets only their session working title' );
$de_rows = array_filter( $r->localizations, static fn( $row ) => 'de' === $row['language_code'] );
enrich_assert( 1 === count( $de_rows ) && 'syllabus:12' === array_values( $de_rows )[0]['entity_type'] . ':' . array_values( $de_rows )[0]['entity_id'], 'the session holder localizations contain only their session' );
enrich_assert( [ 1 ] === array_column( $r->media_tracks, 'id' ), 'the session holder keeps only their session working track' );

echo "LMS translation access enrich test passed.\n";
