<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$read = static function( string $path ) use ( $root ): string {
    $value = file_get_contents( $root . '/' . $path );
    if ( false === $value ) {
        fwrite( STDERR, "Could not read {$path}.\n" );
        exit( 1 );
    }
    return $value;
};
$assert = static function( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS/Free Library compatibility contract failed: {$message}\n" );
        exit( 1 );
    }
};

$courses = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php' );
$course_drafts = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php' );
$publication = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php' );
$withdrawal      = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-publication-withdrawal-service.php' );
$library_sync = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-library-sync-service.php' );
$library_gateway = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-library-gateway.php' );
$lms_loader = $read( 'wp-content/plugins/iarf-network/inc/lms/class-lms-loader.php' );
$mcp_tools = $read( 'wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php' );

$assert(
    str_contains( $courses, "if ( ( \$data['status'] ?? 'draft' ) === 'published' ) \$data['status'] = 'draft';" ),
    'new course creation can bypass the publication gate'
);
// Ownership field assertions tolerate WordPress-standard alignment.
$course_import = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-library-import-service.php' );
$import_source = preg_replace( '/[ \t]+/', ' ', $course_import );
$assert(
    preg_match_all( "/'library_sync_mode'\s*=>\s*'linked'/", $course_import ) >= 3
        && str_contains( $import_source, "'library_item_id' => \$lib_id" )
        && str_contains( $import_source, "'show_in_library' => 1" ),
    'Free Library import no longer preserves canonical linked ownership across the course graph'
);
$assert(
    str_contains( $course_drafts, "'library_sync_mode_immutable'" )
        && str_contains( $course_drafts, 'FOR UPDATE' )
        && str_contains( $course_drafts, "unset( \$data['library_sync_mode'] )" ),
    'ordinary course updates can still convert an LMS-owned Library graph into a linked root or dirty translations with a no-op mode echo'
);
// The focused pair suite executes the canonical job-type behavioral fixture;
// publication scheduling must not depend on one-line source formatting.
$assert(
    str_contains( $publication, "free_library_lms_projection_revisions" )
        && str_contains( $publication, 'expected_active_revision' )
        && str_contains( $publication, 'stage_projection(' )
        && str_contains( $publication, 'promote_projection(' )
        && str_contains( $publication, 'apply_library_projection_mapping' ),
    'revision staging, predecessor fencing, promotion, or stable identity mapping was removed'
);
// ADR-0119 retires automatic root-alias repair. The paired runner now executes
// Library's projection fixture to prove shared-root child reuse fails closed.
// The transaction guard executes candidate creation and checks each persisted
// job's idempotency key; the hash expression need not live in this coordinator.
$assert(
    str_contains( $publication, 'public function retry_job' )
        && str_contains( $publication, "'retry_sync_job'" ) === false,
    'publication jobs lost their guarded retry service'
);
$assert(
	str_contains( $withdrawal, "'linked' !== \$course->library_sync_mode && \$root > 0" )
		&& str_contains( $publication, 'IARF_LMS_Publication_Withdrawal_Service' ),
	'withdrawing a linked LMS course can mutate or hide its canonical Free Library source'
);
$assert(
	str_contains( $withdrawal, '->withdraw_projection( $course_id, $published, $root )' )
		&& str_contains( $withdrawal, 'library_withdrawal_unavailable' )
		&& ! str_contains( $withdrawal, 'rest_do_request' ),
	'owned course withdrawal no longer hides the retained Library projection safely'
);
$assert(
    str_contains( $library_gateway, 'final class IARF_LMS_Library_Gateway' )
        && str_contains( $library_gateway, 'CONTRACT_VERSION = 1' )
        && str_contains( $library_gateway, 'public static function readiness' )
        && str_contains( $library_gateway, 'public static function authorize_projection' )
        && str_contains( $library_gateway, 'public static function canonical_url' )
        && str_contains( $library_gateway, 'get_last_published_snapshot' )
        && str_contains( $library_gateway, 'IARF_LMS_Permalink_Service::course_url' )
        && str_contains( $library_gateway, 'method_exists' )
        && str_contains( $library_gateway, "'incompatible'" )
        && str_contains( $library_gateway, "'degraded'" )
        && str_contains( $lms_loader, "services/class-library-gateway.php" )
        && strpos( $lms_loader, "services/class-library-gateway.php" ) > strpos( $lms_loader, "services/class-publication-service.php" ),
    'the LMS-owned Free Library authority gateway or its load boundary was removed'
);
$assert(
    str_contains( $mcp_tools, "'library_candidates'" )
        && str_contains( $mcp_tools, "'import_from_library'" )
        && str_contains( $mcp_tools, "'/iarf-lms/v1/import/candidates'" )
        && str_contains( $mcp_tools, "'/iarf-lms/v1/import/execute'" ),
    'first-class MCP course operations cannot discover and import canonical Library courses'
);

echo "LMS/Free Library compatibility contract test passed.\n";
