<?php

declare(strict_types=1);

// Deleting a member keeps the files that other content still shows. The real media
// privacy class, media registry and member service run over an in-memory SQLite
// database that holds the WordPress and Network tables they query.

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['media_deletion_failures'] = [];
$GLOBALS['media_deletion_checks'] = 0;

function media_deletion_assert( bool $condition, string $message ): void {
	$GLOBALS['media_deletion_checks']++;
	if ( ! $condition ) {
		$GLOBALS['media_deletion_failures'][] = $message;
	}
}

final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function __( string $text, string $domain = '' ): string {
	return $text;
}

function sanitize_key( $key ): string {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
}

function sanitize_file_name( $name ): string {
	return (string) $name;
}

function sanitize_mime_type( $type ): string {
	return (string) $type;
}

function sanitize_textarea_field( $text ): string {
	return (string) $text;
}

function wp_json_encode( $value ): string {
	return (string) json_encode( $value );
}

function wp_parse_args( $args, array $defaults = [] ): array {
	return array_merge( $defaults, (array) $args );
}

function wp_generate_uuid4(): string {
	return bin2hex( random_bytes( 16 ) );
}

function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['media_deletion_hooks'][ $hook ][] = $callback;
}

function do_action( string $hook, ...$args ): void {
	foreach ( $GLOBALS['media_deletion_hooks'][ $hook ] ?? [] as $callback ) {
		$callback( ...$args );
	}
}

function buddypress(): object {
	return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity' ] ];
}

function get_current_user_id(): int {
	return 1;
}

function get_userdata( $user_id ) {
	$user = $GLOBALS['media_deletion_users'][ (int) $user_id ] ?? null;
	return $user ? (object) [ 'ID' => (int) $user_id, 'roles' => $user['roles'] ] : false;
}

// The acting user is an administrator, so the deletion routes accept the request.
function current_user_can( string $capability ): bool {
	return in_array( $capability, [ 'manage_options', 'delete_users' ], true );
}

function user_can( $user, string $capability ): bool {
	return 'manage_options' === $capability && in_array( 'administrator', $user->roles, true );
}

function update_user_meta( $user_id, string $key, $value, $previous = '' ): bool {
	$GLOBALS['media_deletion_meta'][ (int) $user_id ][ $key ] = $value;
	return true;
}

function get_user_meta( $user_id, string $key, bool $single = false ) {
	return $GLOBALS['media_deletion_meta'][ (int) $user_id ][ $key ] ?? '';
}

// Core's wp_delete_user() with nothing reassigned: the delete_user action runs first,
// then the user's posts and attachments are deleted, then the user is removed.
function wp_delete_user( $user_id, $reassign = null ): bool {
	global $wpdb;
	$user_id = (int) $user_id;
	$user = get_userdata( $user_id );
	if ( ! $user ) {
		return false;
	}
	do_action( 'delete_user', $user_id, $reassign, $user );
	$post_ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT ID FROM {$wpdb->posts} WHERE post_author = %d AND post_type IN ('post', 'attachment') ORDER BY ID ASC",
		$user_id
	) );
	foreach ( $post_ids as $post_id ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE ID = %d", (int) $post_id ) );
		$GLOBALS['media_deletion_deleted'][] = (int) $post_id;
	}
	unset( $GLOBALS['media_deletion_users'][ $user_id ] );
	return true;
}

/** A small wpdb stand-in on SQLite that records errors the way wpdb does. */
final class Media_Deletion_Database {
	public string $prefix = 'wp_';
	public string $posts = 'wp_posts';
	public string $postmeta = 'wp_postmeta';
	public string $comments = 'wp_comments';
	public string $last_error = '';

	public function __construct( private PDO $pdo ) {}

	public function prepare( string $query, ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback( '/%[ds]/', function ( array $match ) use ( &$index, $args ): string {
			$value = $args[ $index++ ] ?? '';
			return 'd' === $match[0][1] ? (string) (int) $value : $this->pdo->quote( (string) $value );
		}, $query );
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function get_var( string $query ) {
		$statement = $this->run( $query );
		$value = $statement ? $statement->fetchColumn( 0 ) : false;
		return false === $value ? null : $value;
	}

	public function get_col( string $query ): array {
		$statement = $this->run( $query );
		return $statement ? $statement->fetchAll( PDO::FETCH_COLUMN, 0 ) : [];
	}

	public function get_row( string $query, string $output = 'OBJECT' ) {
		$statement = $this->run( $query );
		$row = $statement ? $statement->fetch( PDO::FETCH_ASSOC ) : false;
		return false === $row ? null : $row;
	}

	public function get_results( string $query, string $output = 'OBJECT' ): array {
		$statement = $this->run( $query );
		return $statement ? $statement->fetchAll( PDO::FETCH_ASSOC ) : [];
	}

	public function query( string $sql ) {
		$this->last_error = '';
		try {
			return $this->pdo->exec( $sql );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return false;
		}
	}

	public function update( string $table, array $data, array $where ) {
		$set = [];
		foreach ( $data as $column => $value ) {
			$set[] = $column . ' = ' . $this->value( $value );
		}
		$conditions = [];
		foreach ( $where as $column => $value ) {
			$conditions[] = $column . ' = ' . $this->value( $value );
		}
		return $this->query( "UPDATE {$table} SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $conditions ) );
	}

	private function run( string $sql ): ?PDOStatement {
		$this->last_error = '';
		$sql = str_replace( ' LIKE BINARY ', ' LIKE ', $sql );
		if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", $sql, $m ) ) {
			$statement = $this->pdo->prepare( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?" );
			$statement->execute( [ str_replace( '\\_', '_', $m[1] ) ] );
			return $statement;
		}
		try {
			$statement = $this->pdo->query( $sql );
			return $statement ?: null;
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return null;
		}
	}

	private function value( $value ): string {
		return is_int( $value ) ? (string) $value : $this->pdo->quote( (string) $value );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/class-events-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-media-privacy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-service.php';

/**
 * Members: 7 uploads the files, 8 is another member, 9 comments. Attachments
 * 101 to 114 belong to 7, except 111. Post 504 is 7's own post.
 */
function media_deletion_start( ?string $drop_table = null ): void {
	$pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
	$pdo->exec( 'CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_author INTEGER NOT NULL, post_type TEXT NOT NULL, post_parent INTEGER NOT NULL DEFAULT 0, post_content TEXT NOT NULL DEFAULT \'\')' );
	$pdo->exec( "CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, action TEXT NOT NULL DEFAULT '', content TEXT NOT NULL DEFAULT '')" );
	$pdo->exec( 'INSERT INTO wp_bp_activity (id, user_id) VALUES (55, 9), (56, 7)' );
	$pdo->exec( 'CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)' );
	$pdo->exec( 'CREATE TABLE wp_comments (comment_ID INTEGER PRIMARY KEY, user_id INTEGER NOT NULL DEFAULT 0, comment_content TEXT NOT NULL DEFAULT \'\')' );
	$pdo->exec( 'CREATE TABLE wp_iarf_media_objects (id INTEGER PRIMARY KEY, created_at TEXT NOT NULL DEFAULT \'\', updated_at TEXT NOT NULL DEFAULT \'\', uuid TEXT NOT NULL DEFAULT \'\', legacy_attachment_id INTEGER NOT NULL DEFAULT 0, owner_user_id INTEGER NOT NULL DEFAULT 0, kind TEXT, original_name TEXT, state TEXT, metadata TEXT, policy_generation INTEGER NOT NULL DEFAULT 1, source_generation INTEGER NOT NULL DEFAULT 1)' );
	$pdo->exec( 'CREATE TABLE wp_iarf_media_references (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL DEFAULT \'\', updated_at TEXT NOT NULL DEFAULT \'\', object_id INTEGER NOT NULL, reference_type TEXT NOT NULL, reference_id INTEGER NOT NULL DEFAULT 0, reference_sub_id INTEGER NOT NULL DEFAULT 0, role TEXT, visibility TEXT, owner_user_id INTEGER NOT NULL DEFAULT 0, group_id INTEGER NOT NULL DEFAULT 0)' );

	$posts = $pdo->prepare( 'INSERT INTO wp_posts (ID, post_author, post_type, post_parent, post_content) VALUES (?, ?, ?, ?, ?)' );
	foreach ( [
		[ 101, 7, 'attachment', 0, '' ],
		[ 102, 7, 'attachment', 0, '' ],
		[ 103, 7, 'attachment', 0, '' ],
		[ 104, 7, 'attachment', 0, '' ],
		[ 105, 7, 'attachment', 0, '' ],
		[ 106, 7, 'attachment', 503, '' ],
		[ 107, 7, 'attachment', 0, '' ],
		[ 108, 7, 'attachment', 0, '' ],
		[ 109, 7, 'attachment', 0, '' ],
		[ 110, 7, 'attachment', 0, '' ],
		[ 111, 8, 'attachment', 0, '' ],
		[ 112, 7, 'attachment', 0, '' ],
		[ 113, 7, 'attachment', 0, '' ],
		[ 114, 7, 'attachment', 0, '' ],
		[ 115, 7, 'attachment', 0, '' ],
		[ 116, 7, 'attachment', 0, '' ],
		[ 117, 7, 'attachment', 0, '' ],
		[ 500, 8, 'post', 0, '<p><img class="wp-image-103" src="/uploads/2026/05/inline.jpg"></p>' ],
		[ 501, 8, 'post', 0, '<p>Featured</p>' ],
		[ 502, 8, 'post', 0, '<img src="/uploads/2026/05/chair-300x200.jpg">' ],
		[ 503, 8, 'post', 0, '<p>Parent post</p>' ],
		[ 504, 7, 'post', 0, '<img src="/uploads/2026/05/own-post.jpg">' ],
	] as $row ) {
		$posts->execute( $row );
	}

	$meta = $pdo->prepare( 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)' );
	foreach ( [
		[ 101, '_wp_attached_file', '2026/05/group-photo.jpg' ],
		[ 102, '_wp_attached_file', '2026/05/unused.jpg' ],
		[ 103, '_wp_attached_file', '2026/05/inline.jpg' ],
		[ 104, '_wp_attached_file', '2026/05/featured.jpg' ],
		[ 105, '_wp_attached_file', '2026/05/chair.jpg' ],
		[ 106, '_wp_attached_file', '2026/05/parented.jpg' ],
		[ 107, '_wp_attached_file', '2026/05/legacy.jpg' ],
		[ 108, '_wp_attached_file', '2026/05/cover.jpg' ],
		[ 109, '_wp_attached_file', '2026/05/own-post.jpg' ],
		[ 110, '_wp_attached_file', '2026/05/activity.jpg' ],
		[ 111, '_wp_attached_file', '2026/05/theirs.jpg' ],
		[ 112, '_wp_attached_file', '2026/05/chat.jpg' ],
		[ 113, '_wp_attached_file', '2026/05/comment.jpg' ],
		[ 114, '_wp_attached_file', '2026/05/own-comment.jpg' ],
		[ 115, '_wp_attached_file', '2026/05/own-activity.jpg' ],
		[ 116, '_wp_attached_file', '2026/05/gone-activity.jpg' ],
		[ 117, '_wp_attached_file', '2026/05/pending.jpg' ],
		[ 501, '_thumbnail_id', '104' ],
	] as $row ) {
		$meta->execute( $row );
	}

	$comments = $pdo->prepare( 'INSERT INTO wp_comments (comment_ID, user_id, comment_content) VALUES (?, ?, ?)' );
	$comments->execute( [ 1, 9, '<img class="wp-image-113">' ] );
	$comments->execute( [ 2, 7, 'See /uploads/2026/05/own-comment.jpg' ] );

	// Registry objects for every upload except 107, which has no registry record.
	$objects = $pdo->prepare( 'INSERT INTO wp_iarf_media_objects (id, uuid, legacy_attachment_id, owner_user_id, kind, original_name, state, metadata) VALUES (?, ?, ?, ?, ?, ?, ?, ?)' );
	$references = $pdo->prepare( 'INSERT INTO wp_iarf_media_references (object_id, reference_type, reference_id, reference_sub_id, role, visibility, owner_user_id, group_id) VALUES (?, ?, ?, 0, ?, ?, ?, ?)' );
	foreach ( [
		[ 201, 101, 7, 'Group photo.jpg' ],
		[ 202, 102, 7, 'unused.jpg' ],
		[ 203, 103, 7, 'inline.jpg' ],
		[ 204, 104, 7, 'featured.jpg' ],
		[ 205, 105, 7, 'chair.jpg' ],
		[ 206, 106, 7, 'parented.jpg' ],
		[ 208, 108, 7, 'cover.jpg' ],
		[ 209, 109, 7, 'own-post.jpg' ],
		[ 210, 110, 7, 'activity.jpg' ],
		[ 211, 111, 8, 'theirs.jpg' ],
		[ 212, 112, 7, 'chat.jpg' ],
		[ 213, 113, 7, 'comment.jpg' ],
		[ 214, 114, 7, 'own-comment.jpg' ],
		[ 215, 115, 7, 'own-activity.jpg' ],
		[ 216, 116, 7, 'gone-activity.jpg' ],
		[ 217, 117, 7, 'pending.jpg' ],
	] as [ $id, $legacy, $owner, $name ] ) {
		$objects->execute( [ $id, 'object-' . $id, $legacy, $owner, 'image', $name, 'ready', '{}' ] );
		// Every registered upload has its owner's private library entry, as the bridge writes it.
		$references->execute( [ $id, 'user_library', $owner, 202 === $id ? 'master' : 'attachment', 'user_private', $owner, 0 ] );
	}
	foreach ( [
		[ 201, 'group_media', 4, 'attachment', 'group', 7, 4 ],
		[ 208, 'profile_cover', 7, 'header_cover', 'public', 7, 0 ],
		[ 210, 'activity', 55, 'attachment', 'group', 7, 0 ],
		[ 212, 'chat_thread', 9, 'attachment', 'chat', 7, 0 ],
		[ 215, 'activity', 56, 'attachment', 'members', 7, 0 ],
		[ 216, 'activity', 57, 'attachment', 'members', 7, 0 ],
		[ 217, 'activity_pending', 117, 'attachment', 'user_private', 7, 0 ],
	] as $row ) {
		$references->execute( $row );
	}

	if ( null !== $drop_table ) {
		$pdo->exec( "DROP TABLE {$drop_table}" );
	}

	$GLOBALS['media_deletion_pdo'] = $pdo;
	$GLOBALS['wpdb'] = new Media_Deletion_Database( $pdo );
	$GLOBALS['media_deletion_users'] = [
		1 => [ 'roles' => [ 'administrator' ] ],
		7 => [ 'roles' => [ 'subscriber' ] ],
		8 => [ 'roles' => [ 'subscriber' ] ],
		9 => [ 'roles' => [ 'subscriber' ] ],
	];
	$GLOBALS['media_deletion_meta'] = [ 7 => [ 'iarf_approval_status' => 'pending' ] ];
	$GLOBALS['media_deletion_hooks'] = [];
	$GLOBALS['media_deletion_deleted'] = [];
	foreach ( range( 201, 217 ) as $object_id ) {
		IARF_Media_Registry::release_request_cache_for_object( $object_id );
	}
}

/** Files that other content shows keep their data without the member; the rest go with the member. */
function media_deletion_expect_outcome( string $label ): void {
	$pdo = $GLOBALS['media_deletion_pdo'];
	$uploads = range( 101, 117 );
	$deleted = array_values( array_intersect( $uploads, $GLOBALS['media_deletion_deleted'] ) );
	sort( $deleted );
	media_deletion_assert( [ 102, 108, 109, 115, 116, 117 ] === $deleted, "{$label}: only files that nothing else shows may be deleted (deleted: " . implode( ', ', $deleted ) . ').' );

	$authors = $pdo->query( "SELECT ID, post_author FROM wp_posts WHERE post_type = 'attachment'" )->fetchAll( PDO::FETCH_KEY_PAIR );
	foreach ( [ 101, 103, 104, 105, 106, 107, 110, 112, 113, 114 ] as $id ) {
		media_deletion_assert( isset( $authors[ $id ] ) && '0' === (string) $authors[ $id ], "{$label}: file {$id} is still shown by other content, so it must keep no member as its author." );
	}
	media_deletion_assert( '8' === (string) ( $authors[111] ?? '' ), "{$label}: another member's file must not change." );

	$object = $pdo->query( 'SELECT owner_user_id, original_name FROM wp_iarf_media_objects WHERE id = 201' )->fetch( PDO::FETCH_ASSOC );
	media_deletion_assert( '0' === (string) ( $object['owner_user_id'] ?? '' ) && 'redacted' === ( $object['original_name'] ?? '' ), "{$label}: a kept file's registry record must lose the member's name." );
	$owned = (int) $pdo->query( 'SELECT COUNT(*) FROM wp_iarf_media_references WHERE object_id = 201 AND owner_user_id = 7' )->fetchColumn();
	media_deletion_assert( 0 === $owned, "{$label}: references to a kept file must lose the member as owner." );

	media_deletion_assert( ! isset( $GLOBALS['media_deletion_users'][7] ), "{$label}: the member must be deleted." );
	media_deletion_assert( isset( $GLOBALS['media_deletion_users'][8] ), "{$label}: other members must remain." );
}

function media_deletion_deleted_uploads(): array {
	$uploads = range( 101, 117 );
	return array_values( array_intersect( $uploads, $GLOBALS['media_deletion_deleted'] ) );
}

// 1. Deleting the member from the members screen.
media_deletion_start();
$result = ( new IARF_Member_Service() )->admin_delete_user( [ 'id' => 7 ] );
media_deletion_assert( is_array( $result ) && true === ( $result['success'] ?? false ), 'Deleting a member must succeed when only other content shows some of their files.' );
media_deletion_expect_outcome( 'member delete' );

// 2. Rejecting a pending applicant runs the same deletion.
media_deletion_start();
$result = ( new IARF_Member_Service() )->admin_reject_user( [ 'id' => 7 ] );
media_deletion_assert( is_array( $result ) && true === ( $result['success'] ?? false ), 'Rejecting a pending applicant must succeed when other content shows some of their files.' );
media_deletion_expect_outcome( 'applicant rejection' );

// 3. WordPress' own deletion screens and commands call wp_delete_user() directly.
media_deletion_start();
if ( method_exists( 'IARF_Media_Privacy', 'register_hooks' ) ) {
	IARF_Media_Privacy::register_hooks();
} else {
	media_deletion_assert( false, 'The deletion hook that keeps shared files is not registered.' );
}
wp_delete_user( 7 );
media_deletion_expect_outcome( 'WordPress user deletion' );

// 4. If the uses of a file cannot be read, the file is kept, never deleted.
media_deletion_start( 'wp_postmeta' );
( new IARF_Member_Service() )->admin_delete_user( [ 'id' => 7 ] );
media_deletion_assert( [] === media_deletion_deleted_uploads(), 'When the uses of files cannot be read, no file may be deleted (deleted: ' . implode( ', ', media_deletion_deleted_uploads() ) . ').' );

media_deletion_start( 'wp_bp_activity' );
( new IARF_Member_Service() )->admin_delete_user( [ 'id' => 7 ] );
media_deletion_assert( [ 102, 108, 109, 117 ] === media_deletion_deleted_uploads(), 'When the author of a post cannot be read, its files must be kept (deleted: ' . implode( ', ', media_deletion_deleted_uploads() ) . ').' );

// 5. If a kept file cannot be updated, the member is not deleted.
media_deletion_start( 'wp_iarf_media_references' );
$result = ( new IARF_Member_Service() )->admin_delete_user( [ 'id' => 7 ] );
media_deletion_assert( is_wp_error( $result ) && 'delete_failed' === $result->code, 'A failed update of a kept file must stop the member deletion with an error.' );
media_deletion_assert( isset( $GLOBALS['media_deletion_users'][7] ), 'A failed update of a kept file must leave the member in place.' );
media_deletion_assert( [] === media_deletion_deleted_uploads(), 'A failed update of a kept file must delete no file.' );

// 6. The same failure on WordPress' deletion path stops the deletion with an exception.
media_deletion_start( 'wp_iarf_media_references' );
if ( method_exists( 'IARF_Media_Privacy', 'register_hooks' ) ) {
	IARF_Media_Privacy::register_hooks();
}
$stopped = false;
try {
	wp_delete_user( 7 );
} catch ( RuntimeException $error ) {
	$stopped = true;
}
media_deletion_assert( $stopped, 'A failed update on the WordPress deletion path must stop the deletion.' );
media_deletion_assert( isset( $GLOBALS['media_deletion_users'][7] ), 'A failed update on the WordPress deletion path must leave the member in place.' );
media_deletion_assert( [] === media_deletion_deleted_uploads(), 'A failed update on the WordPress deletion path must delete no file.' );

if ( [] !== $GLOBALS['media_deletion_failures'] ) {
	foreach ( $GLOBALS['media_deletion_failures'] as $failure ) {
		fwrite( STDERR, "Media deletion retention failed: {$failure}\n" );
	}
	exit( 1 );
}
// 7. A group that cannot finish on the deletion hook keeps the member, and the service reports its message. The hooks are reset, so only
// this callback runs.
media_deletion_start();
$GLOBALS['media_deletion_hooks'] = [];
add_action( 'delete_user', static function (): void {
	throw new RuntimeException( 'Member data could not be erased, so the account was not deleted.' );
}, 2, 3 );
$result = ( new IARF_Member_Service() )->admin_delete_user( [ 'id' => 7 ] );
media_deletion_assert( is_wp_error( $result ) && 'delete_failed' === $result->code && 500 === ( $result->data['status'] ?? null ), 'A deletion that the erasure refuses must return a 500 error.' );
media_deletion_assert( is_wp_error( $result ) && 'Member data could not be erased, so the account was not deleted.' === $result->message, 'The error must carry the erasure message.' );
media_deletion_assert( isset( $GLOBALS['media_deletion_users'][7] ), 'A member whose data cannot be erased must stay.' );

media_deletion_start();
$GLOBALS['media_deletion_hooks'] = [];
add_action( 'delete_user', static function (): void {
	throw new RuntimeException( 'Member data could not be erased, so the account was not deleted.' );
}, 2, 3 );
$rejected = ( new IARF_Member_Service() )->admin_reject_user( [ 'id' => 7 ] );
media_deletion_assert( is_wp_error( $rejected ) && 500 === ( $rejected->data['status'] ?? null ), 'Rejecting an applicant whose data cannot be erased must return a 500 error.' );
media_deletion_assert( isset( $GLOBALS['media_deletion_users'][7] ), 'A rejected applicant whose data cannot be erased must stay.' );


echo "Media deletion retention passed ({$GLOBALS['media_deletion_checks']} checks).\n";
