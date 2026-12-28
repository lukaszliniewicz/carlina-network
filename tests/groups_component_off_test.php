<?php
/**
 * With the BuddyPress Groups component switched off, the code that reads its members table does not reach
 * for a groups object that is not there. Each part runs a real function over a BuddyPress stand-in whose
 * groups component is null, as BuddyPress leaves it when Groups is off.
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function apply_filters( $tag, $value, ...$args ) { unset( $tag, $args ); return $value; }
function do_action( ...$args ) { return null; }
function __( $text, $domain = 'default' ) { unset( $domain ); return $text; }
function _x( $text, $context, $domain = 'default' ) { unset( $context, $domain ); return $text; }
function absint( $value ) { return abs( (int) $value ); }
function is_multisite() { return false; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function is_wp_error( $value ) { unset( $value ); return false; }

/** Groups off: BuddyPress has no groups object, no group functions and an inactive component. */
function bp_is_active( $component ) { unset( $component ); return false; }
function buddypress() { return $GLOBALS['groups_off_bp']; }
$GLOBALS['groups_off_bp'] = (object) [
    'groups'   => null,
    'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ],
];

/** Prepares like $wpdb and records each statement it is asked to run. */
final class Groups_Off_WPDB {
    public $prefix = 'wp_';
    public $users = 'wp_users';
    public $queries = [];

    public function esc_like( $text ) {
        return addcslashes( (string) $text, '_%\\' );
    }

    public function prepare( $query, ...$args ) {
        if ( isset( $args[0] ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $index = 0;
        return preg_replace_callback( '/%[sdi]/', static function( $match ) use ( &$index, $args ) {
            $value = $args[ $index++ ] ?? '';
            return '%d' === $match[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
        }, (string) $query );
    }

    public function get_col( $query ) {
        $this->queries[] = (string) $query;
        return [];
    }

    public function get_results( $query ) {
        $this->queries[] = (string) $query;
        return [];
    }

    public function get_var( $query ) {
        $this->queries[] = (string) $query;
        return null;
    }

    public function query( $query ) {
        $this->queries[] = (string) $query;
        return 0;
    }
}
$db = new Groups_Off_WPDB();
$GLOBALS['wpdb'] = $db;

/** The activity a group mention sits in. */
final class BP_Activity_Activity {
    public $id = 5;
    public $user_id = 3;
    public $content = 'Hello @group';

    public function __construct( $id = 0 ) {
        unset( $id );
    }
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require $plugin . '/inc/meetings-core.php';
require $plugin . '/inc/localization/class-activity-translation-source.php';
// The watchdog helpers live in delivery.php, which this harness does not load. Stubbed as not queued, they leave each run to its own work.
function iarf_notification_batch_watchdog_start( $hook, $args, $group = 'iarf-notifications' ) { return false; }
function iarf_notification_batch_watchdog_stop( $hook, $args, $group = 'iarf-notifications' ) {}
require $plugin . '/inc/notifications/handlers-mentions.php';

function groups_off_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

// The meeting access rule reads banned members from the members table by its prefixed name.
$rule = iarf_meetings_not_banned_sql( 'p' );
groups_off_check( str_contains( $rule, 'FROM wp_bp_groups_members bm' ), 'the meeting access rule names the members table when Groups is off' );

// The activity translation source joins the groups table under its prefixed name, not an empty one.
$source = new IARF_Activity_Translation_Source( $db );
groups_off_check( in_array( 'wp_bp_groups', $source->transactional_tables(), true ), 'the activity translation source names the groups table when Groups is off' );

// A group mention with Groups off finds no group, so it reads no members and does not fail.
iarf_process_mention_notification( 5, 'group', 7 );
$members_reads = array_filter( $db->queries, static function( $query ) {
    return str_contains( $query, 'bp_groups_members' );
} );
groups_off_check( $members_reads === [], 'a group mention reads no group members when Groups is off' );

echo "Groups component off tests passed.\n";
