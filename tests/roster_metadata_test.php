<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['iarf_test_options'] = [];
$GLOBALS['iarf_test_option_autoload'] = [];

class WP_Error {
    public $code;
    public $message;
    public $data;

    public function __construct( $code, $message, $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
}

class IARF_Test_WPDB {
    public $prefix = 'wp_';

    public function prepare( $query, ...$args ) {
        foreach ( $args as $arg ) {
            $query = preg_replace( '/%d/', (string) (int) $arg, $query, 1 );
        }
        return $query;
    }

    public function get_row( $query ) {
        if ( strpos( $query, 'id = 19 AND group_id = 29' ) !== false ) {
            return (object) [ 'id' => 19, 'group_id' => 29 ];
        }
        return null;
    }
}

/** What was recorded about the pictures in a description, which open for whoever may read it. */
class IARF_Text_Picture_Service {
    const IN_GROUP = 'text_in_group';
    public static array $recorded = [];
    public static function record( ...$text ): void { self::$recorded[] = $text; }
}

function iarf_activity_inline_attachment_ids( $html ) { return [ 7 ]; }

class IARF_Events_Repository {
    public static function group_roster_record( $group_id, $roster_id ) {
        return (int) $group_id === 29 && (int) $roster_id === 19
            ? (object) [ 'id' => 19, 'group_id' => 29 ]
            : null;
    }
}

function wp_kses_post( $value ) {
    $value = preg_replace( '/<script\b[^>]*>.*?<\/script>/is', '', (string) $value );
    $value = preg_replace( '/\s+href=(["\'])javascript:.*?\1/i', '', $value );
    return strip_tags( $value, '<p><br><strong><em><a><ul><ol><li><h2><h3><blockquote><img>' );
}

function wp_strip_all_tags( $value ) {
    return strip_tags( (string) $value );
}

function get_option( $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['iarf_test_options'] ) ? $GLOBALS['iarf_test_options'][$name] : $default;
}

function add_option( $name, $value, $deprecated = '', $autoload = true ) {
    $GLOBALS['iarf_test_options'][$name] = $value;
    $GLOBALS['iarf_test_option_autoload'][$name] = $autoload;
    return true;
}

function update_option( $name, $value, $autoload = null ) {
    $GLOBALS['iarf_test_options'][$name] = $value;
    if ( $autoload !== null ) $GLOBALS['iarf_test_option_autoload'][$name] = $autoload;
    return true;
}

function delete_option( $name ) {
    unset( $GLOBALS['iarf_test_options'][$name], $GLOBALS['iarf_test_option_autoload'][$name] );
    return true;
}

function assert_roster_metadata( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Roster metadata test failed: {$message}\n" );
        exit( 1 );
    }
}

$GLOBALS['iarf_test_user'] = [ 'id' => 0, 'site_admin' => false, 'group_admins' => [], 'group_mods' => [] ];

function get_current_user_id() {
    return (int) $GLOBALS['iarf_test_user']['id'];
}

function current_user_can( $capability ) {
    return $capability === 'manage_options' && $GLOBALS['iarf_test_user']['site_admin'];
}

function groups_is_user_admin( $user_id, $group_id ) {
    return (int) $user_id === (int) $GLOBALS['iarf_test_user']['id'] && in_array( (int) $group_id, $GLOBALS['iarf_test_user']['group_admins'], true );
}

function groups_is_user_mod( $user_id, $group_id ) {
    return (int) $user_id === (int) $GLOBALS['iarf_test_user']['id'] && in_array( (int) $group_id, $GLOBALS['iarf_test_user']['group_mods'], true );
}

$GLOBALS['wpdb'] = new IARF_Test_WPDB();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

$service = new IARF_Group_Service();
$empty = $service->get_roster_metadata( 29, 19 );
assert_roster_metadata( $empty['description'] === '', 'new roster metadata must have an empty description' );

$saved = $service->update_roster_metadata(
    29,
    19,
    '<p>A <strong>weekly</strong> <a href="https://example.test/digest">digest</a>.</p><script>alert(1)</script><p><a href="javascript:alert(2)">Unsafe</a></p>'
);
assert_roster_metadata( strpos( $saved['description'], '<strong>weekly</strong>' ) !== false, 'basic rich formatting must be retained' );
assert_roster_metadata( strpos( $saved['description'], 'href="https://example.test/digest"' ) !== false, 'safe links must be retained' );
assert_roster_metadata( strpos( $saved['description'], '<script' ) === false, 'scripts must be stripped' );
assert_roster_metadata( strpos( $saved['description'], 'javascript:' ) === false, 'unsafe link protocols must be stripped' );
assert_roster_metadata(
    $GLOBALS['iarf_test_option_autoload']['iarf_network_roster_description_19'] === false,
    'per-roster metadata must not autoload on unrelated requests'
);
assert_roster_metadata(
    $service->get_roster_metadata( 29, 19 )['description'] === $saved['description'],
    'saved rich descriptions must be readable'
);

$wrong_group = $service->get_roster_metadata( 15, 19 );
assert_roster_metadata( $wrong_group instanceof WP_Error && $wrong_group->code === 'roster_not_found', 'metadata must be scoped to the roster owner group' );

$service->update_roster_metadata( 29, 19, '<p></p>' );
if ( [ 'text_in_group', 29, [ 7 ], 0, 'roster', 19 ] !== end( IARF_Text_Picture_Service::$recorded ) || 2 !== count( IARF_Text_Picture_Service::$recorded ) ) {
    fwrite( STDERR, "The pictures of a roster description are recorded with each save.\n" );
    exit( 1 );
}
assert_roster_metadata( ! isset( $GLOBALS['iarf_test_options']['iarf_network_roster_description_19'] ), 'clearing a description must remove its option' );

$as_user = static function ( array $user ) use ( $service ) {
    $GLOBALS['iarf_test_user'] = array_merge( [ 'id' => 0, 'site_admin' => false, 'group_admins' => [], 'group_mods' => [] ], $user );
    return $service->get_roster_metadata( 29, 19 )['can_manage'];
};
assert_roster_metadata( $as_user( [ 'id' => 0 ] ) === false, 'a visitor may not generate periods' );
assert_roster_metadata( $as_user( [ 'id' => 7 ] ) === false, 'an ordinary member may not generate periods' );
assert_roster_metadata( $as_user( [ 'id' => 8, 'group_admins' => [ 29 ] ] ) === true, 'a group administrator may generate periods' );
assert_roster_metadata( $as_user( [ 'id' => 9, 'group_mods' => [ 29 ] ] ) === true, 'a group moderator may generate periods' );
assert_roster_metadata( $as_user( [ 'id' => 10, 'group_admins' => [ 15 ] ] ) === false, 'an administrator of another group may not generate periods here' );
assert_roster_metadata( $as_user( [ 'id' => 11, 'site_admin' => true ] ) === true, 'a site administrator may generate periods' );
$as_user( [ 'id' => 8, 'group_admins' => [ 29 ] ] );
assert_roster_metadata(
    $service->update_roster_metadata( 29, 19, '<p>Shifts</p>' )['can_manage'] === true,
    'saving a description returns the same flag as reading it'
);

echo "Roster metadata test passed.\n";
