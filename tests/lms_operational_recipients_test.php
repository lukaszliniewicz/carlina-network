<?php
/** Course operational notifications reach active course staff who turned them on, without a database. */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

/** Answers the few queries the recipient list makes, filtering staff rows as the SQL says. */
final class Operational_Recipients_Test_Db {
    public string $prefix = 'wp_';
    public string $users = 'wp_users';
    public string $last_error = '';
    /** @var array<int, array<string, int|string>> */
    public array $staff = [];

    public function prepare( string $query, ...$args ) {
        $i = 0;
        return preg_replace_callback( '/%[ds]/', static function ( $m ) use ( &$args, &$i ) {
            $value = $args[ $i++ ] ?? '';
            return '%d' === $m[0] ? (string) (int) $value : "'" . $value . "'";
        }, $query );
    }

    public function get_col( $sql ) {
        $sql = (string) $sql;
        if ( str_contains( $sql, 'iarf_lms_enrollment' ) ) return [ 11, 12 ];
        if ( ! str_contains( $sql, 'iarf_lms_course_staff' ) ) return [];
        $rows = array_filter( $this->staff, static function ( $row ) use ( $sql ) {
            if ( str_contains( $sql, "status = 'active'" ) && 'active' !== $row['status'] ) return false;
            if ( str_contains( $sql, 'receive_notifications = 1' ) && 1 !== $row['receive_notifications'] ) return false;
            return true;
        } );
        return array_column( $rows, 'user_id' );
    }

    public function get_var( $sql ) {
        return str_contains( (string) $sql, 'manager_user_id' ) ? 5 : null;
    }

    public function get_results( $sql, $output = null ) {
        return [];
    }

    public function get_row( $sql, $output = null ) {
        return null;
    }
}

/** No site filter is registered here, so nobody is refused. */
final class IARF_LMS_Access_Policy {
    public static function unrefused_user_ids( $course_id, array $user_ids ): array { return $user_ids; }
}

$GLOBALS['wpdb'] = new Operational_Recipients_Test_Db();
$GLOBALS['wpdb']->staff = [
    [ 'user_id' => 31, 'status' => 'active', 'receive_notifications' => 1 ],
    [ 'user_id' => 32, 'status' => 'active', 'receive_notifications' => 0 ],
    [ 'user_id' => 33, 'status' => 'inactive', 'receive_notifications' => 1 ],
];

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
require_once $root . '/services/class-contributor-service.php';
require_once $root . '/services/class-notification-service.php';

$service = new IARF_LMS_Notification_Service();
$recipients = new ReflectionMethod( $service, 'get_operational_recipient_ids' );
$assertions = 0;
$assert = static function ( bool $condition, string $message ) use ( &$assertions ): void {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
    ++$assertions;
};

$ids = array_map( 'intval', (array) $recipients->invoke( $service, 5 ) );
sort( $ids );
$assert( [ 5, 11, 12, 31 ] === $ids, 'Recipients are the participants, the manager and the active staff who turned notifications on; got ' . implode( ',', $ids ) . '.' );
$assert( ! in_array( 32, $ids, true ), 'Active staff with notifications off are not recipients.' );
$assert( ! in_array( 33, $ids, true ), 'Inactive staff are not recipients, even with notifications on.' );

echo "lms operational recipients test passed ({$assertions} assertions)\n";
