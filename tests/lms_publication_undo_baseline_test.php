<?php
/**
 * Undoing a publication writes its restored snapshot only into the release it was read from. A release that goes live
 * while the undo runs keeps its own payload and checksum.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php';

/**
 * SQLite cannot run MySQL's joined UPDATE. This rewrites that statement form, as the undo issued it before the change,
 * into the same write against the same rows, so the old behaviour can run in the fixture.
 */
final class Undo_Baseline_Database extends Publication_Lifecycle_Database {
	public function query( string $query ) {
		$sql = preg_replace(
			'/^UPDATE (\S+) r INNER JOIN (\S+) c ON c\.published_revision_id = r\.id SET r\.payload = (\'(?:[^\']|\'\')*\'), r\.checksum = (\'[^\']*\') WHERE c\.id = (\d+)$/',
			'UPDATE $1 SET payload = $3, checksum = $4 WHERE id IN (SELECT c.published_revision_id FROM $2 c WHERE c.id = $5)',
			trim( $query ),
			1
		);
		return parent::query( (string) $sql );
	}
}

function undo_baseline_database( array $published ): Undo_Baseline_Database {
	$db = new Undo_Baseline_Database();
	$GLOBALS['wpdb'] = $db;
	lifecycle_seed( $db );
	$db->insert( $db->prefix . 'iarf_lms_course_revisions', array(
		'id' => 15, 'course_id' => 5, 'content_revision' => 2, 'revision_state' => 'published',
		'payload' => json_encode( $published ), 'checksum' => 'checksum-15',
	) );
	$db->update( $db->prefix . 'iarf_lms_courses', array( 'status' => 'published', 'published_revision_id' => 15 ), array( 'id' => 5 ) );
	return $db;
}

function undo_baseline_payload( Undo_Baseline_Database $db, int $revision_id ): array {
	$payload = $db->get_var( $db->prepare( 'SELECT payload FROM %i WHERE id = %d', $db->prefix . 'iarf_lms_course_revisions', $revision_id ) );
	return json_decode( (string) $payload, true );
}

function undo_baseline_checksum( Undo_Baseline_Database $db, int $revision_id ): string {
	return (string) $db->get_var( $db->prepare( 'SELECT checksum FROM %i WHERE id = %d', $db->prefix . 'iarf_lms_course_revisions', $revision_id ) );
}

$restore   = array( 'course' => array( 'id' => 5, 'title' => 'Restored version' ), 'syllabus' => array() );
$published = array( 'course' => array( 'id' => 5, 'title' => 'Published version' ), 'syllabus' => array() );
$newer     = array( 'course' => array( 'id' => 5, 'title' => 'Newer release' ), 'syllabus' => array() );
// A planned Calendar operation has no provider record to remove, so the run reaches the snapshot write without provider calls.
$state       = array( 'syllabus' => array(), 'integration_operations' => array( 'calendar:create:31' => array( 'status' => 'planned' ) ) );
$integration = new IARF_LMS_Course_Publication_Integration_Service( static fn() => null );

// The catalogue's cards, in a stand-in for the persistent object cache.
$GLOBALS['undo_card_cache'] = array();
if ( ! function_exists( 'wp_cache_get' ) ) {
	function wp_cache_get( $key, $group = '', $force = false, &$found = null ) { $found = isset( $GLOBALS['undo_card_cache'][ $group ][ $key ] ); return $GLOBALS['undo_card_cache'][ $group ][ $key ] ?? false; }
	function wp_cache_set( $key, $value, $group = '', $ttl = 0 ): bool { $GLOBALS['undo_card_cache'][ $group ][ $key ] = $value; return true; }
	function wp_cache_delete( $key, $group = '' ): bool { unset( $GLOBALS['undo_card_cache'][ $group ][ $key ] ); return true; }
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-card.php';
IARF_LMS_Course_Card::remember( 15, IARF_LMS_Course_Card::build( $published ) );
IARF_LMS_Course_Card::remember( 14, IARF_LMS_Course_Card::build( $published ) );
lifecycle_check( null !== IARF_LMS_Course_Card::cached( 15 ), 'the card of the published release was not held' );

// The baseline is still the published release: its payload is the restored snapshot.
$db     = undo_baseline_database( $published );
$result = $integration->compensate_publication_integrations( 5, $restore, $state, static fn() => true, 15 );
lifecycle_check( true === $result, 'the undo of a live baseline did not complete' );
lifecycle_check( $restore === undo_baseline_payload( $db, 15 ), 'the restored snapshot was not written to the baseline release' );
lifecycle_check( null === IARF_LMS_Course_Card::cached( 15 ), 'the catalogue kept the card of the snapshot that was undone' );
lifecycle_check( null !== IARF_LMS_Course_Card::cached( 14 ), 'the undo dropped the card of another release' );

// A newer release goes live between the read and the final write. The undo must leave it alone.
$db    = undo_baseline_database( $published );
$guard = static function () use ( $db, $newer ) {
	$revisions = $db->prefix . 'iarf_lms_course_revisions';
	$db->update( $revisions, array( 'revision_state' => 'superseded' ), array( 'id' => 15 ) );
	$db->insert( $revisions, array(
		'id' => 16, 'course_id' => 5, 'content_revision' => 3, 'revision_state' => 'published',
		'payload' => json_encode( $newer ), 'checksum' => 'checksum-16',
	) );
	$db->update( $db->prefix . 'iarf_lms_courses', array( 'published_revision_id' => 16 ), array( 'id' => 5 ) );
	return true;
};
$result = $integration->compensate_publication_integrations( 5, $restore, $state, $guard, 15 );
lifecycle_check( true === $result, 'the undo failed when a newer release went live during it' );
lifecycle_check( $newer === undo_baseline_payload( $db, 16 ), 'the newer release was overwritten with the older snapshot' );
lifecycle_check( 'checksum-16' === undo_baseline_checksum( $db, 16 ), 'the newer release kept a checksum that does not match its payload' );
lifecycle_check( $published === undo_baseline_payload( $db, 15 ), 'the superseded baseline was written after it stopped being published' );

echo "LMS publication undo baseline test passed.\n";
