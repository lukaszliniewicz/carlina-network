<?php
/** The main feed reads the groups table only while the BuddyPress Groups component is on. */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
function add_filter( ...$args ) { return true; }
function add_action( ...$args ) { return true; }
function apply_filters( $tag, $value, ...$args ) { return $value; }
function bp_is_active( $component ) { return 'groups' === $component && ! empty( $GLOBALS['bp_groups_on'] ); }
/** As BuddyPress has it: an inactive component has no entry, so its table name is not there to read. */
function buddypress() {
    return (object) array(
        'groups'   => ! empty( $GLOBALS['bp_groups_on'] ) ? (object) array( 'table_name' => 'wp_bp_groups' ) : null,
        'activity' => (object) array( 'table_name_meta' => 'wp_bp_activity_meta' ),
    );
}
final class Stub_WPDB {
    public $prefix = 'wp_';
    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $index = 0;
        return preg_replace_callback(
            '/%[sd]/',
            static function ( $match ) use ( &$index, $args ) {
                $value = $args[ $index++ ];
                return '%s' === $match[0] ? "'" . addslashes( (string) $value ) . "'" : (string) (int) $value;
            },
            $query
        );
    }
}
$GLOBALS['wpdb'] = new Stub_WPDB();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/class-lms-hooks.php';

function feed_groups_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

// The scope the main feed filter sets for a request: no course tags denied, no group the reader belongs to.
$scope = new ReflectionProperty( IARF_LMS_Hooks::class, 'course_activity_visibility_scope' );
$scope->setValue( null, array( 'course_tag_regex' => null, 'denied_course_tag_regex' => '(^|,)course-9(,|$)', 'group_ids' => array() ) );

$GLOBALS['bp_groups_on'] = false;
$join = IARF_LMS_Hooks::join_course_activity_groups( 'JOIN wp_users u ON u.ID = a.user_id' );
feed_groups_check( 'JOIN wp_users u ON u.ID = a.user_id' === $join, 'with Groups off the main feed adds no join to a groups table' );
$visibility = IARF_LMS_Hooks::filter_course_activity_where_conditions( array() )['iarf_lms_course_activity_visibility'];
feed_groups_check( ! str_contains( $visibility, 'g.id' ) && ! str_contains( $visibility, 'g.status' ), 'with Groups off the main feed has no clause on the groups alias' );
feed_groups_check( str_contains( $visibility, "a.component != 'groups'" ), 'with Groups off, group rows stay out of the main feed' );

$GLOBALS['bp_groups_on'] = true;
$join = IARF_LMS_Hooks::join_course_activity_groups( '' );
feed_groups_check( str_contains( $join, 'LEFT JOIN wp_bp_groups g' ), 'with Groups on the main feed joins the groups table' );
$visibility = IARF_LMS_Hooks::filter_course_activity_where_conditions( array() )['iarf_lms_course_activity_visibility'];
feed_groups_check( str_contains( $visibility, 'g.id IS NOT NULL' ), 'with Groups on the main feed keeps its group clause' );

echo "Main feed groups tests passed.\n";
