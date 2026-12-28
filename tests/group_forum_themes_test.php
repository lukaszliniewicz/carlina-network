<?php
/**
 * Discussion themes, saved through the group settings. A theme keeps the slug it was given, a new theme gets one
 * made from its name (or a number when the name has no Latin letters), and the posts of a theme that is dropped
 * move to General in the same save. Nothing moves before the save. The real group service runs over an in-memory
 * copy of the BuddyPress activity tables; BuddyPress itself is stood in by the functions below.
 *
 * @package IARF_Network_Tests
 *
 * phpcs:disable WordPress.Files.FileName -- Established CLI fixture naming.
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

const GROUP = 35;

$GLOBALS['failures'] = [];
$GLOBALS['groupmeta'] = [];
$GLOBALS['pdo'] = null;

final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( string $text, string $domain = 'default' ): string { return $text; }
function add_action( ...$args ): bool { return true; }
function add_filter( ...$args ): bool { return true; }
function sanitize_key( string $key ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ); }
function sanitize_text_field( $value ): string { return trim( (string) $value ); }
function sanitize_hex_color( string $color ): string { return preg_match( '/^#[0-9a-fA-F]{6}$/', $color ) ? $color : ''; }
function remove_accents( string $text ): string {
	return strtr( $text, [ 'é' => 'e', 'è' => 'e', 'ü' => 'u', 'ö' => 'o', 'ä' => 'a', 'ß' => 'ss', 'ł' => 'l' ] );
}
function get_current_user_id(): int { return 9; }
function groups_get_group( array $args ): object {
	return (object) [ 'id' => (int) $args['group_id'], 'name' => 'Choir', 'status' => 'public', 'slug' => 'choir' ];
}
function groups_get_groupmeta( int $group_id, string $key, bool $single = false ) {
	return $GLOBALS['groupmeta'][ $group_id ][ $key ] ?? '';
}
function groups_update_groupmeta( int $group_id, string $key, $value ): bool {
	$GLOBALS['groupmeta'][ $group_id ][ $key ] = $value;
	return true;
}
function bp_activity_delete_meta( int $activity_id, string $key ): bool {
	$GLOBALS['pdo']->prepare( 'DELETE FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' )
		->execute( [ $activity_id, $key ] );
	return true;
}
function bp_activity_get_meta( int $activity_id, string $key, bool $single = true ) {
	$statement = $GLOBALS['pdo']->prepare( 'SELECT meta_value FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' );
	$statement->execute( [ $activity_id, $key ] );
	return (string) $statement->fetchColumn();
}
function iarf_recalculate_topic_index( string $title, int $group_id ): bool {
	if ( '' !== $title ) $GLOBALS['recounted'][] = [ $title, $group_id ];
	return true;
}
function buddypress(): object {
	return (object) [
		'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ],
	];
}

final class TestWpdb {
	public function __construct( private PDO $pdo ) {}

	public function prepare( string $query, ...$values ): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%[ds]/',
			function ( array $match ) use ( &$index, $values ): string {
				$value = $values[ $index++ ];
				return '%d' === $match[0] ? (string) (int) $value : $this->pdo->quote( (string) $value );
			},
			$query
		);
	}

	public function get_col( string $sql ): array {
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN, 0 );
	}
}

/** Every expectation is checked, so one run shows every outcome that differs. */
function theme_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		$GLOBALS['failures'][] = $message;
	}
}

function theme_reset(): void {
	$GLOBALS['groupmeta'] = [];
	$GLOBALS['pdo'] = new PDO( 'sqlite::memory:' );
	$GLOBALS['pdo']->exec( 'CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, component TEXT, item_id INTEGER)' );
	$GLOBALS['pdo']->exec( 'CREATE TABLE wp_bp_activity_meta (id INTEGER PRIMARY KEY, activity_id INTEGER, meta_key TEXT, meta_value TEXT)' );
	$GLOBALS['wpdb'] = new TestWpdb( $GLOBALS['pdo'] );
}

/** Puts posts into a theme, as an activity in the group that carries the theme's slug. */
function theme_seed_posts( string $slug, int $count ): void {
	for ( $i = 0; $i < $count; $i++ ) {
		$GLOBALS['pdo']->prepare( "INSERT INTO wp_bp_activity (component, item_id) VALUES ('groups', ?)" )->execute( [ GROUP ] );
		$id = (int) $GLOBALS['pdo']->lastInsertId();
		$GLOBALS['pdo']->prepare( "INSERT INTO wp_bp_activity_meta (activity_id, meta_key, meta_value) VALUES (?, 'iarf_theme_slug', ?)" )
			->execute( [ $id, $slug ] );
	}
}

function theme_posts_in( string $slug ): int {
	$statement = $GLOBALS['pdo']->prepare( "SELECT COUNT(*) FROM wp_bp_activity_meta WHERE meta_key = 'iarf_theme_slug' AND meta_value = ?" );
	$statement->execute( [ $slug ] );
	return (int) $statement->fetchColumn();
}

function theme_stored(): array {
	return array_map( static fn( array $theme ): string => $theme['slug'], $GLOBALS['groupmeta'][ GROUP ]['iarf_forum_themes'] ?? [] );
}

/** Saves the list through the settings, as the settings route does, and returns the answer. */
function theme_save( array $themes ) {
	return $GLOBALS['service']->update_group_settings( GROUP, [ 'forum_themes' => $themes ] );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

// IARF_Group_Hierarchy_Service answers for the hierarchy the settings return, which this test does not change.
final class IARF_Group_Hierarchy_Service {
	public static function instance(): self { return new self(); }
	public function get_hierarchy_data( int $group_id ): array { return []; }
}

$GLOBALS['service'] = new IARF_Group_Service();

// A new theme gets its slug from its name; a name with no Latin letters gets a number, and no two themes share one.
theme_reset();
$result = theme_save( [
	[ 'label' => 'Announcements', 'color' => '#246fbd' ],
	[ 'label' => 'Théologie', 'color' => '#246fbd' ],
	[ 'label' => 'Социальное служение', 'color' => '#246fbd' ],
	[ 'label' => 'Социальные вопросы', 'color' => '#246fbd' ],
] );
theme_assert( ! is_wp_error( $result ), 'a save with new themes is accepted' );
theme_assert(
	theme_stored() === [ 'announcements', 'theologie', 'theme', 'theme-2' ],
	'new themes get slugs from their names, and a number when the name has no Latin letters: ' . implode( ', ', theme_stored() )
);

// A theme keeps its slug when its name changes, and a slug the list did not have is not taken as given.
theme_reset();
$GLOBALS['groupmeta'][ GROUP ]['iarf_forum_themes'] = [ [ 'slug' => 'announcements', 'label' => 'Announcements', 'color' => '', 'description' => '' ] ];
theme_save( [
	[ 'slug' => 'announcements', 'label' => 'News and notices', 'color' => '', 'description' => '' ],
	[ 'slug' => 'other-slug', 'label' => 'Prayer', 'color' => '', 'description' => '' ],
] );
theme_assert(
	theme_stored() === [ 'announcements', 'prayer' ],
	'a kept theme keeps its slug, and a slug the list did not have is replaced: ' . implode( ', ', theme_stored() )
);
$stored_label = $GLOBALS['groupmeta'][ GROUP ]['iarf_forum_themes'][0]['label'];
theme_assert( 'News and notices' === $stored_label, 'a kept theme takes its new name' );

// Posts move to General when their theme is dropped from the list, and the answer says how many.
theme_reset();
$GLOBALS['groupmeta'][ GROUP ]['iarf_forum_themes'] = [
	[ 'slug' => 'announcements', 'label' => 'Announcements', 'color' => '', 'description' => '' ],
	[ 'slug' => 'theology', 'label' => 'Theology', 'color' => '', 'description' => '' ],
];
theme_seed_posts( 'announcements', 2 );
theme_seed_posts( 'theology', 3 );
foreach ( [ 3 => 'On grace', 4 => 'On grace', 5 => 'On hope', 1 => 'Notices' ] as $post => $topic ) {
	$GLOBALS['pdo']->prepare( "INSERT INTO wp_bp_activity_meta (activity_id, meta_key, meta_value) VALUES (?, 'iarf_topic_title', ?)" )->execute( [ $post, $topic ] );
}
$GLOBALS['recounted'] = [];
$result = theme_save( [ [ 'slug' => 'announcements', 'label' => 'Announcements', 'color' => '', 'description' => '' ] ] );
theme_assert( 0 === theme_posts_in( 'theology' ), 'the posts of a dropped theme move to General on save' );
theme_assert( [ [ 'On grace', GROUP ], [ 'On hope', GROUP ] ] === $GLOBALS['recounted'], 'each topic that moved is worked out again once, so the topic list shows it under General' );
theme_assert( 2 === theme_posts_in( 'announcements' ), 'the posts of a kept theme stay where they are' );
theme_assert( is_array( $result ) && 3 === ( $result['forum_posts_moved'] ?? null ), 'the save says how many posts moved' );

// Nothing moves while the theme is still in the list.
theme_reset();
$GLOBALS['groupmeta'][ GROUP ]['iarf_forum_themes'] = [ [ 'slug' => 'theology', 'label' => 'Theology', 'color' => '', 'description' => '' ] ];
theme_seed_posts( 'theology', 3 );
$result = theme_save( [ [ 'slug' => 'theology', 'label' => 'Theology', 'color' => '', 'description' => '' ] ] );
theme_assert( 3 === theme_posts_in( 'theology' ), 'a save that keeps a theme moves no posts' );
theme_assert( is_array( $result ) && 0 === ( $result['forum_posts_moved'] ?? null ), 'a save that keeps every theme reports no moves' );

// A new theme named like one being removed does not take that theme's posts with its name.
theme_reset();
$GLOBALS['groupmeta'][ GROUP ]['iarf_forum_themes'] = [ [ 'slug' => 'theology', 'label' => 'Theology', 'color' => '', 'description' => '' ] ];
theme_seed_posts( 'theology', 2 );
theme_save( [ [ 'label' => 'Theology', 'color' => '', 'description' => '' ] ] );
theme_assert( 0 === theme_posts_in( 'theology' ), 'the posts of the removed theme are moved' );
theme_assert( theme_stored() === [ 'theology-2' ], 'the new theme with the same name gets a new slug: ' . implode( ', ', theme_stored() ) );

if ( $GLOBALS['failures'] ) {
	foreach ( $GLOBALS['failures'] as $failure ) {
		fwrite( STDERR, 'FAIL: ' . $failure . PHP_EOL );
	}
	exit( 1 );
}

echo "Group discussion themes keep their slugs and move posts only on save.\n";
