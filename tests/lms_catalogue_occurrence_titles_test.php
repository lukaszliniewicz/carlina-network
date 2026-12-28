<?php
/**
 * Catalogue calendar slot titles follow the read's resolved language through
 * the published snapshot's own translations only.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ): string {
        return trim( strip_tags( (string) $value ) );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

$assertions = 0;
$check = static function ( bool $condition, string $message ) use ( &$assertions ): void {
    ++$assertions;
    if ( ! $condition ) {
        fwrite( STDERR, "Catalogue occurrence titles test failed: {$message}\n" );
        exit( 1 );
    }
};

$localize = new ReflectionMethod( IARF_LMS_Localization_Service::class, 'localize_upcoming_occurrences' );
$localize->setAccessible( true );
$service = new IARF_LMS_Localization_Service();

$entry = static function ( int $session, int $occurrence, string $title, string $session_title ): array {
    return [
        'session_id' => $session,
        'occurrence_id' => $occurrence,
        'title' => $title,
        'session_title' => $session_title,
        'start_time' => '2099-01-01T10:00:00Z',
        'duration_minutes' => 60,
        'permalink' => '',
    ];
};
$translation = static function ( int $id, string $title, string $language = 'de', string $status = 'published' ): array {
    return [ 'entity_type' => 'syllabus', 'entity_id' => $id, 'language' => $language, 'title' => $title, 'status' => $status ];
};

$course = (object) [
    'upcoming_occurrences' => [
        $entry( 101, 0, 'Opening', 'Opening' ),
        $entry( 102, 1021, 'Morning slot', 'Repeated' ),
        $entry( 102, 1022, 'Repeated', 'Repeated' ),
        $entry( 103, 0, 'Untranslated', 'Untranslated' ),
    ],
    '_iarf_occurrence_localizations' => [
        $translation( 101, 'Eröffnung' ),
        $translation( 102, 'Wiederholung' ),
        $translation( 1021, 'Vormittag' ),
        $translation( 103, 'Nur Japanisch', 'ja' ),
        $translation( 103, 'Entwurf', 'de', 'approved' ),
        [ 'entity_type' => 'course', 'entity_id' => 103, 'language' => 'de', 'title' => 'Kurs', 'status' => 'published' ],
    ],
];
$localize->invoke( $service, $course, 'de' );
[ $single, $own, $inherited, $missing ] = $course->upcoming_occurrences;
$check( 'Eröffnung' === $single['title'] && 'Eröffnung' === $single['session_title'], 'a single session takes its translation for both titles' );
$check( 'Vormittag' === $own['title'] && 'Wiederholung' === $own['session_title'], 'an occurrence takes its own translation and its session\'s' );
$check( 'Wiederholung' === $inherited['title'] && 'Wiederholung' === $inherited['session_title'], 'an occurrence without a title of its own takes its session\'s translation' );
$check( 'Untranslated' === $missing['title'] && 'Untranslated' === $missing['session_title'], 'other languages, unpublished rows and course rows are ignored' );

$untitled = (object) [
    'upcoming_occurrences' => [ $entry( 102, 1022, 'Evening slot', 'Repeated' ) ],
    '_iarf_occurrence_localizations' => [ $translation( 102, 'Wiederholung' ) ],
];
$localize->invoke( $service, $untitled, 'de' );
$check( 'Evening slot' === $untitled->upcoming_occurrences[0]['title'] && 'Wiederholung' === $untitled->upcoming_occurrences[0]['session_title'], 'an occurrence with its own untranslated title keeps it' );

$none = (object) [ 'upcoming_occurrences' => [ $entry( 101, 0, 'Opening', 'Opening' ) ] ];
$localize->invoke( $service, $none, 'de' );
$check( 'Opening' === $none->upcoming_occurrences[0]['title'], 'without published translations nothing changes' );

echo "Catalogue occurrence titles test passed ({$assertions} assertions).\n";
