<?php
/**
 * DELETE /iarf/v1/topics: the route policy, the permission callback and the
 * handler must read the same group from the same request.
 *
 * Every request here is a real WP_REST_Request from WordPress core (7.1.3 is
 * cached at ~/.cache/iarf-wp-core/7.1.3, or set WP_CORE_PATH), because the bug
 * lived in the gap between get_param() (JSON, then form, then query string,
 * skipping a null JSON value) and get_json_params().
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.
// phpcs:disable WordPress.WP.AlternativeFunctions -- This standalone fixture has no WordPress filesystem or JSON wrappers.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- A fixture groups its stand-ins.

declare(strict_types=1);

$root       = dirname( __DIR__ );
$core_roots = array_filter(
	array(
		(string) getenv( 'WP_CORE_PATH' ),
		(string) getenv( 'HOME' ) . '/.cache/iarf-wp-core/7.1.3',
		'/var/www/html',
		'/usr/src/wordpress',
	)
);
$core       = '';
foreach ( $core_roots as $candidate ) {
	if ( is_file( rtrim( $candidate, '/' ) . '/wp-includes/rest-api/class-wp-rest-request.php' ) ) {
		$core = rtrim( $candidate, '/' ) . '/wp-includes/';
		break;
	}
}
if ( '' === $core ) {
	fwrite( STDERR, "FAIL topic delete request: no WordPress core found (set WP_CORE_PATH).\n" );
	exit( 1 );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $root . '/' );
}

// Core's own request and error classes, and its hook API, which the request calls.
require_once $core . 'class-wp-error.php';
require_once $core . 'plugin.php';
if ( ! function_exists( 'wp_is_json_media_type' ) ) {
	/**
	 * Core's media-type test, copied because functions.php needs a bootstrapped site.
	 *
	 * @param string $media_type Content type.
	 */
	function wp_is_json_media_type( $media_type ) {
		return 1 === preg_match( '/(^|\s|,)application\/([\w!#\$&\.\+\-\^]+\+)?json(\+oembed)?($|\s|;|,)/i', (string) $media_type );
	}
	/**
	 * Core's JSON decoder.
	 *
	 * @param string $json  JSON.
	 * @param bool   $assoc Associative arrays.
	 */
	function wp_json_decode( $json, $assoc = false ) {
		return json_decode( $json, $assoc );
	}
	/**
	 * Core's error test.
	 *
	 * @param mixed $thing Value.
	 */
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	/**
	 * Pretty permalinks on, as the site runs, so get_params() keeps rest_route out.
	 *
	 * @param string $name Option.
	 */
	function get_option( $name ) {
		return 'permalink_structure' === $name ? '/%postname%/' : false;
	}
	/**
	 * Translation passthrough.
	 *
	 * @param string $text Text.
	 */
	function __( $text ) {
		return $text;
	}
	/**
	 * The title sanitiser, reduced to what these titles need.
	 *
	 * @param string $text Text.
	 */
	function sanitize_text_field( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}
require_once $core . 'rest-api/class-wp-rest-request.php';

$security_path = $root . '/wp-content/plugins/iarf-network/inc/security/';
foreach (
	array(
		'class-policy-action.php',
		'class-access-context.php',
		'class-resource-reference.php',
		'class-policy-decision.php',
		'class-policy-kernel.php',
		'class-service-authentication-context.php',
		'class-policy-repository.php',
	) as $file
) {
	require_once $security_path . $file;
}

// ---- Stand-ins for the site, owned by this test. ----

$GLOBALS['test_user']   = array(
	'id'       => 8,
	'can'      => false,
	'admin_of' => array( 30 ),
);
$GLOBALS['test_deleted'] = array();

function is_user_logged_in() {
	return $GLOBALS['test_user']['id'] > 0;
}
function get_current_user_id() {
	return $GLOBALS['test_user']['id'];
}
function current_user_can( $capability ) {
	return 'manage_options' === $capability && $GLOBALS['test_user']['can'];
}
function groups_is_user_admin( $user_id, $group_id ) {
	return $user_id === $GLOBALS['test_user']['id'] && in_array( (int) $group_id, $GLOBALS['test_user']['admin_of'], true ) ? 1 : false;
}

/** The activity table, in memory: id, topic title, component, item_id, type and hide_sitewide. */
$GLOBALS['test_posts'] = array();
$test_reset_posts      = static function (): void {
	$GLOBALS['test_deleted'] = array();
	$GLOBALS['test_posts']   = array(
		101 => array( 'Water and faith', 'activity', 0 ),
		102 => array( 'Water and faith', 'activity', 0 ),
		103 => array( 'Other sitewide', 'activity', 0 ),
		// A reply to sitewide post 101: BuddyPress files it under 'activity' and copies the topic title.
		104 => array( 'Water and faith', 'activity', 101, 'activity_comment' ),
		// A reply to group post 201, filed under 'activity' with the same title.
		105 => array( 'Water and faith', 'activity', 201, 'activity_comment' ),
		// A sitewide post hidden from the sitewide list, so it is not part of the topic the list shows.
		106 => array( 'Water and faith', 'activity', 0, 'activity_update', 1 ),
		201 => array( 'Water and faith', 'groups', 30 ),
		202 => array( 'Own topic', 'groups', 30 ),
		301 => array( 'Water and faith', 'groups', 31 ),
	);
};
function buddypress() {
	return (object) array(
		'activity' => (object) array(
			'table_name'      => 'bp_activity',
			'table_name_meta' => 'bp_activity_meta',
		),
	);
}
/** As BuddyPress does, deleting a post deletes its own replies with it. */
function bp_activity_delete( array $args ) {
	$id = (int) $args['id'];
	foreach ( $GLOBALS['test_posts'] as $reply_id => $row ) {
		if ( 'activity_comment' === ( $row[3] ?? '' ) && (int) $row[2] === $id ) unset( $GLOBALS['test_posts'][ $reply_id ] );
	}
	unset( $GLOBALS['test_posts'][ $id ] );
	$GLOBALS['test_deleted'][] = $id;
	return true;
}
function iarf_topic_access_delete_topic() {}

$GLOBALS['wpdb'] = new class() {
	public string $prefix = 'wp_';
	/**
	 * Keep the query shape and its arguments.
	 *
	 * @param string $sql  SQL.
	 * @param mixed  ...$args Arguments.
	 */
	public function prepare( $sql, ...$args ) {
		return array( $sql, $args );
	}
	/**
	 * Topic root IDs, as the handler's query selects them.
	 *
	 * @param array $prepared Query and arguments.
	 */
	public function get_col( $prepared ) {
		[ $sql, $args ] = $prepared;
		$group_scope    = str_contains( $sql, "a.component = 'groups'" );
		// The stand-in applies the predicates the handler's query states, and no others.
		$roots_only     = str_contains( $sql, "a.type <> 'activity_comment'" );
		$visible_only   = str_contains( $sql, 'a.hide_sitewide = 0' );
		$ids            = array();
		foreach ( $GLOBALS['test_posts'] as $id => $row ) {
			[ $title, $component, $item_id ] = $row;
			$type   = $row[3] ?? 'activity_update';
			$hidden = (bool) ( $row[4] ?? 0 );
			if ( $title !== $args[0] ) {
				continue;
			}
			if ( $roots_only && 'activity_comment' === $type ) {
				continue;
			}
			if ( $visible_only && $hidden ) {
				continue;
			}
			if ( $group_scope ? ( 'groups' === $component && $item_id === $args[1] ) : 'activity' === $component ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}
	/**
	 * Transaction statements.
	 *
	 * @param mixed $sql SQL.
	 */
	public function query( $sql ) {
		return true;
	}
	/**
	 * Index row removal.
	 *
	 * @param string $table Table.
	 * @param array  $where Where.
	 */
	public function delete( $table, $where ) {
		return 1;
	}
};

/** The coordinator, recording the topic it was asked to lock. */
final class Test_Topic_Coordinator {
	/**
	 * Locked topics.
	 *
	 * @var array<int,array{int,string}>
	 */
	public array $locked = array();
	/**
	 * Lock the topic, then run the work.
	 *
	 * @param mixed    $group_id Group.
	 * @param mixed    $title    Title.
	 * @param callable $callback Work.
	 */
	public function run_for_topic( $group_id, $title, callable $callback ) {
		$this->locked[] = array( (int) $group_id, (string) $title );
		return $callback();
	}
}

require_once $root . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-moderation-subscriptions.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-topic-endpoints.php';

/** The two traits, composed as IARF_Activity_Service composes them. */
final class Test_Activity_Service {
	use IARF_Activity_Moderation_Subscriptions_Trait;
	use IARF_Activity_Topic_Endpoints_Trait;

	/**
	 * Recording coordinator.
	 *
	 * @var Test_Topic_Coordinator
	 */
	public Test_Topic_Coordinator $coordinator;

	public function __construct() {
		$this->coordinator = new Test_Topic_Coordinator();
	}
	/** The coordinator the handler locks through. */
	private function mutation_coordinator() {
		return $this->coordinator;
	}
}

// ---- Assertions. ----

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};
$assert_same     = static function ( mixed $expected, mixed $actual, string $message ) use ( $assert ): void {
	$assert( $expected === $actual, $message );
};

/**
 * A request as a client sends it: a JSON body (or none) and a query string.
 *
 * @param array<string,mixed>|null $json  JSON body; null sends no body.
 * @param array<string,mixed>      $query Query parameters.
 */
$make_request = static function ( ?array $json, array $query = array() ): WP_REST_Request {
	$request = new WP_REST_Request( 'DELETE', '/iarf/v1/topics' );
	if ( null !== $json ) {
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( json_encode( $json, JSON_THROW_ON_ERROR ) );
	}
	$request->set_query_params( $query );
	return $request;
};
$error_status    = static fn( mixed $value ): ?int => $value instanceof WP_Error ? ( $value->get_error_data()['status'] ?? null ) : null;

$failure = null;
try {
	// ---- The shared reading. ----
	$group_of = static fn( WP_REST_Request $request ) => IARF_Topic_Delete_Request::group( $request );
	$title    = 'Water and faith';

	$assert_same( 30, $group_of( $make_request( array( 'title' => $title, 'group_id' => 30 ) ) ), 'JSON-only group_id must be read.' );
	$assert_same( 30, $group_of( $make_request( array( 'title' => $title ), array( 'group_id' => '30' ) ) ), 'Query-only group_id must be read.' );
	$assert_same( 30, $group_of( $make_request( array( 'title' => $title, 'group_id' => 30 ), array( 'group_id' => '30' ) ) ), 'JSON and query that agree must be read.' );
	$assert_same( 0, $group_of( $make_request( array( 'title' => $title ) ) ), 'No group_id means the sitewide scope.' );
	$assert_same( 0, $group_of( $make_request( array( 'title' => $title, 'group_id' => 0 ) ) ), 'group_id 0 means the sitewide scope.' );
	$assert_same( 0, $group_of( $make_request( array( 'title' => $title, 'group_id' => null ) ) ), 'A null JSON group_id with nothing else is the sitewide scope.' );
	$assert_same( 30, $group_of( $make_request( array( 'title' => $title, 'group_id' => '30' ) ) ), 'A numeric string group_id must be read as the number.' );
	$assert_same( 0, $group_of( $make_request( null ) ), 'A request with no body at all is the sitewide scope.' );

	// A null JSON value falls through to the query, exactly as get_param() does,
	// and the helper must follow it so the callback and handler cannot differ.
	$null_json = $make_request( array( 'title' => $title, 'group_id' => null ), array( 'group_id' => '30' ) );
	$assert_same( '30', $null_json->get_param( 'group_id' ), 'Core reads the query string behind a null JSON group_id.' );
	$assert_same( 30, $group_of( $null_json ), 'The helper must read the same group core does.' );

	foreach (
		array(
			'JSON 0 against query 30'  => $make_request( array( 'title' => $title, 'group_id' => 0 ), array( 'group_id' => '30' ) ),
			'JSON 31 against query 30' => $make_request( array( 'title' => $title, 'group_id' => 31 ), array( 'group_id' => '30' ) ),
			'JSON "30" against 31'     => $make_request( array( 'title' => $title, 'group_id' => '30' ), array( 'group_id' => '31' ) ),
		) as $label => $request
	) {
		$assert_same( 400, $error_status( $group_of( $request ) ), "{$label} must be refused with 400." );
		$assert_same( 'topic_group_conflict', $group_of( $request )->get_error_code(), "{$label} must say the groups disagree." );
	}
	foreach (
		array(
			'an array'             => array( 30 ),
			'an object'            => array( 'id' => 30 ),
			'true'                 => true,
			'a negative number'    => -30,
			'a fraction'           => 30.5,
			'trailing text'        => '30abc',
			'an exponent'          => '3e1',
			'a very long number'   => str_repeat( '9', 40 ),
		) as $label => $value
	) {
		$request = $make_request( array( 'title' => $title, 'group_id' => $value ) );
		$assert_same( 'invalid_group_id', $group_of( $request )->get_error_code() ?? '', "JSON group_id as {$label} must be refused, not cast." );
		$assert_same( 400, $error_status( $group_of( $request ) ), "JSON group_id as {$label} must give 400." );
	}
	$assert_same( 400, $error_status( $group_of( $make_request( array( 'title' => $title ), array( 'group_id' => array( '30' ) ) ) ) ), 'A query array group_id (group_id[]=30) must give 400.' );

	// A form-encoded body on a DELETE: core parses it lazily, so a reader that ran
	// first (the permission callback) used to see none of it.
	$make_form_request = static function ( string $body, array $query = array() ): WP_REST_Request {
		$request = new WP_REST_Request( 'DELETE', '/iarf/v1/topics' );
		$request->set_header( 'content-type', 'application/x-www-form-urlencoded' );
		$request->set_body( $body );
		$request->set_query_params( $query );
		return $request;
	};
	$assert_same( 30, $group_of( $make_form_request( 'title=Water&group_id=30' ) ), 'A form-body group_id must be read before anything else has parsed the body.' );
	$assert_same( 'topic_group_conflict', $group_of( $make_form_request( 'title=Water&group_id=31', array( 'group_id' => '30' ) ) )->get_error_code(), 'A form body that disagrees with the query must be refused on the first read.' );
	$assert_same( 'Water', IARF_Topic_Delete_Request::read( $make_form_request( 'title=Water', array( 'group_id' => '30' ) ) )['title'], 'A form-body title must be read first time.' );

	$topic = IARF_Topic_Delete_Request::read( $make_request( array( 'title' => " <b>{$title}</b> ", 'group_id' => 30 ) ) );
	$assert_same( array( 'title' => $title, 'group_id' => 30 ), $topic, 'The title is sanitised and returned with the group.' );
	$assert_same( $title, IARF_Topic_Delete_Request::read( $make_request( null, array( 'title' => $title ) ) )['title'], 'A query-only title must be read.' );
	$assert_same( 'topic_title_conflict', IARF_Topic_Delete_Request::read( $make_request( array( 'title' => $title ), array( 'title' => 'Other sitewide' ) ) )->get_error_code(), 'Two different titles must be refused.' );
	$assert_same( 'invalid_title', IARF_Topic_Delete_Request::read( $make_request( array( 'title' => array( 'x' ) ) ) )->get_error_code(), 'A non-text title must be refused.' );
	$assert_same( array( 'title' => '', 'group_id' => 0 ), IARF_Topic_Delete_Request::read( $make_request( array() ) ), 'No title reads as empty, for the handler to refuse.' );

	// ---- Through the policy repository and kernel. ----
	$inventory = json_decode( (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true, 512, JSON_THROW_ON_ERROR );
	$row       = null;
	foreach ( $inventory['routes'] as $entry ) {
		if ( '/iarf/v1/topics' === $entry['path'] && array( 'DELETE' ) === $entry['methods'] ) {
			$row = $entry;
		}
	}
	$assert( is_array( $row ), 'The topics row must be in the committed inventory.' );

	$kernel     = new IARF_Policy_Kernel();
	$repository = static fn( array $admin_of, bool $site_admin = false, int $user_id = 8 ) => new IARF_Policy_Repository(
		array(
			'current_user_id' => static fn() => $user_id,
			'account_state'   => static fn() => 'approved',
			'capabilities'    => static fn() => $site_admin ? array( 'manage_options' ) : array(),
			'group'           => static fn( int $id ) => array(
				30 => array(
					'exists'     => true,
					'visibility' => 'private',
					'members'    => array( $user_id ),
					'admins'     => in_array( 30, $admin_of, true ) ? array( $user_id ) : array(),
				),
				31 => array(
					'exists'     => true,
					'visibility' => 'public',
					'members'    => array( $user_id ),
					'admins'     => in_array( 31, $admin_of, true ) ? array( $user_id ) : array(),
				),
			)[ $id ] ?? array( 'exists' => false ),
		)
	);
	$decide     = static function ( WP_REST_Request $request, IARF_Policy_Repository $policy ) use ( $kernel, $row ): array {
		[ $actor, $resource ] = $policy->resolve( $request, $row );
		return array( $kernel->decide( $actor, $resource, (string) $row['action'] )->is_allowed(), $resource );
	};

	$group_admin = $repository( array( 30 ) );
	$member      = $repository( array() );
	$site_admin  = $repository( array(), true );

	[ $allowed, $resource ] = $decide( $make_request( array( 'title' => $title, 'group_id' => 30 ) ), $group_admin );
	$assert( $allowed, 'A group admin must delete a topic in their group (JSON group_id).' );
	$assert_same( 30, $resource->int_attribute( 'group_id' ), 'The policy must have resolved group 30.' );
	$assert( $decide( $make_request( array( 'title' => $title ), array( 'group_id' => '30' ) ), $group_admin )[0], 'A group admin must delete in their group (query group_id).' );
	$assert( $decide( $make_request( array( 'title' => $title, 'group_id' => '30' ) ), $group_admin )[0], 'A string "30" in JSON must resolve group 30.' );
	$assert( $decide( $make_request( array( 'title' => $title, 'group_id' => null ), array( 'group_id' => '30' ) ), $group_admin )[0], 'A null JSON group_id behind a query 30 must resolve group 30, as the handler will.' );
	$assert( $decide( $make_request( array( 'title' => $title, 'group_id' => 30 ), array( 'group_id' => '30' ) ), $group_admin )[0], 'Agreeing JSON and query must resolve group 30.' );

	$assert( ! $decide( $make_request( array( 'title' => $title, 'group_id' => 30 ) ), $member )[0], 'A member who is not a group admin must be refused.' );
	$assert( ! $decide( $make_request( array( 'title' => $title, 'group_id' => 31 ) ), $group_admin )[0], 'A group admin must be refused in a group they do not administer.' );
	$assert( ! $decide( $make_request( array( 'title' => $title, 'group_id' => 31 ), array( 'group_id' => '30' ) ), $group_admin )[0], 'Disagreeing JSON and query must be refused for a group admin.' );
	$assert( ! $decide( $make_request( array( 'title' => $title, 'group_id' => 0 ), array( 'group_id' => '30' ) ), $group_admin )[0], 'JSON 0 with query 30 must be refused (the old attack: callback group 0, handler sitewide).' );
	$assert( ! $decide( $make_request( array( 'title' => $title ) ), $group_admin )[0], 'A group admin must not delete a sitewide topic.' );
	$assert( ! $decide( $make_request( array( 'title' => $title, 'group_id' => null ) ), $group_admin )[0], 'A null group_id must not reach a group admin to a sitewide topic.' );
	$assert( ! $decide( $make_request( array( 'title' => $title, 'group_id' => array( 30 ) ) ), $group_admin )[0], 'An array group_id must not resolve the group.' );
	$assert( ! $decide( $make_request( array( 'title' => $title, 'group_id' => -30 ) ), $group_admin )[0], 'A negative group_id must not resolve the group.' );
	$assert( ! $decide( $make_request( array( 'title' => $title, 'group_id' => '30abc' ) ), $group_admin )[0], 'A group_id that merely starts with 30 must not resolve group 30 (an integer cast would).' );
	$assert( $decide( $make_form_request( 'title=Water&group_id=30' ), $group_admin )[0], 'A form-body group_id must resolve group 30.' );
	$assert( ! $decide( $make_request( array( 'title' => $title ) ), $member )[0], 'A member must not delete a sitewide topic.' );

	$assert( $decide( $make_request( array( 'title' => $title ) ), $site_admin )[0], 'A site administrator must keep sitewide topics.' );
	$assert( $decide( $make_request( array( 'title' => $title, 'group_id' => null ) ), $site_admin )[0], 'A site administrator must keep sitewide topics with a null group_id.' );
	$assert( $decide( $make_request( array( 'title' => $title, 'group_id' => 30 ) ), $site_admin )[0], 'A site administrator must delete in any group.' );
	$assert( $decide( $make_request( array( 'title' => $title, 'group_id' => array( 30 ) ) ), $site_admin )[0], 'An unreadable group_id leaves the sitewide collection, so the kernel admits an administrator and the callback answers 400.' );
	$assert( ! $decide( $make_request( array( 'title' => $title, 'group_id' => 32 ) ), $site_admin )[0], 'A group that does not exist is missing, which the kernel denies even to administrators.' );

	// ---- Through the permission callback and the handler. ----
	$reset_user = static function ( bool $can, array $admin_of, int $id = 8 ): void {
		$GLOBALS['test_user'] = array(
			'id'       => $id,
			'can'      => $can,
			'admin_of' => $admin_of,
		);
	};
	$call       = static function ( WP_REST_Request $request ) use ( $test_reset_posts ): array {
		$test_reset_posts();
		$service = new Test_Activity_Service();
		$result  = $service->delete_whole_topic( $request );
		return array( $result, $GLOBALS['test_deleted'], $service->coordinator->locked );
	};

	// The old attack: a group admin of 30, JSON naming a sitewide topic, ?group_id=30.
	$reset_user( false, array( 30 ) );
	[ $result, $deleted, $locked ] = $call( $make_request( array( 'title' => $title ), array( 'group_id' => '30' ) ) );
	$assert_same( array( 201 ), $deleted, 'A group admin with the group only in the query must delete in that group and leave the sitewide posts.' );
	$assert_same( array( array( 30, $title ) ), $locked, 'The coordinator must lock the group the handler deletes in.' );
	$assert_same( 1, $result['deleted'] ?? null, 'The response must count the group posts.' );
	$assert_same( array( 101, 102, 103, 104, 106, 202, 301 ), array_keys( $GLOBALS['test_posts'] ), 'A group delete must take the group topic with its replies and leave every sitewide post and reply.' );

	[ $result, $deleted ] = $call( $make_request( array( 'title' => $title, 'group_id' => null ), array( 'group_id' => '30' ) ) );
	$assert_same( array( 201 ), $deleted, 'A null JSON group_id behind a query 30 must delete in group 30 only.' );

	[ $result, $deleted ] = $call( $make_request( array( 'title' => $title, 'group_id' => 0 ), array( 'group_id' => '30' ) ) );
	$assert_same( array(), $deleted, 'Disagreeing JSON and query must delete nothing.' );
	$assert_same( 400, $error_status( $result ), 'Disagreeing JSON and query must answer 400.' );

	[ $result, $deleted, $locked ] = $call( $make_request( array( 'title' => $title ) ) );
	$assert_same( array(), $deleted, 'A group admin must delete no sitewide topic.' );
	$assert_same( 403, $error_status( $result ), 'A group admin asking for the sitewide scope must get 403.' );
	$assert_same( array( array( 0, $title ) ), $locked, 'The coordinator locks the sitewide topic the request named, then the callback refuses.' );

	[ $result, $deleted ] = $call( $make_request( array( 'title' => $title, 'group_id' => 30 ) ) );
	$assert_same( array( 201 ), $deleted, 'A group admin must delete a topic in their own group.' );
	$assert_same( true, $result['success'] ?? null, 'A group delete must report success.' );

	[ $result, $deleted ] = $call( $make_request( array( 'title' => $title, 'group_id' => 31 ) ) );
	$assert_same( array(), $deleted, 'A group admin must not delete in another group.' );
	$assert_same( 403, $error_status( $result ), 'Another group must answer 403.' );

	foreach ( array( array( 30 ), '[30]' ) as $bad ) {
		[ $result, $deleted, $locked ] = $call( $make_request( array( 'title' => $title, 'group_id' => $bad ) ) );
		$assert_same( array(), $deleted, 'A group_id that is not a whole number must delete nothing.' );
		$assert_same( 400, $error_status( $result ), 'A group_id that is not a whole number must answer 400, not a TypeError.' );
		$assert_same( array(), $locked, 'An unreadable request must not reach the coordinator.' );
	}

	$reset_user( false, array() );
	[ $result, $deleted ] = $call( $make_request( array( 'title' => $title, 'group_id' => 30 ) ) );
	$assert_same( array(), $deleted, 'A member who is not a group admin must delete nothing.' );
	$assert_same( 403, $error_status( $result ), 'A member who is not a group admin must get 403.' );

	$reset_user( true, array() );
	[ $result, $deleted ] = $call( $make_request( array( 'title' => $title ) ) );
	$assert_same( array( 101, 102 ), $deleted, 'A site administrator must delete the sitewide topic and only that.' );
	$assert_same( array( 103, 105, 106, 201, 202, 301 ), array_keys( $GLOBALS['test_posts'] ), 'The sitewide delete must take the visible sitewide roots with their own replies, and leave group replies, hidden posts and every other topic.' );
	[ $result, $deleted ] = $call( $make_request( array( 'title' => $title, 'group_id' => 30 ) ) );
	$assert_same( array( 201 ), $deleted, 'A site administrator must delete in the group named.' );
	[ $result, $deleted ] = $call( $make_request( array( 'title' => $title, 'group_id' => '30' ), array( 'group_id' => '31' ) ) );
	$assert_same( array(), $deleted, 'Even an administrator gets nothing deleted from a request that disagrees with itself.' );
	$assert_same( 400, $error_status( $result ), 'Even an administrator gets 400 from a request that disagrees with itself.' );
	[ $result ] = $call( $make_request( array( 'group_id' => 30 ) ) );
	$assert_same( 400, $error_status( $result ), 'A missing title must answer 400.' );

	// The permission callback alone, as the REST server calls it before the handler.
	$service = new Test_Activity_Service();
	$reset_user( false, array( 30 ) );
	$assert_same( true, $service->can_delete_topic_permissions( $make_request( array( 'title' => $title, 'group_id' => 30 ) ) ), 'The callback must admit a group admin of the named group.' );
	$assert_same( false, $service->can_delete_topic_permissions( $make_request( array( 'title' => $title ) ) ), 'The callback must refuse a group admin for the sitewide scope.' );
	$assert_same( 400, $error_status( $service->can_delete_topic_permissions( $make_request( array( 'title' => $title, 'group_id' => 30 ), array( 'group_id' => '31' ) ) ) ), 'The callback must answer 400 to a contradiction.' );
	$reset_user( false, array( 30 ), 0 );
	$assert_same( false, $service->can_delete_topic_permissions( $make_request( array( 'title' => $title, 'group_id' => 30 ) ) ), 'The callback must refuse a visitor.' );
} catch ( Throwable $error ) {
	$failure = $error;
}

if ( $failure instanceof Throwable ) {
	fwrite( STDERR, 'FAIL topic delete request: ' . $failure->getMessage() . "\n" );
	exit( 1 );
}

echo "PASS topic delete request ({$assertion_count} assertions).\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed CLI-only assertion receipt.
