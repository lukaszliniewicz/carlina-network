<?php
/**
 * The names of the shared staged-upload store: option keys, reuse-index keys, cron hooks and staging
 * directories of the course cover and the page figure. Uploads in flight keep their records only while
 * these names stay exact, so each one is checked against the value it had before the store was shared.
 */
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-lms-staged-upload.php';

$checks = 0;
$check  = static function ( bool $ok, string $why ) use ( &$checks ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "Staged upload names failed: {$why}\n" );
		exit( 1 );
	}
	++$checks;
};

$figure = new IARF_LMS_Staged_Upload( 'figure', sys_get_temp_dir() );
$cover  = new IARF_LMS_Staged_Upload( 'cover', sys_get_temp_dir() );
$id     = str_repeat( 'a', 64 );

$check( 'iarf_lms_figure_upload_' . $id === $figure->state_key( $id ), 'figure state key changed' );
$check( 'iarf_lms_cover_upload_' . $id === $cover->state_key( $id ), 'cover state key changed' );
$check( 'iarf_lms_figure_upload_cleanup' === $figure->hook(), 'figure cleanup hook changed' );
$check( 'iarf_lms_cover_upload_cleanup' === $cover->hook(), 'cover cleanup hook changed' );
$check(
	'iarf_lms_figure_upload_idem_' . hash( 'sha256', '7:3:5:key' ) === $figure->index_key( array( 7, 3, 5 ), 'key' ),
	'figure reuse index is no longer scoped by actor, course and page'
);
$check(
	'iarf_lms_cover_upload_idem_' . hash( 'sha256', '7:3:key' ) === $cover->index_key( array( 7, 3 ), 'key' ),
	'cover reuse index is no longer scoped by actor and course'
);
$check( $figure->valid_id( $id ) && ! $figure->valid_id( strtoupper( $id ) ) && ! $figure->valid_id( 'a/../b' ), 'upload id validation changed' );
$check( 1 === preg_match( '/\/iarf-lms-figure-staging-[a-f0-9]{64}\z/D', IARF_LMS_Staged_Upload::default_stage_dir( 'figure' ) ), 'figure staging directory name changed' );
$check( 1 === preg_match( '/\/iarf-lms-cover-staging-[a-f0-9]{64}\z/D', IARF_LMS_Staged_Upload::default_stage_dir( 'cover' ) ), 'cover staging directory name changed' );

echo "Staged upload names passed ({$checks} checks).\n";
