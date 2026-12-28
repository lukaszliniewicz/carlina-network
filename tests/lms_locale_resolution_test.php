<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class IARF_Locale_Resolution_Test_DB {
    public string $prefix = 'wp_';
    public ?string $default_language = '';
    public array $queries = [];

    public function get_var( string $query ) {
        $expected = "SELECT language_code FROM {$this->prefix}iarf_content_languages WHERE enabled = 1 AND is_default = 1 ORDER BY sort_order ASC, language_code ASC LIMIT 1";
        if ( $query !== $expected ) throw new RuntimeException( 'Unexpected locale lookup query.' );
        $this->queries[] = $query;
        return $this->default_language;
    }
}

function assert_lms_locale( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS locale resolution test failed: {$message}\n" );
        exit( 1 );
    }
}

$GLOBALS['wpdb'] = new IARF_Locale_Resolution_Test_DB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

foreach ( [
    [ '', 'und' ], [ ' English ', 'en' ], [ 'du', 'nl' ], [ 'GE', 'de' ],
    [ 'Hungarian', 'hu' ], [ ' ZH_hANT_tw ', 'zh-Hant-TW' ],
    [ 'es_419', 'es-419' ], [ 'de-DE-u-co-phonebk', 'de-DE-u-CO-phonebk' ],
    [ 'e', '' ], [ 'en--GB', '' ], [ 'en-a1234567-b1234567-c1234567-d1234567', '' ],
] as [ $input, $expected ] ) {
    assert_lms_locale( $expected === IARF_LMS_Localization_Service::normalize_language( $input ), 'legacy/tag normalization changed for ' . $input );
}
assert_lms_locale( [] === $GLOBALS['wpdb']->queries, 'pure normalization performed a database read' );

assert_lms_locale(
    IARF_LMS_Localization_Service::language_fallback_chain( 'zh-Hant-TW' ) === [ 'zh-Hant-TW', 'zh-Hant', 'zh' ],
    'script/region lookup does not retain the intermediate script candidate'
);
assert_lms_locale( [] === IARF_LMS_Localization_Service::language_fallback_chain( '' ), 'an absent lookup value became und' );
assert_lms_locale(
    IARF_LMS_Localization_Service::language_fallback_chain( 'de-DE-x-goethe' ) === [ 'de-DE-x-goethe', 'de-DE', 'de' ],
    'extension truncation leaves a dangling singleton'
);

$available = static function ( array $codes ): array {
    return array_map( static fn( string $code ): array => [ 'language' => $code ], $codes );
};

$GLOBALS['wpdb']->default_language = 'pl';
$service = new IARF_LMS_Localization_Service();
$selection = $service->resolve_language_selection( '', 'en', $available( [ 'en', 'pl' ] ) );
assert_lms_locale( 'pl' === $selection['requested_language'], 'an absent public request did not use the registry default' );
assert_lms_locale( 'pl' === $selection['resolved_language'] && false === $selection['fallback_used'], 'a usable registry default was reported as a fallback' );

$selection = $service->resolve_language_selection( '', 'en', $available( [ 'en', 'pl' ] ), false );
assert_lms_locale( 'en' === $selection['requested_language'] && 'en' === $selection['resolved_language'], 'a working/editor read did not default to canonical source' );
assert_lms_locale( false === $selection['fallback_used'], 'an absent working/editor request reported a false fallback' );

$selection = $service->resolve_language_selection( 'zh-Hant-TW', 'en', $available( [ 'en', 'zh-Hant' ] ) );
assert_lms_locale( 'zh-Hant-TW' === $selection['requested_language'], 'the canonical requested tag was not preserved' );
assert_lms_locale( 'zh-Hant' === $selection['resolved_language'], 'BCP 47 lookup did not resolve to the nearest available tag' );
assert_lms_locale( false === $selection['fallback_used'], 'a less specific tag of the requested language was reported as a fallback' );

// A signed-in member's interface locale (get_user_locale(), en_US unless set)
// reaches a public course read as en-US. English shown for English requested
// is not a fallback, whichever side carries the region.
$selection = $service->resolve_language_selection( 'en-US', 'en', $available( [ 'en', 'de', 'nl', 'ja', 'hu' ] ), true, false );
assert_lms_locale( 'en-US' === $selection['requested_language'] && 'en' === $selection['resolved_language'], 'an en-US member read did not resolve to the English source' );
assert_lms_locale( false === $selection['fallback_used'], 'an en-US member read of an English course was reported as a fallback' );
$selection = $service->resolve_language_selection( 'de-DE', 'en', $available( [ 'en', 'de' ] ), true, false );
assert_lms_locale( 'de' === $selection['resolved_language'] && false === $selection['fallback_used'], 'a de-DE read of the German translation was reported as a fallback' );
$selection = $service->resolve_language_selection( 'en', 'en-GB', $available( [ 'de' ] ), true, false );
assert_lms_locale( 'en-GB' === $selection['resolved_language'] && false === $selection['fallback_used'], 'an en read of an en-GB source was reported as a fallback' );

// A different language is still a fallback, also when the region matches.
$selection = $service->resolve_language_selection( 'fr-CA', 'en-CA', $available( [ 'de' ] ), true, false );
assert_lms_locale( 'en-CA' === $selection['resolved_language'] && true === $selection['fallback_used'], 'a French request shown in English was not reported as a fallback' );
$selection = $service->resolve_language_selection( 'de-DE', 'en', $available( [ 'en', 'nl' ] ), true, false );
assert_lms_locale( 'en' === $selection['resolved_language'] && true === $selection['fallback_used'], 'a German request shown in English was not reported as a fallback' );

$selection = $service->resolve_language_selection( 'fr-FR', 'en', $available( [ 'en', 'pl' ] ), true, true );
assert_lms_locale( 'fr-FR' === $selection['requested_language'], 'the automatic browser request was hidden by site fallback' );
assert_lms_locale( 'pl' === $selection['resolved_language'] && true === $selection['fallback_used'], 'browser fallback did not try registry default before source' );

$selection = $service->resolve_language_selection( 'fr-FR', 'en', $available( [ 'en', 'pl' ] ), true, false );
assert_lms_locale( 'en' === $selection['resolved_language'], 'an explicit/saved unavailable choice improperly used site fallback' );
assert_lms_locale( 1 === count( $GLOBALS['wpdb']->queries ), 'one service did not share its default lookup across selection calls' );

$GLOBALS['wpdb']->default_language = '';
$service_without_default = new IARF_LMS_Localization_Service();
$selection = $service_without_default->resolve_language_selection( null, 'en', $available( [ 'en' ] ) );
assert_lms_locale( 'en' === $selection['requested_language'], 'an absent request became und when no registry default exists' );
assert_lms_locale( 'en' === $selection['resolved_language'] && false === $selection['fallback_used'], 'source fallback contract is not truthful' );

foreach ( [ null, 'und', '!invalid' ] as $missing_default ) {
    $db = new IARF_Locale_Resolution_Test_DB();
    $GLOBALS['wpdb'] = $db;
    $db->default_language = $missing_default;
    $cached = new IARF_LMS_Localization_Service();
    assert_lms_locale( [] === $db->queries, 'constructing a service performed registry SQL' );
    assert_lms_locale( '' === $cached->get_default_language() && '' === $cached->get_default_language(), 'missing or invalid defaults did not resolve to an empty cached result' );
    assert_lms_locale( 1 === count( $db->queries ), 'an empty default was queried more than once per service' );
    $db->default_language = 'pl';
    assert_lms_locale( '' === $cached->get_default_language(), 'a warmed empty snapshot changed within its service lifetime' );
    $fresh = new IARF_LMS_Localization_Service();
    assert_lms_locale( 'pl' === $fresh->get_default_language() && 2 === count( $db->queries ), 'a fresh service did not perform a fresh default lookup' );
}

$db = new IARF_Locale_Resolution_Test_DB();
$GLOBALS['wpdb'] = $db;
$editor = new IARF_LMS_Localization_Service();
$selection = $editor->resolve_language_selection( null, 'en', $available( [ 'en', 'pl' ] ), false );
assert_lms_locale( 'en' === $selection['resolved_language'] && [] === $db->queries, 'editor source selection unnecessarily loaded a registry default' );
$selection = $editor->resolve_language_selection( 'fr-FR', 'en', $available( [ 'en', 'pl' ] ), true, false );
assert_lms_locale( 'en' === $selection['resolved_language'] && [] === $db->queries, 'an explicit unavailable choice queried a disallowed default fallback' );
$selection = $editor->resolve_language_selection( 'zh-Hant-TW', 'en', [ (object) [ 'language_code' => 'zh-Hant' ] ], false );
assert_lms_locale( 'zh-Hant' === $selection['resolved_language'] && [] === $db->queries, 'object registry rows lost script fallback or caused an unnecessary read' );

$db = new IARF_Locale_Resolution_Test_DB();
$GLOBALS['wpdb'] = $db;
$original = new IARF_LMS_Localization_Service();
$original->resolve_language_selection( 'en', 'en', [], false );
$uncached_clone = clone $original;
$db->default_language = 'pl';
assert_lms_locale( 'pl' === $original->get_default_language(), 'the original service did not load its first default' );
$db->default_language = 'de';
assert_lms_locale( 'de' === $uncached_clone->get_default_language() && 2 === count( $db->queries ), 'an uncached clone shared another service instance\'s later default snapshot' );
$cached_clone = clone $original;
assert_lms_locale( 'pl' === $cached_clone->get_default_language() && 2 === count( $db->queries ), 'a warmed clone failed to retain its copied default snapshot' );

echo "LMS locale resolution test passed.\n";
