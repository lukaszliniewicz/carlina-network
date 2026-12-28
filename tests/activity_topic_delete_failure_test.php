<?php
/**
 * Deleting a whole topic removes all of it or none of it.
 *
 * BuddyPress reports a refused activity deletion by returning false. The delete must then roll back before the
 * topic index and its access grants are touched, and it must say that it failed. The topic delete is the real
 * trait; the database, BuddyPress and the access store are stand-ins that record what they are asked to do.
 */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['topic_delete_assertions'] = 0;
$GLOBALS['topic_delete_failing_ids'] = [];
$GLOBALS['topic_delete_removed'] = [];
$GLOBALS['topic_delete_access_calls'] = 0;

final class WP_Error {
    public function __construct(
        private string $code,
        private string $message = '',
        private array $data = []
    ) {}

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function topic_delete_assert( bool $condition, string $message ): void {
    $GLOBALS['topic_delete_assertions']++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL topic delete: {$message}\n" );
        exit( 1 );
    }
}

function buddypress(): object {
    return (object) [
        'activity' => (object) [
            'table_name'      => 'wp_bp_activity',
            'table_name_meta' => 'wp_bp_activity_meta',
        ],
    ];
}

function bp_activity_delete( array $args ): bool {
    $id = (int) $args['id'];
    if ( in_array( $id, $GLOBALS['topic_delete_failing_ids'], true ) ) {
        return false;
    }
    $GLOBALS['topic_delete_removed'][] = $id;
    return true;
}

function iarf_topic_access_delete_topic( int $group_id, string $topic_title ): bool {
    unset( $group_id, $topic_title );
    $GLOBALS['topic_delete_access_calls']++;
    return true;
}

final class Topic_Delete_Database {
    public string $prefix = 'wp_';
    public array $queries = [];
    public array $deletes = [];

    public function prepare( string $sql, ...$args ): string {
        unset( $args );
        return $sql;
    }

    /** The three roots of the topic, as the query finds them. */
    public function get_col( string $sql ): array {
        unset( $sql );
        return [ 21, 22, 23 ];
    }

    public function query( string $sql ) {
        $this->queries[] = $sql;
        return 1;
    }

    public function delete( string $table, array $where ) {
        unset( $where );
        $this->deletes[] = $table;
        return 1;
    }
}

final class IARF_Topic_Delete_Request {
    public static function read( $request ) {
        unset( $request );
        return [ 'title' => 'Budget review', 'group_id' => 7 ];
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-topic-endpoints.php';

final class Topic_Delete_Harness {
    use IARF_Activity_Topic_Endpoints_Trait;

    private function mutation_coordinator() {
        return new class {
            public function run_for_topic( $group_id, $title, callable $write ) {
                unset( $group_id, $title );
                return $write();
            }
        };
    }

    private function can_delete_topic_permissions( $request ) {
        unset( $request );
        return true;
    }

    public function delete( $request ) {
        return $this->delete_whole_topic( $request );
    }
}

function topic_delete_reset( array $failing_ids ): Topic_Delete_Database {
    $GLOBALS['topic_delete_failing_ids'] = $failing_ids;
    $GLOBALS['topic_delete_removed'] = [];
    $GLOBALS['topic_delete_access_calls'] = 0;
    $GLOBALS['wpdb'] = new Topic_Delete_Database();
    return $GLOBALS['wpdb'];
}

// A refused deletion of one post: the whole topic is rolled back and the admin is told it failed.
$db = topic_delete_reset( [ 22 ] );
$result = ( new Topic_Delete_Harness() )->delete( new stdClass() );

topic_delete_assert( is_wp_error( $result ), 'a refused deletion is reported as an error, not as success' );
topic_delete_assert( 'transaction_failed' === $result->get_error_code(), 'the failure keeps its error code' );
topic_delete_assert( 500 === ( $result->get_error_data()['status'] ?? null ), 'the failure is a server error' );
topic_delete_assert( in_array( 'ROLLBACK', $db->queries, true ), 'the transaction is rolled back' );
topic_delete_assert( ! in_array( 'COMMIT', $db->queries, true ), 'nothing is committed after a refused deletion' );
topic_delete_assert( [] === $db->deletes, 'the topic index is not deleted after a refused deletion' );
topic_delete_assert( 0 === $GLOBALS['topic_delete_access_calls'], 'the access grants are not deleted after a refused deletion' );

// Every post removed: the topic goes, its index row and grants with it, and the count is reported.
$db = topic_delete_reset( [] );
$result = ( new Topic_Delete_Harness() )->delete( new stdClass() );

topic_delete_assert( is_array( $result ) && true === ( $result['success'] ?? false ), 'a complete deletion reports success' );
topic_delete_assert( 3 === ( $result['deleted'] ?? null ), 'the deleted count is the number of posts removed' );
topic_delete_assert( [ 21, 22, 23 ] === $GLOBALS['topic_delete_removed'], 'every post of the topic is removed' );
topic_delete_assert( in_array( 'COMMIT', $db->queries, true ), 'a complete deletion is committed' );
topic_delete_assert( 1 === $GLOBALS['topic_delete_access_calls'], 'the access grants are removed with the topic' );

echo "PASS topic delete removes all of a topic or none ({$GLOBALS['topic_delete_assertions']} assertions)\n";
