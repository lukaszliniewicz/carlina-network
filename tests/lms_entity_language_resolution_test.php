<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
    function wp_strip_all_tags( $value ): string {
        return strip_tags( (string) $value );
    }
}

function assert_lms_entity_language( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS entity language resolution test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

$service = new IARF_LMS_Localization_Service();
$apply_localization = new ReflectionMethod( IARF_LMS_Localization_Service::class, 'apply_localization' );
$apply_localization->setAccessible( true );

$complete = (object) [
    'title' => 'English title',
    'description' => 'English description',
];
$apply_localization->invoke( $service, $complete, [
    'title' => 'Deutscher Titel',
    'description' => 'Deutsche Beschreibung',
    'status' => 'published',
], 'de', 'en' );
assert_lms_entity_language( 'de' === $complete->requested_language && 'de' === $complete->resolved_language && false === $complete->fallback_used, 'a complete translation did not resolve to the target language' );
assert_lms_entity_language( 'Deutscher Titel' === $complete->title && 'Deutsche Beschreibung' === $complete->description, 'a complete translation did not apply both localized fields' );
assert_lms_entity_language( 'published' === $complete->localization_status, 'a complete translation did not apply localization status' );

$absent = (object) [
    'title' => 'English title',
    'description' => 'English description',
];
$apply_localization->invoke( $service, $absent, null, 'de', 'en' );
assert_lms_entity_language( 'de' === $absent->requested_language && 'en' === $absent->resolved_language && true === $absent->fallback_used, 'an absent translation row did not resolve to source' );
assert_lms_entity_language( 'English title' === $absent->title && 'English description' === $absent->description, 'an absent translation row changed source fields' );
assert_lms_entity_language( ! property_exists( $absent, 'localization_status' ), 'an absent translation row set localization status' );

$incomplete = (object) [
    'title' => 'English title',
    'description' => 'English description',
];
$apply_localization->invoke( $service, $incomplete, [
    'title' => 'Deutscher Titel',
    'description' => '',
    'status' => 'published',
], 'de', 'en' );
assert_lms_entity_language( 'de' === $incomplete->requested_language && 'en' === $incomplete->resolved_language && true === $incomplete->fallback_used, 'an incomplete translation row did not resolve to source' );
assert_lms_entity_language( 'English title' === $incomplete->title && 'English description' === $incomplete->description, 'an incomplete translation row produced mixed-language content' );
assert_lms_entity_language( ! property_exists( $incomplete, 'localization_status' ), 'an incomplete translation row set localization status' );

$legacy = (object) [
    'title' => 'English title',
    'description' => 'English description',
];
$apply_localization->invoke( $service, $legacy, [
    'title' => 'Polski tytuł',
    'description' => 'Polski opis',
    'status' => 'approved',
] );
assert_lms_entity_language( 'Polski tytuł' === $legacy->title && 'Polski opis' === $legacy->description, 'the two-argument course-level behavior stopped applying a provided localization' );
assert_lms_entity_language( 'approved' === $legacy->localization_status, 'the two-argument course-level behavior stopped applying localization status' );

$service_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php' );
assert_lms_entity_language( false !== $service_source, 'the localization service source could not be read for the call-site contract' );
foreach ( [
    '$course->course_materials ?? [] ) as $attachment ) $this->apply_localization( $attachment, $map[\'attachment:\' . (int) $attachment->id] ?? null, $resolved, $source );',
    '$this->apply_localization( $session, $map[\'syllabus:\' . (int) $session->id] ?? null, $resolved, $source, $title_only );',
    '$session->attachments ?? [] ) as $attachment ) $this->apply_localization( $attachment, $map[\'attachment:\' . (int) $attachment->id] ?? null, $resolved, $source );',
    '$this->apply_localization( $occurrence, $map[\'syllabus:\' . (int) $occurrence->id] ?? null, $resolved, $source, $title_only );',
    '$occurrence->attachments ?? [] ) as $attachment ) $this->apply_localization( $attachment, $map[\'attachment:\' . (int) $attachment->id] ?? null, $resolved, $source );',
] as $call_site ) {
    assert_lms_entity_language( false !== strpos( $service_source, $call_site ), 'a nested localization call site does not pass resolved and source languages' );
}

echo "LMS entity language resolution test passed.\n";
