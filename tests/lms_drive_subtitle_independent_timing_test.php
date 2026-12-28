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
function current_time( $type, $gmt = false ) { unset( $type, $gmt ); return gmdate( 'Y-m-d H:i:s' ); }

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
    public function authorization_for_actor( $course_id, $target_language, $actor_user_id ) {
        unset( $course_id, $target_language, $actor_user_id );
        return new WP_Error( 'source_subtitle_grant_required', 'grant required', [ 'status' => 403 ] );
    }
}

/** Library canonical reader stub: verified bytes keyed by source_value. */
final class Free_Library_Media_Service {
    public static $contents = [];
    public function read_canonical_subtitle_contents( $version ) {
        $version = (array) $version;
        $key = (string) ( $version['source_value'] ?? '' );
        if ( ! isset( self::$contents[ $key ] ) ) {
            return new WP_Error( 'subtitle_file_unreadable', 'The canonical subtitle file could not be read.', [ 'status' => 503 ] );
        }
        return self::$contents[ $key ];
    }
}

final class Drive_Subtitle_Timing_Test_DB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $draft = null;
    public $source_hash = '';
    public $target_row = null;
    public $target_binding_hash = '';
    public $target_track_readiness = 'ready';
    public $last_prepared_args = [];

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $this->last_prepared_args = $args;
        foreach ( $args as $arg ) {
            $replacement = is_int( $arg ) || is_float( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
            $query = preg_replace( '/%[dsf]/', $replacement, $query, 1 );
        }
        return $query;
    }
    public function query( $query ) {
        if ( 0 === stripos( trim( (string) $query ), 'UPDATE wp_iarf_lms_subtitle_drafts' ) ) {
            $args = $this->last_prepared_args;
            if ( is_array( $this->draft ) ) {
                $this->draft['source_hash'] = (string) ( $args[0] ?? $this->draft['source_hash'] );
                $this->draft['cues_json'] = (string) ( $args[1] ?? $this->draft['cues_json'] );
                $this->draft['revision'] = (int) ( $args[2] ?? $this->draft['revision'] );
            }
            return 1;
        }
        return 1;
    }
    public function get_row( $query, $output = ARRAY_A ) {
        unset( $output );
        if ( false !== strpos( $query, 'iarf_lms_media_tracks' ) ) {
            if ( false !== strpos( $query, '(SELECT source_language' ) ) {
                return [ 'track_id' => 21, 'source_id' => 31, 'library_version_id' => 41, 'source_hash' => $this->source_hash, 'source_value' => 'src.vtt', 'source_type' => 'local_file', 'source_metadata' => '', 'language_code' => 'en', 'version_timeline_group' => 'original' ];
            }
            if ( 'draft' === $this->target_track_readiness && false !== strpos( $query, "t.readiness_status='ready'" ) ) return null;
            if ( false !== strpos( $query, 't.source_hash=' ) ) {
                // Bound lookup resolves only while the track binding matches.
                if ( null === $this->target_row ) return null;
                return false !== strpos( $query, "t.source_hash='" . $this->target_binding_hash . "'" ) ? $this->target_row : null;
            }
            // Unbound lookup: the stale-binding fallback.
            return $this->target_row;
        }
        if ( false !== strpos( $query, 'iarf_lms_courses' ) ) {
            return [ 'id' => 1, 'source_language' => 'en', 'content_revision' => 3 ];
        }
        if ( false !== strpos( $query, 'iarf_lms_subtitle_drafts' ) ) {
            if ( is_array( $this->draft ) && isset( $this->draft['language_code'] )
                && preg_match( "/language_code='([^']+)'/", $query, $matches )
                && $matches[1] !== (string) $this->draft['language_code'] ) {
                return null;
            }
            return $this->draft;
        }
        return null;
    }
    public function get_var( $query ) { return false !== strpos( $query, 'SELECT source_language' ) ? 'en' : 0; }
    public function insert( $table, $data ) {
        if ( 'wp_iarf_lms_subtitle_drafts' !== $table ) return false;
        $this->draft = $data + [ 'id' => 1 ];
        return 1;
    }
}

function drive_subtitle_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Drive subtitle timing test failed: {$message}\n" ); exit( 1 ); }
}

$en_vtt = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello\n\n00:00:03.000 --> 00:00:04.000\nWorld\n\n00:00:05.000 --> 00:00:06.000\nBye\n";
// Independently segmented German: 4 cues on different timings.
$de_vtt = "WEBVTT\n\n00:00:00.500 --> 00:00:01.500\nHallo\n\n00:00:02.000 --> 00:00:03.000\nWelt\n\n00:00:03.500 --> 00:00:04.500\nExtra\n\n00:00:05.000 --> 00:00:07.000\nTschuess\n";
$source_hash = hash( 'sha256', $en_vtt );
$target_hash_v1 = hash( 'sha256', $de_vtt );

Free_Library_Media_Service::$contents = [ 'src.vtt' => $en_vtt, 'tgt.vtt' => $de_vtt ];

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-subtitle-workspace-service.php';
$service = new IARF_LMS_Subtitle_Workspace_Service();

$db = new Drive_Subtitle_Timing_Test_DB();
$db->source_hash = $source_hash;
$db->target_binding_hash = $source_hash;
$db->target_row = [ 'track_id' => 22, 'source_id' => 32, 'library_version_id' => 42, 'source_hash' => $target_hash_v1, 'source_value' => 'tgt.vtt', 'source_type' => 'local_file', 'source_metadata' => '', 'language_code' => 'de', 'timeline_group' => 'original', 'version_role' => 'subtitle', 'readiness_status' => 'ready', 'provider_managed' => 1, 'playback_compatible' => 1 ];
$GLOBALS['wpdb'] = $db;
IARF_LMS_Access_Policy::$manager = true;

// 1. Independent target timing is preserved, never blanked.
$workspace = $service->get_workspace( 1, 'course', 1, 'de', 'original', '', 9 );
drive_subtitle_assert( $workspace['source_cue_count'] === count( $workspace['source_cues'] ) && $workspace['target_cue_count'] === count( $workspace['target_cues'] ) && $workspace['draft_cue_count'] === count( $workspace['draft_cues'] ), 'Cue-count metadata must report full canonical/draft arrays without requiring MCP text transport.' );
drive_subtitle_assert( is_array( $workspace ), 'target workspace should load' );
drive_subtitle_assert( 'independent' === ( $workspace['timing_mode'] ?? '' ), 'DE/EN timing must report independent mode' );
drive_subtitle_assert( 'current' === ( $workspace['target_binding'] ?? '' ), 'bound target must report a current binding' );
drive_subtitle_assert( is_array( $workspace['target_cues'] ?? null ) && 4 === count( $workspace['target_cues'] ), 'canonical target cues must be preserved with 4 cues' );
drive_subtitle_assert( $target_hash_v1 === ( $workspace['target_hash'] ?? '' ), 'target hash must match the canonical target bytes' );
drive_subtitle_assert( 4 === count( $workspace['draft_cues'] ?? [] ) && 'Hallo' === ( $workspace['draft_cues'][0]['text'] ?? null ), 'draft must seed from the independent target cues' );
drive_subtitle_assert( 'target' === ( $workspace['draft_basis'] ?? '' ), 'draft basis must be target' );
drive_subtitle_assert( false === (bool) ( $workspace['is_stale'] ?? true ), 'fresh workspace must not be stale' );

$target_basis_cues = array_map( static function( $cue ) {
    return [ 'start' => $cue['start'], 'end' => $cue['end'], 'text' => $cue['text'] . '!' ];
}, $workspace['target_cues'] );

// 2. Source-count cues on a target basis are rejected as a timing conflict.
$rejected = $service->save_workspace( 1, 'course', 1, 'de', 'original', '', 0, $source_hash, [
    [ 'start' => 1, 'end' => 2, 'text' => 'a' ], [ 'start' => 3, 'end' => 4, 'text' => 'b' ], [ 'start' => 5, 'end' => 6, 'text' => 'c' ],
], 9, '', $target_hash_v1 );
drive_subtitle_assert( is_wp_error( $rejected ) && 'subtitle_draft_timing_conflict' === $rejected->get_error_code(), 'source-count cues must conflict on a target basis' );

// 3. Target-basis saves require the exact canonical target hash.
$missing_guard = $service->save_workspace( 1, 'course', 1, 'de', 'original', '', 0, $source_hash, $target_basis_cues, 9 );
drive_subtitle_assert( is_wp_error( $missing_guard ) && 'subtitle_draft_target_hash_required' === $missing_guard->get_error_code(), 'absent target guard must be rejected on target basis' );
$wrong_guard = $service->save_workspace( 1, 'course', 1, 'de', 'original', '', 0, $source_hash, $target_basis_cues, 9, '', str_repeat( 'a', 64 ) );
drive_subtitle_assert( is_wp_error( $wrong_guard ) && 'subtitle_draft_target_conflict' === $wrong_guard->get_error_code(), 'wrong target guard must conflict' );

// 4. Correct guards persist a versioned envelope bound to the target.
$saved = $service->save_workspace( 1, 'course', 1, 'de', 'original', '', 0, $source_hash, $target_basis_cues, 9, '', $target_hash_v1 );
drive_subtitle_assert( is_array( $saved ) && 1 === ( $saved['draft_revision'] ?? 0 ), 'guarded target save should create revision one' );
drive_subtitle_assert( $target_hash_v1 === ( $saved['draft_target_hash'] ?? '' ), 'response must persist the draft target binding' );
drive_subtitle_assert( false !== strpos( (string) ( $db->draft['cues_json'] ?? '' ), '"basis":"target"' ), 'draft row must use the versioned target-basis envelope' );

// 5. A text-only canonical target replacement marks the draft stale and conflicts.
$de_vtt_v2 = str_replace( "Hallo\n", "Hallo!\n", $de_vtt );
$target_hash_v2 = hash( 'sha256', $de_vtt_v2 );
drive_subtitle_assert( $target_hash_v2 !== $target_hash_v1, 'text-only replacement must change the canonical target hash' );
Free_Library_Media_Service::$contents['tgt.vtt'] = $de_vtt_v2;
$db->target_row['source_hash'] = $target_hash_v2;
$stale = $service->get_workspace( 1, 'course', 1, 'de', 'original', '', 9 );
drive_subtitle_assert( true === ( $stale['is_stale'] ?? false ), 'replaced target must mark the draft stale' );
$replay = $service->save_workspace( 1, 'course', 1, 'de', 'original', '', 1, $source_hash, $target_basis_cues, 9, '', $target_hash_v1 );
drive_subtitle_assert( is_wp_error( $replay ) && 'subtitle_draft_target_conflict' === $replay->get_error_code(), 'stale target guard must not overwrite the new target' );
drive_subtitle_assert( 1 === (int) ( $db->draft['revision'] ?? 0 ), 'rejected target save must leave the revision intact' );

// 6. Source mode keeps working without any target guard.
$source_workspace = $service->get_workspace( 1, 'course', 1, 'en', 'original', 'de', 9 );
drive_subtitle_assert( is_array( $source_workspace ) && 3 === count( $source_workspace['draft_cues'] ?? [] ), 'source workspace must keep source timing' );
$source_save = $service->save_workspace( 1, 'course', 1, 'en', 'original', 'de', 0, $source_hash, [
    [ 'start' => 1, 'end' => 2, 'text' => 'Hello!' ], [ 'start' => 3, 'end' => 4, 'text' => 'World!' ], [ 'start' => 5, 'end' => 6, 'text' => 'Bye!' ],
], 9 );
drive_subtitle_assert( is_array( $source_save ) && 1 === ( $source_save['draft_revision'] ?? 0 ), 'source correction must not require a target guard' );

// 7. Legacy bare-array drafts stay readable; the timing hash stays timing-only.
drive_subtitle_assert( $service->timing_hash( [ [ 'start_ms' => 1000, 'end_ms' => 2000, 'text' => 'x' ] ] ) === $service->timing_hash( [ [ 'start' => 1, 'end' => 2, 'text' => 'y' ] ] ), 'timing hash must ignore cue text' );
$db->draft = [
    'id' => 7, 'source_hash' => $source_hash, 'revision' => 5,
    'cues_json' => wp_json_encode( [ [ 'start_ms' => 1000, 'end_ms' => 2000, 'text' => 'Legacy', 'settings' => '', 'identifier' => '' ] ] ),
];
$db->target_row = null;
Free_Library_Media_Service::$contents['src.vtt'] = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello\n";
$db->source_hash = hash( 'sha256', Free_Library_Media_Service::$contents['src.vtt'] );
$legacy = $service->get_workspace( 1, 'course', 1, 'de', 'original', '', 9 );
drive_subtitle_assert( is_array( $legacy ) && 'Legacy' === ( $legacy['draft_cues'][0]['text'] ?? null ) && 5 === ( $legacy['draft_revision'] ?? 0 ), 'legacy v1 drafts must reload unchanged' );
drive_subtitle_assert( 'none' === ( $legacy['timing_mode'] ?? '' ) && array_key_exists( 'target_cues', $legacy ) && null === $legacy['target_cues'], 'missing target must report mode none with null cues' );

// 8. An unreadable target fails closed instead of presenting blank translation.
$db->draft = null;
$db->source_hash = $source_hash;
$db->target_binding_hash = $source_hash;
$db->target_row = [ 'track_id' => 22, 'source_id' => 32, 'library_version_id' => 42, 'source_hash' => $target_hash_v1, 'source_value' => 'tgt.vtt', 'source_type' => 'local_file', 'source_metadata' => '', 'language_code' => 'de', 'timeline_group' => 'original', 'version_role' => 'subtitle', 'readiness_status' => 'ready', 'provider_managed' => 1, 'playback_compatible' => 1 ];
Free_Library_Media_Service::$contents = [ 'src.vtt' => $en_vtt ];
$unreadable = $service->get_workspace( 1, 'course', 1, 'de', 'original', '', 9 );
drive_subtitle_assert( is_wp_error( $unreadable ) && 'subtitle_file_unreadable' === $unreadable->get_error_code(), 'unreadable target must return its error, never a blank draft' );

// 9. A source edit hides the binding but preserves the readable stale target.
Free_Library_Media_Service::$contents = [ 'src.vtt' => $en_vtt, 'tgt.vtt' => $de_vtt ];
$db->source_hash = $source_hash;
$db->target_binding_hash = $source_hash;
$db->draft = null;
$pre_edit = $service->save_workspace( 1, 'course', 1, 'de', 'original', '', 0, $source_hash, $target_basis_cues, 9, '', $target_hash_v1 );
drive_subtitle_assert( is_array( $pre_edit ) && 1 === ( $pre_edit['draft_revision'] ?? 0 ), 'pre-edit draft must save' );
$en_vtt_v2 = str_replace( "Hello\n", "Hello!\n", $en_vtt );
$source_hash_v2 = hash( 'sha256', $en_vtt_v2 );
Free_Library_Media_Service::$contents['src.vtt'] = $en_vtt_v2;
$db->source_hash = $source_hash_v2;
$db->target_binding_hash = $source_hash; // track still bound to the previous source revision
$db->target_track_readiness = 'draft'; // source replacement invalidated its public eligibility
$db->target_row['track_readiness_status'] = 'draft';
$rebased = $service->get_workspace( 1, 'course', 1, 'de', 'original', '', 9 );
drive_subtitle_assert( is_array( $rebased ), 'stale-binding workspace should load' );
drive_subtitle_assert( 'stale' === ( $rebased['target_binding'] ?? '' ), 'hidden binding must report stale, not none' );
drive_subtitle_assert( 'draft' === ( $rebased['target_readiness_status'] ?? '' ) && 22 === ( $rebased['target_track_id'] ?? 0 ) && 42 === ( $rebased['target_library_version_id'] ?? 0 ), 'invalidated draft target must retain exact identity and report its working readiness' );
drive_subtitle_assert( true === ( $rebased['is_stale'] ?? false ), 'source edit must mark the workspace stale' );
drive_subtitle_assert( 4 === count( $rebased['target_cues'] ?? [] ) && 'Hallo' === ( $rebased['target_cues'][0]['text'] ?? null ), 'existing target text must stay readable, never blanked' );
drive_subtitle_assert( 4 === count( $rebased['draft_cues'] ?? [] ), 'fresh seed must follow the preserved target, not blank source cues' );
// Saving against the old source still conflicts; an explicit rebase with fresh
// guards succeeds on the preserved target basis without resetting its text.
$old_source_save = $service->save_workspace( 1, 'course', 1, 'de', 'original', '', 0, $source_hash, $target_basis_cues, 9, '', $target_hash_v1 );
drive_subtitle_assert( is_wp_error( $old_source_save ) && 'subtitle_draft_source_conflict' === $old_source_save->get_error_code(), 'saving against the superseded source must conflict' );
$fresh_basis_cues = array_map( static function( $cue ) {
    return [ 'start' => $cue['start'], 'end' => $cue['end'], 'text' => $cue['text'] ];
}, $rebased['target_cues'] );
$missing_target_guard = $service->save_workspace( 1, 'course', 1, 'de', 'original', '', 1, $source_hash_v2, $fresh_basis_cues, 9 );
drive_subtitle_assert( is_wp_error( $missing_target_guard ) && 'subtitle_draft_target_hash_required' === $missing_target_guard->get_error_code(), 'invalidated target review must require the exact canonical target hash' );
$rebase_save = $service->save_workspace( 1, 'course', 1, 'de', 'original', '', 1, $source_hash_v2, $fresh_basis_cues, 9, '', $target_hash_v1 );
drive_subtitle_assert( is_array( $rebase_save ) && 2 === ( $rebase_save['draft_revision'] ?? 0 ), 'explicit rebase with fresh guards must succeed' );
drive_subtitle_assert( 'target' === ( $rebase_save['draft_basis'] ?? '' ) && $target_hash_v1 === ( $rebase_save['draft_target_hash'] ?? '' ), 'rebase must persist the target basis and binding' );
$reloaded = $service->get_workspace( 1, 'course', 1, 'de', 'original', '', 9 );
drive_subtitle_assert( false === (bool) ( $reloaded['is_stale'] ?? true ), 'freshly rebased draft must not be stale' );

// 10. A versioned target-basis draft whose target no longer resolves is stale.
$db->target_row = null;
$orphaned = $service->get_workspace( 1, 'course', 1, 'de', 'original', '', 9 );
drive_subtitle_assert( true === ( $orphaned['is_stale'] ?? false ), 'target-basis draft with deleted target must be stale' );
drive_subtitle_assert( 'none' === ( $orphaned['target_binding'] ?? '' ), 'deleted target must report no binding' );
drive_subtitle_assert( 'Hallo' === ( $orphaned['draft_cues'][0]['text'] ?? null ), 'orphaned draft text must be preserved, never reset' );
$root = dirname( __DIR__ );
// 11. Contract surface: schemas, gating, receipts, and frontend wiring.
$routes = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php' );
$controller = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php' );
$upload_controller = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-media-upload-controller.php' );
$mcp_tools = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php' );
$workspace_service = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-subtitle-workspace-service.php' );
$frontend_workspace = file_get_contents( $root . '/frontend/src/features/lms/pages/CourseWizard/components/SubtitleWorkspace.tsx' );
$frontend_api = file_get_contents( $root . '/frontend/src/api/lms.ts' );

foreach ( [
    "'expected_sha256'" => $routes,
    "'expected_timing_hash'" => $routes,
    "'expected_target_hash'" => $routes,
    'Optional exact local file size in bytes for subtitle completion' => $routes,
] as $needle => $haystack ) {
    drive_subtitle_assert( str_contains( $haystack, $needle ), "routes.php must expose {$needle}" );
}
foreach ( [
    'drive_subtitle_preflight' => 'subtitle Drive preflight',
    'subtitle_drive_adopt_unsupported' => 'subtitle adopt rejection',
    'subtitle_bootstrap_track_exists' => 'existing subtitle identity guard',
    'subtitle_413' => null,
] as $needle => $label ) {
    if ( null === $label ) continue;
    drive_subtitle_assert( str_contains( $upload_controller, $needle ), "controller must contain {$label}" );
}
drive_subtitle_assert( str_contains( $upload_controller, '2097152' ), 'controller must enforce the 2 MiB subtitle cap' );
drive_subtitle_assert( str_contains( $upload_controller, "'source_hash' => (string) ( \$version['source_hash']" ), 'commit path must expose the canonical source hash receipt' );
foreach ( [ "'canonical_sha256'", "'cue_count'", "'subtitle_archive'", "'drive_archived'" ] as $needle ) {
    drive_subtitle_assert( str_contains( $upload_controller, $needle ), "commit path must forward Library receipt field {$needle}" );
}
drive_subtitle_assert( str_contains( $controller, 'subtitle_draft_target_hash_required' ), 'apply path must require the target hash on target basis' );
foreach ( [
    "'expected_sha256'" => $mcp_tools,
    "'expected_timing_hash'" => $mcp_tools,
    "'expected_target_hash'" => $mcp_tools,
    'PUTs raw local bytes directly to data.upload_url' => $mcp_tools,
    'never send a local path or binary bytes in JSON' => $mcp_tools,
    'SRT/VTT files up to 2 MiB use Drive start/PUT/complete' => $mcp_tools,
] as $needle => $haystack ) {
    drive_subtitle_assert( str_contains( $haystack, $needle ), "MCP tools must expose {$needle}" );
}
drive_subtitle_assert( str_contains( $workspace_service, 'read_canonical_subtitle_contents' ), 'workspace must prefer the Library canonical reader' );
drive_subtitle_assert( str_contains( $workspace_service, "'version' => 2" ), 'workspace must persist the versioned draft envelope' );
drive_subtitle_assert( str_contains( $workspace_service, "'target_binding'" ), 'workspace must report the target source binding' );
drive_subtitle_assert( str_contains( $frontend_workspace, 'referenceFor' ) && str_contains( $frontend_workspace, 'expected_target_hash' ), 'workspace UI must map references by overlap and send the target guard' );
drive_subtitle_assert( str_contains( $frontend_api, 'target_cues' ) && str_contains( $frontend_api, 'target_binding' ) && str_contains( $frontend_api, 'expected_target_hash' ), 'frontend API must carry independent target cues, binding, and guards' );

echo "Drive subtitle independent-timing regression test passed.\n";
