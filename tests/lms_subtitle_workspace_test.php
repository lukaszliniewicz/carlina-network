<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function get_current_user_id() { return 0; }

class IARF_LMS_Localization_Service {
    public static function normalize_language( $value ) { return strtolower( trim( (string) $value ) ); }
}

class IARF_LMS_Access_Policy {
    public static $manager = true;
    public static function can_manage_course_id( $course_id, $user_id ) { unset( $course_id, $user_id ); return self::$manager; }
}

class IARF_LMS_Source_Subtitle_Revision_Service {
    public function settle_interrupted_replacements( $course_id ) {
        unset( $course_id );
        return true;
    }
    public static $revoked = false;
    public function authorization_for_actor( $course_id, $target_language, $actor_user_id ) {
        unset( $course_id, $target_language );
        if ( self::$revoked ) return new WP_Error( 'source_subtitle_grant_required', 'grant revoked', [ 'status' => 403 ] );
        return 44 === (int) $actor_user_id
            ? [ 'manager' => false, 'grant_id' => 7, 'invite_id' => 8 ]
            : new WP_Error( 'source_subtitle_grant_required', 'grant required', [ 'status' => 403 ] );
    }
}

final class Free_Library_Local_Storage {
    public static $path = '';
    public static $paths = [];
    public function get_path( $reference ) { return self::$paths[ $reference ] ?? self::$path; }
}

final class LMS_Subtitle_Workspace_Test_DB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $draft = null;
    public $source_hash = '';
    public $writes = [];
    public $insert_id = 0;
    public $last_prepared_args = [];
    public $pandrator_rows = [];
    public $target_hash = '';

    public function prepare( $query, ...$args ) {
        // WordPress accepts either variadic replacements or one replacement array.
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $this->last_prepared_args = $args;
        foreach ( $args as $arg ) {
            $replacement = is_int( $arg ) || is_float( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
            $query = preg_replace( '/%[dsf]/', $replacement, $query, 1 );
        }
        return $query;
    }
    public function query( $query ) {
        $this->writes[] = $query;
        if ( 0 === stripos( trim( $query ), 'UPDATE wp_iarf_lms_subtitle_drafts' ) ) {
            $args = $this->last_prepared_args;
            $this->draft['source_hash'] = (string) ( $args[0] ?? $this->draft['source_hash'] );
            $this->draft['cues_json'] = (string) ( $args[1] ?? $this->draft['cues_json'] );
            $this->draft['revision'] = (int) ( $args[2] ?? $this->draft['revision'] );
        }
        return 1;
    }
    public function get_row( $query, $output = ARRAY_A ) {
        unset( $output );
        if ( false !== strpos( $query, 'iarf_lms_media_tracks' ) ) {
            if ( false !== strpos( $query, 'entity_id=1' ) && false !== strpos( $query, 't.language_code=(SELECT source_language' ) ) {
                return [ 'track_id' => 21, 'source_id' => 31, 'library_version_id' => 41, 'source_hash' => $this->source_hash, 'source_value' => 'protected://source.vtt', 'source_type' => 'local_file', 'language_code' => 'en', 'version_timeline_group' => 'original' ];
            }
            if ( '' !== $this->target_hash && false !== strpos( $query, "t.language_code='fr'" ) ) {
                return [ 'track_id' => 22, 'track_readiness_status' => 'ready', 'source_id' => 32, 'library_version_id' => 42, 'source_hash' => $this->target_hash, 'source_value' => 'protected://target.vtt', 'source_type' => 'local_file', 'source_metadata' => '' ];
            }
            return null;
        }
        if ( false !== strpos( $query, 'iarf_lms_courses' ) ) {
            return false !== strpos( $query, 'id=1' ) ? [ 'id' => 1, 'source_language' => 'en', 'content_revision' => 3 ] : null;
        }
        if ( false !== strpos( $query, 'iarf_lms_subtitle_drafts' ) ) return $this->draft;
        return null;
    }
    public function get_var( $query ) { return false !== strpos( $query, 'SELECT source_language' ) ? 'en' : 0; }
    public function get_results( $query, $output = null ) {
        unset( $output );
        if ( false !== strpos( $query, 'iarf_lms_pandrator_bindings' ) ) return $this->pandrator_rows;
        return [];
    }
    public function insert( $table, $data ) {
        if ( 'wp_iarf_lms_subtitle_drafts' !== $table ) return false;
        $this->insert_id = 1;
        $this->draft = $data + [ 'id' => 1 ];
        return 1;
    }
}

function lms_subtitle_workspace_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Subtitle workspace test failed: {$message}\n" ); exit( 1 ); }
}

$fixture = tempnam( sys_get_temp_dir(), 'iarf-subtitle-' );
$valid_vtt = "WEBVTT\n\nNOTE source metadata\n\ncue-1\n00:00:01.000 --> 00:00:02.500 align:start\nHello\nworld\n\n00:00:03.000 --> 00:00:04.000\nSecond\n";
file_put_contents( $fixture, $valid_vtt );
Free_Library_Local_Storage::$path = $fixture;

if ( ! function_exists( 'add_filter' ) ) {
    function add_filter( string $hook, callable $callback ): bool { $GLOBALS['subtitle_filters'][ $hook ][] = $callback; return true; }
}
if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( string $hook, $value, ...$args ) {
        foreach ( $GLOBALS['subtitle_filters'][ $hook ] ?? [] as $callback ) { $value = $callback( $value, ...$args ); }
        return $value;
    }
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/site-links.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-subtitle-workspace-service.php';
$service = new IARF_LMS_Subtitle_Workspace_Service();
$parsed = $service->parse_subtitle_contents( $valid_vtt );
lms_subtitle_workspace_assert( is_array( $parsed ) && 2 === count( $parsed ), 'WEBVTT cues and NOTE blocks should round-trip' );
lms_subtitle_workspace_assert( 1000 === $parsed[0]['start_ms'] && 2500 === $parsed[0]['end_ms'] && "Hello\nworld" === $parsed[0]['text'], 'cue timing and multiline text were not parsed deterministically' );
lms_subtitle_workspace_assert( 'align:start' === $parsed[0]['settings'] && 'cue-1' === $parsed[0]['identifier'], 'identifier/settings were not retained' );
$rendered = $service->render_vtt( [ [ 'start' => 1, 'end' => 2.5, 'text' => "Hello\nworld", 'settings' => 'align:start', 'identifier' => 'cue-1' ], [ 'start' => 3, 'end' => 4, 'text' => 'Second' ] ] );
lms_subtitle_workspace_assert( is_string( $rendered ) && str_starts_with( $rendered, "WEBVTT\n\n" ), 'saved subtitle cues should render as WebVTT for canonical apply' );
$rendered_roundtrip = $service->parse_subtitle_contents( $rendered );
lms_subtitle_workspace_assert( is_array( $rendered_roundtrip ) && 'cue-1' === $rendered_roundtrip[0]['identifier'] && 'align:start' === $rendered_roundtrip[0]['settings'] && "Hello\nworld" === $rendered_roundtrip[0]['text'], 'rendered workspace VTT must preserve timing metadata and cue text' );
$parsed_rendered = $service->render_vtt( $parsed );
lms_subtitle_workspace_assert( is_string( $parsed_rendered ) && is_array( $service->parse_subtitle_contents( $parsed_rendered ) ), 'parsed millisecond cues should render directly for JSON subtitle bootstrap import' );
$srt = $service->parse_subtitle_contents( "1\n00:00:00,000 --> 00:00:01,000\nSRT\n" );
lms_subtitle_workspace_assert( is_array( $srt ) && 0 === $srt[0]['start_ms'], 'SRT comma timing should be accepted' );
$crlf = $service->parse_subtitle_contents( "WEBVTT\r\n\r\n00:00:01.000 --> 00:00:02.000\r\nLine one\r\nLine two\r\n" );
lms_subtitle_workspace_assert( is_array( $crlf ) && "Line one\nLine two" === $crlf[0]['text'], 'CRLF cue text should normalize to LF' );
lms_subtitle_workspace_assert( is_wp_error( $service->parse_subtitle_contents( "WEBVTT\r\n\r\n00:00:01.000 --> 00:00:02.000\r\nLine one\r\r\nLine two\r\n" ) ), 'CRCR blank lines inside cue text must be rejected' );
foreach ( [
    "WEBVTT\n\n00:00:02.000 --> 00:00:01.000\nBad\n",
    "WEBVTT\n\n00:00:02.000 --> 00:00:03.000\nGood\n\n00:00:01.000 --> 00:00:02.000\nOut of order\n",
    "WEBVTT\n\nSTYLE\n::cue { color: red }\n",
    "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\ncontains --> delimiter\n",
] as $malformed ) lms_subtitle_workspace_assert( is_wp_error( $service->parse_subtitle_contents( $malformed ) ), 'malformed or unsupported subtitle input was accepted' );
$caption_lines = $service->parse_subtitle_contents( "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nRegion by region, we met.\nStyle matters less than substance.\n" );
lms_subtitle_workspace_assert( is_array( $caption_lines ) && "Region by region, we met.\nStyle matters less than substance." === $caption_lines[0]['text'], 'caption lines beginning with Region or Style were refused as block headers' );
$caption_srt = $service->parse_subtitle_contents( "1\n00:00:00,000 --> 00:00:01,000\nRegion by region, we met.\n" );
lms_subtitle_workspace_assert( is_array( $caption_srt ) && 'Region by region, we met.' === $caption_srt[0]['text'], 'an SRT caption beginning with Region was refused' );

$db = new LMS_Subtitle_Workspace_Test_DB();
$db->source_hash = hash( 'sha256', $valid_vtt );
$GLOBALS['wpdb'] = $db;
IARF_LMS_Access_Policy::$manager = false;
lms_subtitle_workspace_assert( 'login_required' === $service->get_workspace( 1, 'course', 1, 'fr' )->get_error_code(), 'anonymous subtitle reads must be denied' );
lms_subtitle_workspace_assert( 'translation_language_not_enabled' === $service->get_workspace( 1, 'course', 1, 'fr', 'original', '', 55 )->get_error_code(), 'wrong-language reads must be denied' );
lms_subtitle_workspace_assert( true === ( $service->get_workspace( 1, 'course', 1, 'en', 'original', 'es', 44 )['can_save'] ?? false ), 'source subtitle grant should permit source drafts' );
lms_subtitle_workspace_assert( 'source_subtitle_grant_required' === $service->get_workspace( 1, 'course', 1, 'en', 'original', 'es', 45 )->get_error_code(), 'source subtitle capability must remain grant-scoped' );
IARF_LMS_Source_Subtitle_Revision_Service::$revoked = true;
lms_subtitle_workspace_assert( 'source_subtitle_grant_required' === $service->get_workspace( 1, 'course', 1, 'en', 'original', 'es', 44 )->get_error_code(), 'revoked source subtitle grants must deny source drafts' );
IARF_LMS_Source_Subtitle_Revision_Service::$revoked = false;

IARF_LMS_Access_Policy::$manager = true;
$source_hash = $db->source_hash;
$draft_cues = [ [ 'start' => 1, 'end' => 2.5, 'text' => 'Translated' ], [ 'start' => 3, 'end' => 4, 'text' => '' ] ];
$saved = $service->save_workspace( 1, 'course', 1, 'fr', 'original', '', 0, $source_hash, $draft_cues, 9 );
lms_subtitle_workspace_assert( is_array( $saved ) && 1 === $saved['draft_revision'], 'first draft save should create revision one' );
lms_subtitle_workspace_assert( false === (bool) preg_grep( '/UPDATE .*courses|UPDATE .*media_/', $db->writes ), 'draft save must not mutate media or publication state' );
$reloaded = $service->get_workspace( 1, 'course', 1, 'fr', 'original', '', 9 );
lms_subtitle_workspace_assert( 'Translated' === $reloaded['draft_cues'][0]['text'] && 1 === $reloaded['draft_revision'], 'persisted drafts should reload with their revision' );
$conflict = $service->save_workspace( 1, 'course', 1, 'fr', 'original', '', 0, $source_hash, $draft_cues, 10 );
lms_subtitle_workspace_assert( 'subtitle_draft_revision_conflict' === $conflict->get_error_code(), 'stale optimistic draft writers must not overwrite' );

$changed_vtt = "WEBVTT\n\n00:00:01.000 --> 00:00:02.500\nChanged\n\n00:00:03.000 --> 00:00:04.000\nSecond\n";
file_put_contents( $fixture, $changed_vtt );
$db->source_hash = hash( 'sha256', $changed_vtt );
$stale = $service->get_workspace( 1, 'course', 1, 'fr', 'original', '', 9 );
lms_subtitle_workspace_assert( true === $stale['is_stale'] && 'Translated' === $stale['draft_cues'][0]['text'], 'stale drafts should retain old cues without silent rebase' );
$source_conflict = $service->save_workspace( 1, 'course', 1, 'fr', 'original', '', 1, $source_hash, $draft_cues, 9 );
lms_subtitle_workspace_assert( 'subtitle_draft_source_conflict' === $source_conflict->get_error_code(), 'saving against an old source hash must conflict' );
lms_subtitle_workspace_assert( 'subtitle_entity_not_found' === $service->get_workspace( 1, 'syllabus', 99, 'fr', 'original', '', 9 )->get_error_code(), 'cross-course or wrong-entity source identity must be rejected' );

$db->draft = null;
$draft_cues[0]['text'] = "Line one\r\nLine two";
$normalized_save = $service->save_workspace( 1, 'course', 1, 'fr', 'original', '', 0, $db->source_hash, $draft_cues, 9 );
lms_subtitle_workspace_assert( is_array( $normalized_save ) && "Line one\nLine two" === $normalized_save['draft_cues'][0]['text'], 'submitted JSON cue text must normalize CRLF before persistence' );
$draft_cues[0]['text'] = "Line one\r\rLine two";
$invalid_save = $service->save_workspace( 1, 'course', 1, 'fr', 'original', '', 1, $db->source_hash, $draft_cues, 9 );
lms_subtitle_workspace_assert( is_wp_error( $invalid_save ) && 'subtitle_draft_cue_invalid' === $invalid_save->get_error_code(), 'submitted CRCR must not bypass blank cue delimiter validation' );
lms_subtitle_workspace_assert( 1 === $db->draft['revision'], 'rejected cue text must leave the saved revision intact' );

/* TR-63a3: a bound target track reads read-only and refuses saves until unbound. */
$db->pandrator_rows = [ [ 'source_track_id' => 77, 'branch_id' => str_repeat( 'b', 36 ), 'language_code' => 'fr' ] ];
$bound_read = $service->get_workspace( 1, 'course', 1, 'fr', 'original', '', 9 );
lms_subtitle_workspace_assert( 'subtitle.77' === ( $bound_read['pandrator_bound']['ref'] ?? null ), 'a bound workspace read carries the review item ref' );
lms_subtitle_workspace_assert( '' === ( $bound_read['pandrator_bound']['review_url'] ?? null ), 'a site with no review desk gives a bound track no review address' );
add_filter( 'iarf_pandrator_review_url', static fn( string $url, string $language, string $ref ): string => '/translations/' . rawurlencode( $language ) . '/network/' . rawurlencode( $ref ) . '/' );
$bound_read = $service->get_workspace( 1, 'course', 1, 'fr', 'original', '', 9 );
lms_subtitle_workspace_assert( '/translations/fr/network/subtitle.77/' === ( $bound_read['pandrator_bound']['review_url'] ?? null ), 'the review address is built from the language and the review item ref' );
lms_subtitle_workspace_assert( false === $bound_read['can_save'] && false === $bound_read['can_apply'], 'a bound track cannot be saved or applied from the workspace' );
$bound_save = $service->save_workspace( 1, 'course', 1, 'fr', 'original', '', 1, $db->source_hash, $draft_cues, 9 );
lms_subtitle_workspace_assert( is_wp_error( $bound_save ) && 'pandrator_bound_track' === $bound_save->get_error_code() && 409 === ( $bound_save->get_error_data()['status'] ?? null ) && 'subtitle.77' === ( $bound_save->get_error_data()['ref'] ?? null ), 'a bound track save is refused as pandrator_bound_track' );
lms_subtitle_workspace_assert( 1 === $db->draft['revision'], 'a refused bound save writes nothing' );
/* The bound comparison is the full normalised tag, not the primary subtag. */
$db->pandrator_rows = [ [ 'source_track_id' => 78, 'branch_id' => str_repeat( 'c', 36 ), 'language_code' => 'pt-br' ] ];
$sibling_read = $service->get_workspace( 1, 'course', 1, 'pt-pt', 'original', '', 9 );
lms_subtitle_workspace_assert( null === $sibling_read['pandrator_bound'], 'an unbound sibling variant of a bound language stays editable' );
$exact_read = $service->get_workspace( 1, 'course', 1, 'pt-br', 'original', '', 9 );
lms_subtitle_workspace_assert( 'subtitle.78' === ( $exact_read['pandrator_bound']['ref'] ?? null ), 'the exact bound tag reads as bound' );

$db->pandrator_rows = [];
$draft_cues[0]['text'] = 'Again.';
$unbound_read = $service->get_workspace( 1, 'course', 1, 'fr', 'original', '', 9 );
lms_subtitle_workspace_assert( null === $unbound_read['pandrator_bound'] && true === $unbound_read['can_save'] && true === $unbound_read['can_apply'], 'unbinding lifts the read-only state' );
$unbound_save = $service->save_workspace( 1, 'course', 1, 'fr', 'original', '', 1, $db->source_hash, $draft_cues, 9 );
lms_subtitle_workspace_assert( is_array( $unbound_save ) && 2 === $unbound_save['draft_revision'], 'saving works again after unbind' );

/* Apply writes the saved cues as the canonical target file, and the saved draft moves onto that file. */
$target_fixture = tempnam( sys_get_temp_dir(), 'iarf-subtitle-target-' );
Free_Library_Local_Storage::$paths['protected://target.vtt'] = $target_fixture;
file_put_contents( $fixture, $valid_vtt );
$db->source_hash = hash( 'sha256', $valid_vtt );
$db->draft = null;
$db->target_hash = '';
$applied = [ [ 'start' => 1, 'end' => 2.5, 'text' => 'Translated' ], [ 'start' => 3, 'end' => 4, 'text' => 'Second' ] ];
$before_apply = $service->save_workspace( 1, 'course', 1, 'fr', 'original', '', 0, $db->source_hash, $applied, 9 );
lms_subtitle_workspace_assert( is_array( $before_apply ) && 1 === $before_apply['draft_revision'], 'the draft to apply should save first' );
$canonical = $service->render_vtt( $before_apply['draft_cues'] );
file_put_contents( $target_fixture, $canonical );
$db->target_hash = hash( 'sha256', $canonical );
$moved = $service->rebind_draft( 1, 'course', 1, 'fr', 'original', '', 9 );
lms_subtitle_workspace_assert( is_array( $moved ) && 2 === $moved['draft_revision'], 'apply should move the saved draft onto the new file as its next revision' );
$reopened = $service->get_workspace( 1, 'course', 1, 'fr', 'original', '', 9 );
lms_subtitle_workspace_assert( false === $reopened['is_stale'] && $db->target_hash === $reopened['target_hash'] && 'Translated' === $reopened['draft_cues'][0]['text'], 'a draft reopened after apply should be current on the applied file' );
$corrected = $before_apply['draft_cues'];
$corrected[0]['text'] = 'Corrected';
$after_apply = $service->save_workspace( 1, 'course', 1, 'fr', 'original', '', 2, $db->source_hash, $corrected, 9, '', $db->target_hash );
lms_subtitle_workspace_assert( is_array( $after_apply ) && 3 === $after_apply['draft_revision'] && 'Corrected' === $after_apply['draft_cues'][0]['text'], 'a correction saved after apply should be accepted' );
unlink( $target_fixture );

unlink( $fixture );
echo "Subtitle workspace behavior test passed.\n";
