<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
    function wp_strip_all_tags( $value ): string {
        return strip_tags( (string) $value );
    }
}

if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $value ): string {
        return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?: '';
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ): bool {
        return false;
    }
}

function assert_language_advertisement( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS language advertisement test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

$service = new IARF_LMS_Localization_Service();
$languages = [
    [ 'language' => 'en', 'source' => true, 'status' => 'published' ],
    [ 'language' => 'de', 'source' => false, 'status' => 'published' ],
];
$syllabus = [
    [ 'id' => 11, 'title' => 'Opening session', 'description' => '<p>Welcome and orientation.</p>' ],
    [ 'id' => 12, 'title' => 'Closing session', 'description' => '' ],
];
$incomplete = [
    [
        'entity_type' => 'syllabus',
        'entity_id' => 11,
        'language' => 'de',
        'title' => 'Eröffnung',
        'description' => '',
        'status' => 'published',
        'is_stale' => false,
    ],
    [
        'entity_type' => 'course',
        'entity_id' => 7,
        'language' => 'de',
        'title' => 'Kursübersicht',
        'description' => 'Vollständig',
        'status' => 'published',
        'is_stale' => false,
    ],
];

$rows = $service->add_learning_content_coverage( 7, $languages, false, $incomplete, $syllabus, [] );
assert_language_advertisement( false === $rows[1]['has_translated_session'], 'an overview or partial session advertised a target language' );
assert_language_advertisement( 0 === $rows[1]['translated_session_count'], 'a missing required source field counted as a complete translated unit' );

$approved = [ [
    'entity_type' => 'syllabus',
    'entity_id' => 11,
    'language' => 'de',
    'title' => 'Eröffnung',
    'description' => '<p>Willkommen und Orientierung.</p>',
    'status' => 'approved',
    'is_stale' => false,
] ];
$working = $service->add_learning_content_coverage( 7, $languages, true, $approved, $syllabus, [] );
assert_language_advertisement( true === $working[1]['has_translated_session'], 'an approved complete working unit was not marked ready for publication' );
$public = $service->add_learning_content_coverage( 7, $languages, false, $approved, $syllabus, [] );
assert_language_advertisement( false === $public[1]['has_translated_session'], 'an approved but unpublished unit leaked into public language choices' );

$published = $approved;
$published[0]['status'] = 'published';
$main = [
    'entity_type' => 'syllabus',
    'entity_id' => 11,
    'role' => 'main',
    'language_code' => 'en',
    'timeline_group' => 'original',
    'readiness_status' => 'ready',
    'sources' => [ [ 'provider' => 'youtube', 'provider_ref' => 'AbCdEfGhI12', 'readiness_status' => 'ready' ] ],
];
$without_media = $service->add_learning_content_coverage( 7, $languages, false, $published, $syllabus, [ $main ] );
assert_language_advertisement( false === $without_media[1]['has_translated_session'], 'text-only localization of a recorded session was exposed as a learner language' );
assert_language_advertisement( 1 === $without_media[1]['source_recording_count'], 'ready source recording coverage was not counted' );

$subtitled_languages = $languages;
$subtitled_languages[1]['delivery_level'] = 'subtitled';
$processing_subtitle = [
    'entity_type' => 'syllabus',
    'entity_id' => 11,
    'role' => 'subtitle',
    'language_code' => 'de',
    'timeline_group' => 'original',
    'readiness_status' => 'processing',
    'sources' => [ [ 'readiness_status' => 'ready' ] ],
];
$processing = $service->add_learning_content_coverage( 7, $subtitled_languages, false, $published, $syllabus, [ $main, $processing_subtitle ] );
assert_language_advertisement( false === $processing[1]['has_translated_session'], 'a processing subtitle was treated as learner-ready' );

$wrong_session_subtitle = $processing_subtitle;
$wrong_session_subtitle['entity_id'] = 12;
$wrong_session_subtitle['readiness_status'] = 'ready';
$mismatched = $service->add_learning_content_coverage( 7, $subtitled_languages, false, $published, $syllabus, [ $main, $wrong_session_subtitle ] );
assert_language_advertisement( false === $mismatched[1]['has_translated_session'], 'localized media on another session satisfied the translated session' );

$ready_subtitle = $processing_subtitle;
$ready_subtitle['readiness_status'] = 'ready';
$subtitled = $service->add_learning_content_coverage( 7, $subtitled_languages, false, $published, $syllabus, [ $main, $ready_subtitle ] );
assert_language_advertisement( true === $subtitled[1]['has_translated_session'], 'a complete published unit plus ready subtitle was not advertised' );
assert_language_advertisement( 'subtitled' === $subtitled[1]['available_delivery_level'], 'learner-visible subtitle coverage was not exposed as the actual translation level' );
assert_language_advertisement( 1 === $subtitled[1]['translated_recording_count'], 'ready subtitle coverage was not counted' );

$text_with_subtitles = $service->add_learning_content_coverage( 7, $languages, false, $published, $syllabus, [ $main, $ready_subtitle ] );
assert_language_advertisement( true === $text_with_subtitles[1]['has_translated_session'], 'a text target with learner-ready subtitles on its recorded session was hidden' );
assert_language_advertisement( 'subtitled' === $text_with_subtitles[1]['available_delivery_level'], 'actual subtitle delivery did not supersede the weaker text declaration' );

$dubbed_languages = $languages;
$dubbed_languages[1]['delivery_level'] = 'dubbed';
$recut_dub = $ready_subtitle;
$recut_dub['role'] = 'dub';
$recut_dub['dub_mode'] = 'separate_video';
$recut_dub['timeline_group'] = 'translated-recut';
$dubbed = $service->add_learning_content_coverage( 7, $dubbed_languages, false, $published, $syllabus, [ $main, $recut_dub ] );
assert_language_advertisement( true === $dubbed[1]['has_translated_session'], 'a ready separate-video dub did not cover its source recording entity' );
assert_language_advertisement( 'dubbed' === $dubbed[1]['available_delivery_level'], 'learner-visible dub coverage was not exposed as the actual translation level' );

$archive_audio = $recut_dub;
$archive_audio['dub_mode'] = 'alternate_audio';
$archive_audio['timeline_group'] = 'original';
$archive_audio['sources'] = [ [ 'provider' => 'google_drive', 'provider_ref' => 'archive-audio', 'readiness_status' => 'ready' ] ];
$archive_only = $service->add_learning_content_coverage( 7, $dubbed_languages, false, $published, $syllabus, [ $main, $archive_audio ] );
assert_language_advertisement( false === $archive_only[1]['has_translated_session'], 'an archive-only alternate audio master was treated as learner delivery' );

$wrong_youtube_audio = $archive_audio;
$wrong_youtube_audio['sources'][] = [ 'provider' => 'youtube', 'provider_ref' => 'ZyXwVuTsR98', 'readiness_status' => 'ready' ];
$wrong_youtube = $service->add_learning_content_coverage( 7, $dubbed_languages, false, $published, $syllabus, [ $main, $wrong_youtube_audio ] );
assert_language_advertisement( false === $wrong_youtube[1]['has_translated_session'], 'alternate audio on a different YouTube video was treated as a realization of the source video' );

$youtube_audio = $archive_audio;
$youtube_audio['sources'][] = [ 'provider' => 'youtube', 'provider_ref' => 'AbCdEfGhI12', 'readiness_status' => 'ready' ];
$youtube_dubbed = $service->add_learning_content_coverage( 7, $dubbed_languages, false, $published, $syllabus, [ $main, $youtube_audio ] );
assert_language_advertisement( true === $youtube_dubbed[1]['has_translated_session'], 'a linked YouTube alternate-audio realization on the source video was not learner-ready' );

// A course with two sessions, each offered at two time slots, has six syllabus
// rows (two sessions plus four child rows). Learners count two sessions.
$repeated_syllabus = [
    [ 'id' => 11, 'parent_id' => 0, 'title' => 'Opening session', 'description' => '' ],
    [ 'id' => 12, 'parent_id' => 0, 'title' => 'Closing session', 'description' => '' ],
    [ 'id' => 21, 'parent_id' => 11, 'title' => 'Opening session: first time slot', 'description' => '' ],
    [ 'id' => 22, 'parent_id' => 11, 'title' => 'Opening session: second time slot', 'description' => '' ],
    [ 'id' => 23, 'parent_id' => 12, 'title' => 'Closing session: first time slot', 'description' => '' ],
    [ 'id' => 24, 'parent_id' => 12, 'title' => 'Closing session: second time slot', 'description' => '' ],
];
$repeated_published = array_map( static function ( array $row ): array {
    return [
        'entity_type' => 'syllabus',
        'entity_id' => $row['id'],
        'language' => 'de',
        'title' => 'Übersetzt ' . $row['id'],
        'description' => '',
        'status' => 'published',
        'is_stale' => false,
    ];
}, $repeated_syllabus );
$repeated = $service->add_learning_content_coverage( 7, $subtitled_languages, false, $repeated_published, $repeated_syllabus, [ $main, $ready_subtitle ] );
assert_language_advertisement( 2 === $repeated[0]['translated_session_count'] && 2 === $repeated[0]['learner_ready_session_count'], 'time slots were counted as extra sessions of the source language' );
assert_language_advertisement( 2 === $repeated[1]['translated_session_count'], 'time slots were counted as extra translated sessions' );
assert_language_advertisement( 1 === $repeated[1]['learner_ready_session_count'], 'the recorded session with ready subtitles was not counted once' );
assert_language_advertisement( true === $repeated[1]['has_translated_session'], 'grouping time slots hid a learner-ready session' );

// Each time slot of the closing session has its own recording with subtitles.
$slot_tracks = [];
foreach ( [ 23, 24 ] as $slot_id ) {
    $slot_main = $main;
    $slot_main['entity_id'] = $slot_id;
    $slot_main['sources'] = [ [ 'provider' => 'youtube', 'provider_ref' => 'Slot' . $slot_id . 'Video', 'readiness_status' => 'ready' ] ];
    $slot_subtitle = $ready_subtitle;
    $slot_subtitle['entity_id'] = $slot_id;
    $slot_tracks[] = $slot_main;
    $slot_tracks[] = $slot_subtitle;
}
$slot_recorded = $service->add_learning_content_coverage( 7, $subtitled_languages, false, $repeated_published, $repeated_syllabus, $slot_tracks );
assert_language_advertisement( 1 === $slot_recorded[1]['learner_ready_session_count'], 'two ready time slots of one session were counted as two sessions' );
assert_language_advertisement( 2 === $slot_recorded[1]['source_recording_count'], 'each time slot recording should still count as a recording' );

$orphaned_syllabus = $repeated_syllabus;
$orphaned_syllabus[] = [ 'id' => 31, 'parent_id' => 99, 'title' => 'Slot of a removed session', 'description' => '' ];
$orphaned_published = $repeated_published;
$orphaned_published[] = [ 'entity_type' => 'syllabus', 'entity_id' => 31, 'language' => 'de', 'title' => 'Verwaist', 'description' => '', 'status' => 'published', 'is_stale' => false ];
$orphaned = $service->add_learning_content_coverage( 7, $languages, false, $orphaned_published, $orphaned_syllabus, [] );
assert_language_advertisement( 2 === $orphaned[0]['learner_ready_session_count'] && 2 === $orphaned[1]['learner_ready_session_count'], 'a time slot whose session is missing was counted as a session' );
$orphan_only = $service->add_learning_content_coverage( 7, $languages, false, [ end( $orphaned_published ) ], $orphaned_syllabus, [] );
assert_language_advertisement( true === $orphan_only[1]['has_translated_session'] && 0 === $orphan_only[1]['learner_ready_session_count'], 'leaving orphans out of the counts changed the publication gate' );

// The working read without snapshots builds rows from one joined query.
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
$GLOBALS['wpdb'] = new class( $repeated_syllabus, $repeated_published ) {
    public $prefix = 'wp_';
    public function __construct( private array $syllabus, private array $localizations ) {}
    public function prepare( $query, ...$args ) { return $query; }
    public function get_var( $query ) { return 'en'; }
    public function get_results( $query, $output = null ) {
        $rows = [];
        foreach ( $this->syllabus as $row ) {
            foreach ( $this->localizations as $localization ) {
                if ( $localization['entity_id'] !== $row['id'] ) continue;
                $joined = [
                    'id' => $row['id'], 'source_title' => $row['title'], 'source_description' => $row['description'],
                    'entity_type' => 'syllabus', 'entity_id' => $row['id'], 'language_code' => 'de',
                    'title' => $localization['title'], 'description' => '', 'status' => 'approved', 'is_stale' => 0,
                ];
                // Only a selected column reaches the row (ORDER BY also names parent_id).
                if ( str_contains( (string) strstr( $query, 'FROM', true ), 's.parent_id' ) ) $joined['parent_id'] = (string) $row['parent_id'];
                $rows[] = $joined;
            }
        }
        return $rows;
    }
};
$joined = $service->add_learning_content_coverage( 7, $languages, true, null, null, [] );
assert_language_advertisement( 2 === $joined[0]['translated_session_count'] && 2 === $joined[1]['learner_ready_session_count'], 'the joined working read counted time slots as sessions' );
unset( $GLOBALS['wpdb'] );

$repeated_text = $service->add_learning_content_coverage( 7, $languages, false, $repeated_published, $repeated_syllabus, [] );
assert_language_advertisement( 2 === $repeated_text[1]['learner_ready_session_count'], 'text-ready time slots were counted as separate sessions' );

echo "LMS language advertisement test passed.\n";
