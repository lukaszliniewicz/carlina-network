<?php
/**
 * The course read puts a translation on a session only where the reader may
 * read that session's text. A locked unit and its time slots keep their
 * translated title, as the projection shows it to every reader, and nothing
 * else: no description, no source description and no material.
 *
 * The projection withholds a locked unit's description and materials; the
 * localization step that follows must not write them back. A share link grant
 * opens a unit with its time slots, and a lock it lifts is already cleared by
 * the projection. The real localization service runs over a course read fixture.
 *
 *   php tests/lms_course_read_locked_translation_test.php   (from the repository root)
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['clt_options'] = [ 'iarf_lms_localized_public_reads_enabled' => '1' ];
function get_option( $name, $default = false ) { return $GLOBALS['clt_options'][ $name ] ?? $default; }
function sanitize_key( $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_strip_all_tags( $value ): string { return trim( strip_tags( (string) $value ) ); }
function is_wp_error( $value ): bool { return false; }
function __( $text, $domain = 'default' ) { return $text; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

/** The share grant surface the enrichment reads: which sessions it opens. */
final class Clt_Share_Grant {
    /** @param int[] $rows */
    public function __construct( private array $rows ) {}
    public function opens_row( $row_id ): bool { return in_array( (int) $row_id, $this->rows, true ); }
}

$passes = 0;
function clt_assert( bool $condition, string $message ): void {
    global $passes;
    if ( ! $condition ) {
        fwrite( STDERR, "Course read translation lock test failed: {$message}\n" );
        exit( 1 );
    }
    $passes++;
}

/** The lock the projection stamps on unit 20 and, by inheritance, on its time slot. */
const CLT_LOCKED = [ 'reason' => 'date', 'opens_at' => '2099-01-01T00:00:00Z' ];

/**
 * A course read as the projection leaves it for this viewer: a locked unit has no
 * description, and its materials are gone. The fixture keeps the source materials
 * of unit 20 and of its slot anyway, so the tests show that the translation step
 * never translates them.
 *
 * @param bool        $can_view_content Whether the viewer may open the content.
 * @param array|null  $lock_of_unit_20  Lock on unit 20, or null when open.
 * @param object|null $share            Share grant for a visitor.
 */
function clt_course( bool $can_view_content, $lock_of_unit_20, $share = null ): object {
    $material_20 = (object) [ 'id' => 201, 'title' => 'Material two', 'description' => 'Source material two' ];
    $material_21 = (object) [ 'id' => 202, 'title' => 'Slot material', 'description' => 'Source slot material' ];
    $slot_20 = (object) [ 'id' => 21, 'parent_id' => 20, 'title' => 'Unit two, slot', 'lock' => $lock_of_unit_20, 'attachments' => [ $material_21 ] ];
    $unit_20 = (object) [ 'id' => 20, 'parent_id' => 0, 'title' => 'Unit two', 'lock' => $lock_of_unit_20, 'attachments' => [ $material_20 ], 'occurrences' => [ $slot_20 ] ];
    $course = (object) [
        'id' => 42,
        'source_language' => 'en',
        'title' => 'Dated course',
        'capabilities' => [ 'can_view_content' => $can_view_content ],
        '_iarf_published_languages' => [
            [ 'language' => 'en', 'source' => true, 'delivery_level' => 'text', 'available_delivery_level' => 'text', 'status' => 'published', 'completion_percent' => 100, 'text' => true ],
            [ 'language' => 'de', 'source' => false, 'delivery_level' => 'text', 'available_delivery_level' => 'text', 'status' => 'published', 'completion_percent' => 100, 'text' => true, 'has_translated_session' => true, 'translated_session_count' => 2, 'learner_ready_session_count' => 2 ],
        ],
        '_iarf_published_syllabus' => [
            [ 'id' => 10, 'parent_id' => 0, 'title' => 'Unit one', 'description' => 'Unit one text' ],
            [ 'id' => 20, 'parent_id' => 0, 'title' => 'Unit two', 'description' => 'Unit two text' ],
            [ 'id' => 21, 'parent_id' => 20, 'title' => 'Unit two, slot', 'description' => '' ],
        ],
        '_iarf_published_localizations' => [
            [ 'entity_type' => 'course', 'entity_id' => 42, 'language' => 'de', 'title' => 'Kurs', 'description' => 'Kursbeschreibung', 'status' => 'published' ],
            [ 'entity_type' => 'syllabus', 'entity_id' => 10, 'language' => 'de', 'title' => 'Einheit eins', 'description' => 'Text der Einheit eins', 'status' => 'published' ],
            [ 'entity_type' => 'syllabus', 'entity_id' => 20, 'language' => 'de', 'title' => 'Einheit zwei', 'description' => 'Text der Einheit zwei', 'status' => 'published' ],
            [ 'entity_type' => 'syllabus', 'entity_id' => 21, 'language' => 'de', 'title' => 'Einheit zwei, Termin', 'description' => 'Termin der Einheit zwei', 'status' => 'published' ],
            [ 'entity_type' => 'attachment', 'entity_id' => 201, 'language' => 'de', 'title' => 'Material zwei', 'description' => 'Materialtext zwei', 'status' => 'published' ],
            [ 'entity_type' => 'attachment', 'entity_id' => 202, 'language' => 'de', 'title' => 'Terminmaterial', 'description' => 'Terminmaterialtext', 'status' => 'published' ],
        ],
        'syllabus' => [
            (object) [ 'id' => 10, 'parent_id' => 0, 'title' => 'Unit one', 'description' => 'Unit one text', 'attachments' => [], 'occurrences' => [], 'lock' => null ],
            $unit_20,
        ],
        'course_materials' => [],
        'upcoming_sessions' => [],
        'upcoming_occurrences' => [],
    ];
    if ( null !== $share ) {
        $course->_iarf_share_grant = $share;
    }
    return $course;
}

/**
 * The read of a course as German, keyed by unit and time slot id.
 *
 * @return array<int,array<string,mixed>>
 */
function clt_read( object $course ): array {
    $service = new IARF_LMS_Localization_Service();
    $read    = $service->enrich_course_response( $course, 'de', false, false );
    clt_assert( 'de' === $read->resolved_language && 'de' === $read->requested_language && false === $read->fallback_used, 'The course read did not resolve German for the fixture.' );
    $rows = [];
    foreach ( $read->syllabus as $session ) {
        foreach ( array_merge( [ $session ], (array) ( $session->occurrences ?? [] ) ) as $row ) {
            $rows[ (int) $row->id ] = [
                'title'                  => (string) $row->title,
                'description'            => $row->description ?? null,
                'has_source_description' => property_exists( $row, 'source_description' ),
                'requested_language'     => $row->requested_language ?? null,
                'resolved_language'      => $row->resolved_language ?? null,
                'fallback_used'          => $row->fallback_used ?? null,
                'attachments'            => array_map( static fn( $material ) => [
                    'title'       => (string) $material->title,
                    'description' => $material->description ?? null,
                ], (array) ( $row->attachments ?? [] ) ),
            ];
        }
    }
    return $rows;
}

/** Whether a read row carries any German material text. */
function clt_has_german_material( array $row ): bool {
    foreach ( $row['attachments'] as $material ) {
        if ( in_array( $material['title'], [ 'Material zwei', 'Terminmaterial' ], true ) ) return true;
        if ( in_array( $material['description'], [ 'Materialtext zwei', 'Terminmaterialtext' ], true ) ) return true;
    }
    return false;
}

// 1. A learner on a dated course reads the translation of an open unit ...
$learner = clt_read( clt_course( true, null ) );
clt_assert( 'Einheit eins' === $learner[10]['title'] && 'Text der Einheit eins' === $learner[10]['description'], 'A learner lost the translation of an open unit.' );
clt_assert( 'Material zwei' === $learner[20]['attachments'][0]['title'], 'A learner lost the translated material of an open unit.' );

// 2. ... and a locked unit keeps its translated title, and nothing else.
$locked = clt_read( clt_course( true, CLT_LOCKED ) );
foreach ( [ 20 => 'Einheit zwei', 21 => 'Einheit zwei, Termin' ] as $id => $title ) {
    clt_assert( $title === $locked[ $id ]['title'], "A learner did not get the translated title of locked row {$id}." );
    clt_assert( null === $locked[ $id ]['description'] && false === $locked[ $id ]['has_source_description'], "A learner read the text of locked row {$id}." );
    clt_assert( ! clt_has_german_material( $locked[ $id ] ), "A learner read the translated material of locked row {$id}." );
    clt_assert( 'de' === $locked[ $id ]['requested_language'] && 'de' === $locked[ $id ]['resolved_language'] && false === $locked[ $id ]['fallback_used'], "A locked row {$id} with a translated title was not marked as resolved." );
}
clt_assert( 'Einheit eins' === $locked[10]['title'], 'A locked unit changed the translation of an open unit.' );

// 2b. A locked unit without a German title keeps its source title, and says it is a fallback.
$untranslated_course = clt_course( true, CLT_LOCKED );
$untranslated_course->_iarf_published_localizations = array_values( array_filter(
    $untranslated_course->_iarf_published_localizations,
    static fn( $row ) => ! ( 'syllabus' === $row['entity_type'] && 20 === (int) $row['entity_id'] ),
) );
$untranslated = clt_read( $untranslated_course );
clt_assert( 'Unit two' === $untranslated[20]['title'] && null === $untranslated[20]['description'], 'A locked unit without a German title was not left in its source title.' );
clt_assert( 'de' === $untranslated[20]['requested_language'] && 'en' === $untranslated[20]['resolved_language'] && true === $untranslated[20]['fallback_used'], 'A locked unit without a German title was not marked as a fallback.' );
clt_assert( 'Einheit zwei, Termin' === $untranslated[21]['title'], 'A time slot of a locked unit lost its own translated title.' );

// 3. A share link opens its unit with its time slots. A locked unit it names keeps its translated title only.
$shared_open = clt_read( clt_course( false, null, new Clt_Share_Grant( [ 10, 20, 21 ] ) ) );
clt_assert( 'Text der Einheit eins' === $shared_open[10]['description'], 'A share link lost the translation of its unit.' );
clt_assert( 'Text der Einheit zwei' === $shared_open[20]['description'], 'A share link with a lifted lock did not get its translation.' );

$shared_locked = clt_read( clt_course( false, CLT_LOCKED, new Clt_Share_Grant( [ 20, 21 ] ) ) );
clt_assert( 'Einheit zwei' === $shared_locked[20]['title'] && null === $shared_locked[20]['description'], 'A share link to a locked unit did not keep its translated title only.' );
clt_assert( 'Einheit zwei, Termin' === $shared_locked[21]['title'] && null === $shared_locked[21]['description'], 'A share link to a locked time slot did not keep its translated title only.' );
clt_assert( ! clt_has_german_material( $shared_locked[20] ) && ! clt_has_german_material( $shared_locked[21] ), 'A share link read the translated material of a locked unit.' );

// A share link that names no locked unit leaves it in its source title, as the course read does for any session it does not open.
$unnamed = clt_read( clt_course( false, CLT_LOCKED, new Clt_Share_Grant( [ 10 ] ) ) );
clt_assert( 'Unit two' === $unnamed[20]['title'] && null === $unnamed[20]['description'], 'A share link read a locked unit it does not name.' );

// 4. A visitor without a share link gets session titles only, as before.
$visitor = clt_read( clt_course( false, null ) );
clt_assert( 'Unit one text' === $visitor[10]['description'], 'A visitor received a translated session text.' );

fwrite( STDOUT, "Course read translation lock tests passed ({$passes} assertions).\n" );
