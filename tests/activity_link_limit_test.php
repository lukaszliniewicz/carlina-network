<?php
/**
 * A member's feed post may carry more than one link, and the site's moderation words still hold it and say so.
 *
 * BuddyPress refuses a post or reply by anyone but an administrator once it counts WordPress's
 * comment link limit in it (two by default). The composer's card for a recommended book holds two
 * addresses on its own, the cover and the link, so ordinary members could not post one.
 *
 * BuddyPress matches the words against the author's number, name, e-mail address, web address, IP address
 * and browser string as well as the text. A post or reply refused for a word is answered 422 with a code of
 * its own, and a reply by e-mail is rejected for good, so the mailbox does not try it again.
 *
 * This loads the Network's real activity hooks, write path, messaging service and reply capability store,
 * and runs BuddyPress 14's checks as they are written: bp_core_check_for_moderation() and
 * bp_core_check_for_disallowed_keys() (bp-core/bp-core-moderation.php), and the two activity checks
 * registered on bp_activity_before_save at priority 2 (bp-activity/bp-activity-filters.php). No BuddyPress
 * runtime is needed.
 */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'IARF_EMAIL_REPLY_CURRENT_DOMAIN', 'iarf.example' );

$GLOBALS['hooks']           = array();
$GLOBALS['actions_running'] = array();
$GLOBALS['super_admins']    = array();
$GLOBALS['saved_id']        = 100;
$GLOBALS['database_down']   = false;
$GLOBALS['options']         = array(
	'comment_max_links' => '2',
	'moderation_keys'   => "forbiddenword\n",
	'disallowed_keys'   => "bannedword\n",
);
$member           = (object) array( 'ID' => 7, 'display_name' => 'Ada Member', 'user_email' => 'ada@example.org', 'user_url' => 'https://example.net/ada' );
$GLOBALS['users'] = array( 7 => $member );

final class WP_Error {
	private array $errors = array();
	private array $data   = array();
	public function __construct( string $code = '', string $message = '', $data = null ) {
		if ( '' !== $code ) {
			$this->add( $code, $message, $data );
		}
	}
	public function add( string $code, string $message, $data = null ): void {
		$this->errors[ $code ][] = $message;
		if ( null !== $data ) {
			$this->data[ $code ] = $data;
		}
	}
	public function get_error_code(): string { return (string) ( array_key_first( $this->errors ) ?? '' ); }
	public function get_error_message(): string { return $this->errors[ $this->get_error_code() ][0] ?? ''; }
	public function get_error_data() { return $this->data[ $this->get_error_code() ] ?? null; }
}
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
function add_filter( string $hook, $callback, int $priority = 10, int $accepted = 1 ): void {
	$GLOBALS['hooks'][ $hook ][ $priority ][] = $callback;
}
function add_action( string $hook, $callback, int $priority = 10, int $accepted = 1 ): void {
	add_filter( $hook, $callback, $priority, $accepted );
}
function remove_filter( string $hook, $callback, int $priority = 10 ): bool { return true; }
function remove_action( string $hook, $callback, int $priority = 10 ): bool { return true; }
/** The callbacks of a hook in the order WordPress runs them: by priority, then by registration. */
function callbacks_for( string $hook ): array {
	$by_priority = $GLOBALS['hooks'][ $hook ] ?? array();
	ksort( $by_priority );
	$ordered = array();
	foreach ( $by_priority as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$ordered[] = $callback;
		}
	}
	return $ordered;
}
function apply_filters( string $hook, $value, ...$args ) {
	foreach ( callbacks_for( $hook ) as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function do_action_ref_array( string $hook, array $args ): void {
	$GLOBALS['actions_running'][] = $hook;
	foreach ( callbacks_for( $hook ) as $callback ) {
		$callback( ...$args );
	}
	array_pop( $GLOBALS['actions_running'] );
}
function doing_action( string $hook ): bool {
	return in_array( $hook, $GLOBALS['actions_running'], true );
}
function get_option( string $name ) {
	$preset = apply_filters( 'pre_option_' . $name, false );
	return false !== $preset ? $preset : ( $GLOBALS['options'][ $name ] ?? '' );
}
function is_super_admin( int $user_id ): bool {
	return in_array( $user_id, $GLOBALS['super_admins'], true );
}
function get_userdata( int $user_id ) {
	return $GLOBALS['users'][ $user_id ] ?? false;
}
function get_current_user_id(): int { return 7; }
function get_transient( string $name ) { return false; }
function set_transient( string $name, $value, int $expiry = 0 ): bool { return true; }
function __( string $text, string $domain = '' ): string { return $text; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function wpautop( $value ): string { return '<p>' . $value . '</p>'; }
function wp_cache_delete( $id, string $group ): bool { return true; }
function buddypress(): object {
	return (object) array( 'activity' => (object) array( 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ) );
}

/** The fields BuddyPress 14 takes from the author and the request, beside the title and the content. */
function author_fields( int $user_id ): array {
	$user   = get_userdata( $user_id );
	$fields = $user ? array( 'author' => $user->display_name, 'email' => $user->user_email, 'url' => $user->user_url ) : array();
	$fields['user_ip'] = preg_replace( '/[^0-9a-fA-F:., ]/', '', $_SERVER['REMOTE_ADDR'] ?? '' );
	$fields['user_ua'] = substr( $_SERVER['HTTP_USER_AGENT'] ?? '', 0, 254 );
	return $fields;
}
/** Whether any field holds a word of the list, in any case and as part of a longer word. */
function holds_listed_word( string $option, array $fields ): bool {
	foreach ( array_filter( array_map( 'trim', explode( "\n", (string) get_option( $option ) ) ) ) as $word ) {
		foreach ( $fields as $value ) {
			if ( preg_match( '#' . preg_quote( $word, '#' ) . '#i', (string) $value ) ) {
				return true;
			}
		}
	}
	return false;
}

/** BuddyPress 14's check: the bypass, the super admin, the link limit, then the word hold. */
function bp_core_check_for_moderation( int $user_id, string $title, string $content, string $error_type = 'bool' ) {
	if ( apply_filters( 'bp_bypass_check_for_moderation', false, $user_id, $title, $content ) ) {
		return true;
	}
	if ( is_super_admin( $user_id ) ) {
		return true;
	}
	$max_links = get_option( 'comment_max_links' );
	if ( ! empty( $max_links ) ) {
		$num_links = (int) preg_match_all( '/(http|ftp|https):\/\/(.+?)([\s\'"])/i', $content, $matches );
		foreach ( $matches[0] as $found_url ) {
			if ( 0 === strpos( $found_url, 'https://iarf.example' ) ) {
				--$num_links;
			}
		}
		if ( $num_links >= (int) $max_links ) {
			return 'bool' === $error_type ? false : new WP_Error( 'bp_moderation_too_many_links', 'You have posted too many links' );
		}
	}
	$fields = array( 'user_id' => $user_id ) + author_fields( $user_id ) + array( 'title' => $title, 'content' => $content );
	if ( holds_listed_word( 'moderation_keys', $fields ) ) {
		return 'bool' === $error_type ? false : new WP_Error( 'bp_moderation_word_match', 'You have posted an inappropriate word.' );
	}
	return true;
}

/** BuddyPress 14's second word list, matched against the same fields less the author's number. */
function bp_core_check_for_disallowed_keys( int $user_id, string $title, string $content, string $error_type = 'bool' ) {
	$fields = author_fields( $user_id ) + array( 'title' => $title, 'content' => $content );
	if ( is_super_admin( $user_id ) || ! holds_listed_word( 'disallowed_keys', $fields ) ) {
		return true;
	}
	return 'bool' === $error_type ? false : new WP_Error( 'bp_moderation_disallowed_key_match', 'You have posted an inappropriate word.' );
}

/** BuddyPress's activity checks, registered as BuddyPress registers them. */
function bp_activity_check_moderation_keys( $activity ): void {
	if ( ! in_array( $activity->type, array( 'activity_comment', 'activity_update' ), true ) ) {
		return;
	}
	$moderate = bp_core_check_for_moderation( (int) $activity->user_id, '', (string) $activity->content, 'wp_error' );
	if ( is_wp_error( $moderate ) ) {
		$activity->errors    = $moderate;
		$activity->component = false;
	}
}
function bp_activity_check_disallowed_keys( $activity ): void {
	if ( ! in_array( $activity->type, array( 'activity_comment', 'activity_update' ), true ) ) {
		return;
	}
	$disallowed = bp_core_check_for_disallowed_keys( (int) $activity->user_id, '', (string) $activity->content, 'wp_error' );
	if ( is_wp_error( $disallowed ) ) {
		$activity->errors    = $disallowed;
		$activity->component = false;
	}
}
add_action( 'bp_activity_before_save', 'bp_activity_check_moderation_keys', 2, 1 );
add_action( 'bp_activity_before_save', 'bp_activity_check_disallowed_keys', 2, 1 );

/** BuddyPress's before-save step: the activity comes back with whatever the checks put on it. */
function checked_activity( array $args ): object {
	$activity = (object) array_merge(
		array( 'id' => null, 'type' => 'activity_update', 'component' => 'activity', 'item_id' => 0, 'secondary_item_id' => 0, 'errors' => new WP_Error() ),
		$args
	);
	do_action_ref_array( 'bp_activity_before_save', array( $activity ) );
	return $activity;
}

/** Whether BuddyPress would save a member's post. */
function save_activity( int $user_id, string $content ): bool {
	return '' === checked_activity( array( 'user_id' => $user_id, 'content' => $content ) )->errors->get_error_code();
}

/** BuddyPress 14's bp_activity_add(): errors come back only for wp_error, and a failed insert leaves no ID. */
function bp_activity_add( array $args ) {
	$activity = checked_activity( $args );
	$explain  = 'wp_error' === ( $args['error_type'] ?? 'bool' );
	if ( $explain && '' !== $activity->errors->get_error_code() ) {
		return $activity->errors;
	}
	if ( empty( $activity->component ) ) {
		return false;
	}
	if ( $GLOBALS['database_down'] ) {
		return $explain ? null : false;
	}
	return ++$GLOBALS['saved_id'];
}

/** BuddyPress 14's bp_activity_new_comment(), which passes on what bp_activity_add() answered. */
function bp_activity_new_comment( array $args ) {
	$id = bp_activity_add(
		array(
			'type'              => 'activity_comment',
			'user_id'           => $args['user_id'],
			'content'           => $args['content'],
			'item_id'           => $args['activity_id'],
			'secondary_item_id' => $args['parent_id'],
			'error_type'        => $args['error_type'] ?? 'bool',
		)
	);
	return null === $id ? new WP_Error( 'comment_failed', 'There was an error posting your reply. Please try again.' ) : $id;
}
function bp_activity_update_meta( $id, string $key, $value ): bool { return true; }

$checks = 0;
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAILED: {$label}\n" );
		exit( 1 );
	}
	++$checks;
};

// What the composer sends (frontend/src/shared/components/PostUpdateModal.tsx, `card`).
$reason = '<p>A clear and generous introduction to the great traditions.</p>';
$book   = $reason
	. '<p><img src="https://books.google.com/books/content?id=G03dwoVvgXYC&amp;printsec=frontcover&amp;img=1" alt="The World\'s Religions" width="120"></p>'
	. '<blockquote><p><strong>Recommended book</strong></p>'
	. '<p><a href="https://books.google.com/books?vid=ISBN9780061763489" target="_blank" rel="noopener noreferrer"><strong>The World\'s Religions</strong></a></p>'
	. '<p>Huston Smith</p></blockquote>';
$video  = $reason
	. '<blockquote><p><strong>Recommended video</strong></p>'
	. '<p><a href="https://www.youtube.com/watch?v=abcdefghijk" target="_blank" rel="noopener noreferrer"><strong>A talk</strong></a></p></blockquote>'
	. '<iframe src="https://www.youtube.com/embed/abcdefghijk" title="A talk"></iframe>';
$links  = '<p>Two reports: <a href="https://example.org/one">the first</a> and <a href="https://example.org/two">the second</a>.</p>';
$plain  = '<p>One link: <a href="https://example.org/one">a report</a>.</p>';
$worded = '<p>A forbiddenword in a post with one link: <a href="https://example.org/one">a report</a>.</p>';

// Before the Network's hooks, BuddyPress refuses the book card and the two links from an ordinary member.
$assert( ! save_activity( 7, $book ), 'Without the Network\'s hooks a member\'s book card is refused' );
$assert( save_activity( 7, $plain ), 'One link is within the limit' );

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/activity-hooks.php';

$assert( ! isset( $GLOBALS['hooks']['bp_bypass_check_for_moderation'] ), 'The Network no longer switches off the whole check' );
$assert( save_activity( 7, $book ), 'A member can post a recommended book with its cover' );
$assert( save_activity( 7, $video ), 'A member can post a recommended video' );
$assert( save_activity( 7, $links ), 'A member can post two links in the feed' );
$assert( get_option( 'comment_max_links' ) === '2', 'The limit reads as before once the save is over' );

$assert( ! save_activity( 7, $worded ), 'A listed word still holds a post with one link' );
$assert( ! save_activity( 7, $book . '<p>forbiddenword</p>' ), 'A listed word still holds a book card' );
$assert( false === bp_core_check_for_moderation( 7, '', $book ), 'Outside a feed save the limit still applies' );
$GLOBALS['super_admins'][] = 1;
$assert( save_activity( 1, $book ), 'An administrator is exempt, as BuddyPress makes them' );
$assert( ! isset( $GLOBALS['hooks']['bp_bypass_check_for_disallowed_keys'] ), 'The disallowed word list still applies' );

// The words are matched against the author and the browser too, as part of a longer word.
foreach ( array(
	'name'           => array( 'display_name' => 'Ada Forbiddenwordsworth' ),
	'e-mail address' => array( 'user_email' => 'ada@forbiddenword.example' ),
	'web address'    => array( 'user_url' => 'https://forbiddenword.example/ada' ),
) as $field => $profile ) {
	$GLOBALS['users'][7] = (object) array_merge( (array) $member, $profile );
	$assert( ! save_activity( 7, $plain ), "A listed word in the author's {$field} holds the post" );
}
$GLOBALS['users'][7]        = $member;
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (forbiddenword)';
$assert( ! save_activity( 7, $plain ), 'A listed word in the browser string holds the post' );
unset( $_SERVER['HTTP_USER_AGENT'] );
$assert( save_activity( 7, $plain ), 'With no listed word in any of them the post is accepted' );

// The site decides: with the filter off, BuddyPress's own limit applies to the feed again, and the words still hold.
add_filter( 'iarf_activity_link_limit_lifted', static fn() => false );
$assert( ! save_activity( 7, $links ), 'With the filter off, two links are refused again' );
$assert( save_activity( 7, $plain ), 'With the filter off, one link is still accepted' );
$assert( ! save_activity( 7, $worded ), 'With the filter off, a listed word still holds a post' );

// The thread that posts and e-mails are replies to, read by the real reply fence and coordinator.
require_once __DIR__ . '/fixtures/activity_mutation_database.php';
$thread       = new ActivityMutationDatabaseState();
$thread->rows = array( 10 => array( 'id' => 10, 'type' => 'activity_update', 'component' => 'activity', 'item_id' => 0, 'secondary_item_id' => 0 ) );
$GLOBALS['wpdb'] = new class( new ActivityMutationDatabase( $thread, 1 ) ) {
	public string $prefix     = 'wp_';
	public string $last_error = '';
	public function __construct( private ActivityMutationDatabase $database ) {}
	public function __call( string $method, array $args ) {
		$result           = $this->database->$method( ...$args );
		$this->last_error = $this->database->last_error;
		return $result;
	}
	public function query( string $sql ): int { return 1; }
};
final class BP_Activity_Activity {
	public int $id           = 0;
	public string $type      = '';
	public string $component = '';
	public int $item_id      = 0;
	public function __construct( int $id ) {
		$row = $GLOBALS['thread']->rows[ $id ] ?? null;
		if ( $row ) {
			$this->id        = $row['id'];
			$this->type      = $row['type'];
			$this->component = $row['component'];
			$this->item_id   = $row['item_id'];
		}
	}
}
final class IARF_Request_Idempotency_Store {
	public static function key_from_request( $request, array $params ): string { return ''; }
}
final class IARF_Course_Tags {
	public static function course_ids( string $tags ): array { return array(); }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-write-operations.php';

/** The real write path, with every check before BuddyPress's save passing. */
final class Activity_Write_Host {
	use IARF_Activity_Write_Operations_Trait;
	private function normalized_activity_request( $request ) { return $request; }
	private function mutation_coordinator() {
		return new class() {
			public function run_for_topic( $group_id, $title, callable $write ) { return $write(); }
			public function run_for_reply( $root_id, $parent_id, callable $write ) { return $write(); }
		};
	}
	private function check_create_activity_permissions( $request ) { return true; }
	private function activity_notification_context( $params ) { return array( 'group_id' => 0, 'topic_title' => '', 'root_activity' => null ); }
	private function resolve_activity_theme( $params, $context ) { return ''; }
	private function validate_activity_notification_policy( $params, $context, $user_id ) { return array( 'requested' => 'none' ); }
	private function validate_group_topic_mentions( $content, $user_id, $group_id, $topic ) { return true; }
	private function activity_idempotency_replay( $user_id, $params ) { return null; }
	private function begin_activity_idempotency( $user_id, $params ) { return null; }
	private function release_activity_idempotency( $claim ) {}
	private function save_allowing_attachment_only_post( bool $allowed, callable $save ) { return $save(); }
}

$host     = new Activity_Write_Host();
$post     = static fn( string $content ) => $host->create_activity_custom(
	array( 'type' => 'activity_update', 'component' => 'activity', 'item_id' => 0, 'title' => '', 'content' => $content, 'attachments' => array(), 'secondary_item_id' => 0 )
);
$reply    = static fn( string $content, int $parent = 10 ) => $host->create_activity_custom(
	array( 'type' => 'activity_comment', 'primary_item_id' => 10, 'secondary_item_id' => $parent, 'title' => '', 'content' => $content, 'attachments' => array() )
);
$answered = static fn( $result, string $code, int $status ): bool => is_wp_error( $result )
	&& $code === $result->get_error_code()
	&& $status === ( $result->get_error_data()['status'] ?? 0 );

// A post or reply the word lists refuse says so.
$held = $post( $worded );
$assert( $answered( $held, 'activity_held_by_site_words', 422 ), 'A post with a listed word is answered 422 with its own code' );
$assert( str_contains( $held->get_error_message(), 'a word that this site does not allow' ), 'The answer says why' );
$assert( $answered( $reply( $worded ), 'activity_held_by_site_words', 422 ), 'A reply with a listed word is answered the same' );
$assert( $answered( $post( '<p>A bannedword.</p>' ), 'activity_held_by_site_words', 422 ), 'The disallowed word list is answered the same' );
$GLOBALS['users'][7] = (object) array_merge( (array) $member, array( 'display_name' => 'Ada Forbiddenwordsworth' ) );
$assert( $answered( $post( $plain ), 'activity_held_by_site_words', 422 ), 'A post held for the author\'s name is answered the same' );
$GLOBALS['users'][7] = $member;

// Every other failure keeps its answer: the link limit, a reply to a vanished reply and a failed insert.
$assert( $answered( $post( $links ), 'create_failed', 500 ), 'A post over the link limit is answered as before' );
$assert( $answered( $reply( $plain, 99 ), 'comment_failed', 500 ), 'A reply the thread fence refuses is answered as before' );
$GLOBALS['database_down'] = true;
$assert( $answered( $post( $plain ), 'create_failed', 500 ), 'A failed insert of a post is answered as before' );
$assert( $answered( $reply( $plain ), 'comment_failed', 500 ), 'A failed insert of a reply is answered as before' );
$GLOBALS['database_down'] = false;

// A reply by e-mail that the word lists refuse is rejected for good. The mailbox stops on 409 in every version of its script.
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-email-reply-capability-store.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';
function iarf_user_can_reply_to_activity( $parent, int $user_id ): bool { return true; }

$capabilities = new class() implements IARF_Email_Reply_Capability_Repository {
	private array $rows = array();
	public function insert( array $row ) {
		$row['id']                = count( $this->rows ) + 1;
		$this->rows[ $row['id'] ] = $row;
		return $row['id'];
	}
	public function find_by_token_hash( string $token_hash ) {
		foreach ( $this->rows as $row ) {
			if ( $row['token_hash'] === $token_hash ) {
				return $row;
			}
		}
		return null;
	}
	public function claim_issued( int $id, string $source_hash, int $now ) {
		if ( 'issued' !== $this->rows[ $id ]['state'] ) {
			return false;
		}
		$this->rows[ $id ] = array_merge( $this->rows[ $id ], array( 'state' => 'processing', 'source_id_hash' => $source_hash, 'processing_at' => $now ) );
		return true;
	}
	public function reclaim_processing( int $id, string $source_hash, int $now, int $lease_before ) { return false; }
	public function finish( int $id, string $source_hash, string $state, string $result_json, int $now ) {
		$this->rows[ $id ] = array_merge( $this->rows[ $id ], array( 'state' => $state, 'result_json' => $result_json ) );
		return true;
	}
	public function release( int $id, string $source_hash, int $now ) {
		$this->rows[ $id ]['state'] = 'issued';
		return true;
	}
	public function expire( int $id, int $now ) { return true; }
	public function cleanup( int $before, int $limit ) { return 0; }
};
$store = new IARF_Email_Reply_Capability_Store( $capabilities );
$GLOBALS['iarf_email_reply_capability_store'] = $store;
$service = new IARF_Messaging_Service();
$address = static fn(): string => $store->issue( 7, 'activity', 10, DAY_IN_SECONDS, $member->user_email );
$mail    = static fn( string $token, string $text ) => $service->handle_inbound_python_reply(
	"reply+{$token}@iarf.example",
	$text,
	'email:' . str_repeat( 'a', 64 ),
	$member->user_email,
	array( 'content_format' => 'plain', 'parser_version' => 'mailbox-v2' )
);

$token = $address();
$assert( $answered( $mail( $token, 'A forbiddenword by e-mail.' ), 'inbound_reply_rejected', 409 ), 'An e-mail reply with a listed word is rejected for good' );
$assert( $answered( $mail( $token, 'A forbiddenword by e-mail.' ), 'inbound_reply_rejected', 409 ), 'The same mail again gets the same stored answer' );
$token = $address();
$GLOBALS['database_down'] = true;
$assert( $answered( $mail( $token, 'Agreed.' ), 'inbound_reply_failed', 500 ), 'A failed insert of an e-mail reply is still tried again' );
$GLOBALS['database_down'] = false;
$posted = $mail( $token, 'Agreed.' );
$assert( ! is_wp_error( $posted ) && 'comment' === $posted['type'], 'The mail tried again is posted' );

echo json_encode( array( 'status' => 'passed', 'checks' => $checks, 'scope' => 'the Network\'s real activity hooks, write path and e-mail reply handler against BuddyPress 14\'s link limit and word hold; no BuddyPress runtime' ), JSON_THROW_ON_ERROR ) . "\n";
