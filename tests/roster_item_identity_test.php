<?php
/**
 * A roster item request names only what the caller may set. An id, parent,
 * course or type in the body never reaches an existing row, and an item the
 * caller may not read or manage answers exactly as a missing item does.
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private $data = []
    ) {}

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

final class WP_REST_Response {
    public function __construct( private $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ): void { $this->data = $data; }
    public function get_status(): int { return $this->status; }
    public function set_status( int $status ): void { $this->status = $status; }
}

class WP_REST_Controller {
    protected $namespace = '';
    protected $rest_base = '';
}

final class WP_REST_Server {
    public const READABLE = 'GET';
    public const CREATABLE = 'POST';
    public const EDITABLE = 'POST, PUT, PATCH';
    public const DELETABLE = 'DELETE';
}

/** Request double: the JSON body is read first, then the URL segments. */
final class Roster_Item_Request implements ArrayAccess {
    public function __construct(
        private array $url = [],
        private array $json = []
    ) {}

    public function get_params(): array { return array_merge($this->url, $this->json); }
    public function get_url_params(): array { return $this->url; }
    public function get_header( $name ) { return null; }

    public function get_param( $name ) {
        foreach ( [ $this->json, $this->url ] as $source ) {
            if ( array_key_exists( (string) $name, $source ) ) return $source[ (string) $name ];
        }
        return null;
    }

    public function offsetExists( $offset ): bool { return null !== $this->get_param( $offset ); }
    public function offsetGet( $offset ): mixed { return $this->get_param( $offset ); }
    public function offsetSet( $offset, $value ): void { $this->json[ (string) $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->json[ (string) $offset ] ); }
}

/**
 * In-memory $wpdb for the roster reads and writes this test reaches. It answers
 * the prepared queries by their id predicate, as the real statements would.
 */
final class Roster_Item_WPDB {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public array $rosters = [];
    public array $items = [];
    private int $next_id = 1000;

    public function prepare( $query, ...$args ): string {
        $i = 0;
        return preg_replace_callback('/%[ds]/', static function ($m) use (&$i, $args) {
            $value = $args[$i++] ?? 0;
            return '%d' === $m[0] ? (string) (int) $value : "'" . addslashes((string) $value) . "'";
        }, (string) $query);
    }

    public function get_var( $sql ) {
        if (preg_match('/SELECT group_id FROM \S+iarf_cal_rosters WHERE id = (\d+)/', (string) $sql, $m)) {
            return isset($this->rosters[(int) $m[1]]) ? (string) $this->rosters[(int) $m[1]]->group_id : null;
        }
        return null;
    }

    public function get_row( $sql ) {
        if (preg_match('/WHERE i\.id = (\d+)/', (string) $sql, $m)) {
            return isset($this->items[(int) $m[1]]) ? (object) $this->items[(int) $m[1]] : null;
        }
        if (preg_match('/SELECT \* FROM \S+iarf_cal_rosters WHERE id = (\d+)/', (string) $sql, $m)) {
            return $this->rosters[(int) $m[1]] ?? null;
        }
        return null;
    }

    public function get_results( $sql ) { return []; }
    public function get_col( $sql ) { return []; }

    public function insert( $table, $data ) {
        $id = ++$this->next_id;
        $this->items[$id] = array_merge(
            array('id' => $id, 'parent_id' => 0, 'course_id' => null, 'item_type' => 'single', 'edit_token' => null),
            $data,
            array('id' => $id)
        );
        $this->insert_id = $id;
        return 1;
    }

    public function update( $table, $data, $where ) {
        $id = (int) ($where['id'] ?? 0);
        if (!isset($this->items[$id])) return 0;
        $this->items[$id] = array_merge($this->items[$id], $data);
        return 1;
    }

    public function delete( $table, $where ) {
        $id = (int) ($where['id'] ?? 0);
        if (!isset($this->items[$id])) return 0;
        unset($this->items[$id]);
        return 1;
    }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = 'default' ) { return $text; }
function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
function get_current_user_id(): int { return 7; }
function is_user_logged_in(): bool { return true; }
function current_user_can( $capability ): bool { return false; }
function apply_filters( string $hook, $value, ...$args ) { return $value; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function is_email( $value ): bool { return false !== strpos( (string) $value, '@' ); }
function get_user_by( $field, $value ) { return (object) array( 'display_name' => 'Member', 'user_email' => '' ); }
function groups_get_group( $args ) {
    $groups = [
        30 => (object) [ 'id' => 30, 'status' => 'private' ],
        31 => (object) [ 'id' => 31, 'status' => 'public' ],
    ];
    return $groups[ (int) ( $args['group_id'] ?? 0 ) ] ?? null;
}
// User 7 is a member of group 31 only, and administers nothing.
function groups_is_user_member( $user_id, $group_id ): bool { return 7 === (int) $user_id && 31 === (int) $group_id; }
function groups_is_user_admin( $user_id, $group_id ): bool { return false; }
function groups_is_user_mod( $user_id, $group_id ): bool { return false; }

/** The display projection is a trait this test does not load. */
class IARF_Cal_Helpers {
    public static function prepare_roster_item_for_display( $item ) { return $item; }
}

$GLOBALS['wpdb'] = new Roster_Item_WPDB();
$GLOBALS['wpdb']->rosters = [
    74 => (object) [ 'id' => 74, 'group_id' => 30 ],
    75 => (object) [ 'id' => 75, 'group_id' => 31 ],
];
// 999 belongs to a private group the caller is not in; 500 is the caller's own slot.
$GLOBALS['wpdb']->items = [
    999 => array(
        'id' => 999, 'roster_id' => 74, 'name' => 'Private session', 'notes' => 'Private note',
        'zoom_link' => 'https://zoom.example.test/private', 'participants' => '{"lead":{"email":"lead@example.test"}}',
        'manager_id' => 5, 'created_by' => 5, 'item_type' => 'single', 'parent_id' => 0, 'course_id' => null,
        'timezone' => 'UTC', 'date' => '2027-05-01 18:00:00', 'status' => 'Confirmed', 'edit_token' => null,
    ),
    500 => array(
        'id' => 500, 'roster_id' => 75, 'name' => 'My reader slot', 'notes' => '',
        'zoom_link' => '', 'participants' => '[]',
        'manager_id' => 7, 'created_by' => 7, 'item_type' => 'single', 'parent_id' => 0, 'course_id' => null,
        'timezone' => 'UTC', 'date' => '2027-06-01 18:00:00', 'status' => 'Planned', 'edit_token' => null,
    ),
];

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/helpers.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-roster-operations.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php';

$assertions = 0;
function roster_item_assert(bool $condition, string $message): void {
    global $assertions;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $assertions++;
}

$controller = new IARF_Cal_REST_Roster_Controller();
$db = $GLOBALS['wpdb'];
$foreign_before = $db->items[999];
$own_before = $db->items[500];

/* 1. Creating an item with a foreign id inserts a new item ---------------- */
$count_before = count($db->items);
$response = $controller->create_item(new Roster_Item_Request(
    array('roster_id' => 75),
    array(
        'roster_id' => 75,
        'id' => 999,
        'name' => 'New reader slot',
        'date' => '2027-07-01T18:00',
        'timezone' => 'UTC',
        'status' => 'Planned',
        'parent_id' => 500,
        'course_id' => 500,
        'item_type' => 'course',
    )
));
roster_item_assert(!is_wp_error($response), 'a create with a foreign id must not be an error: ' . (is_wp_error($response) ? $response->get_error_code() : ''));
roster_item_assert(201 === $response->get_status(), 'a create must answer 201');
$created_response = (array) $response->get_data();
$new_id = (int) ($created_response['id'] ?? 0);
roster_item_assert($new_id > 0 && 999 !== $new_id, 'a create must return a new item, not the foreign one');
roster_item_assert($foreign_before === $db->items[999], 'a create with a foreign id must leave that item unchanged');
roster_item_assert($count_before + 1 === count($db->items), 'a create must add exactly one item');

/* 2. Parent, course and type come from the server, not the body ---------- */
$created = $db->items[$new_id];
roster_item_assert(75 === (int) $created['roster_id'], 'the new item must stay in the roster the caller named');
roster_item_assert(0 === (int) $created['parent_id'], 'a create must not take parent_id from the body');
roster_item_assert(null === $created['course_id'], 'a create must not take course_id from the body');
roster_item_assert('single' === $created['item_type'], 'a create must not take item_type from the body');
roster_item_assert(7 === (int) $created['manager_id'], 'the caller must manage the item they create');

/* 3. An update cannot re-link an item it already owns ---------------------- */
$update = $controller->update_item(new Roster_Item_Request(
    array('id' => 500),
    array(
        'name' => 'Renamed reader slot',
        'parent_id' => 999,
        'course_id' => 999,
        'item_type' => 'course',
    )
));
roster_item_assert(!is_wp_error($update), 'an update of the caller\'s own item must succeed: ' . (is_wp_error($update) ? $update->get_error_code() : ''));
$renamed = $db->items[500];
roster_item_assert('Renamed reader slot' === $renamed['name'], 'the update must still change the name');
roster_item_assert(0 === (int) $renamed['parent_id'], 'an update must not take parent_id from the body');
roster_item_assert(null === $renamed['course_id'], 'an update must not take course_id from the body');
roster_item_assert('single' === $renamed['item_type'], 'an update must not take item_type from the body');
roster_item_assert($foreign_before === $db->items[999], 'an update naming a foreign parent must leave that item unchanged');

/* 4. An item the caller may not read answers as a missing item does ------- */
$read_foreign = $controller->check_read_item_permission(new Roster_Item_Request(array('id' => 999)));
$read_missing = $controller->check_read_item_permission(new Roster_Item_Request(array('id' => 123456)));
$answer = static function ($permission, $controller, $id) {
    if (true !== $permission) {
        return $permission;
    }
    return $controller->get_item(new Roster_Item_Request(array('id' => $id)));
};
$foreign_answer = $answer($read_foreign, $controller, 999);
$missing_answer = $answer($read_missing, $controller, 123456);
roster_item_assert(is_wp_error($foreign_answer) && is_wp_error($missing_answer), 'neither a foreign nor a missing item may be readable here');
roster_item_assert($foreign_answer->get_error_code() === $missing_answer->get_error_code(), 'a foreign item must answer with the code a missing item answers');
roster_item_assert(($foreign_answer->get_error_data()['status'] ?? null) === ($missing_answer->get_error_data()['status'] ?? null), 'a foreign item must answer with the status a missing item answers');
roster_item_assert($foreign_answer->get_error_message() === $missing_answer->get_error_message(), 'a foreign item must answer with the message a missing item answers');

/* 5. An item the caller may not manage answers as a missing item does ------ */
$edit_foreign = $controller->check_edit_item_permission(new Roster_Item_Request(array('id' => 999)));
$edit_missing = $controller->check_edit_item_permission(new Roster_Item_Request(array('id' => 123456)));
$update_foreign = $edit_foreign === true ? $controller->update_item(new Roster_Item_Request(array('id' => 999), array('name' => 'Taken'))) : $edit_foreign;
$update_missing = $edit_missing === true ? $controller->update_item(new Roster_Item_Request(array('id' => 123456), array('name' => 'Taken'))) : $edit_missing;
roster_item_assert(is_wp_error($update_foreign) && is_wp_error($update_missing), 'an unmanaged item must not be editable');
roster_item_assert($update_foreign->get_error_code() === $update_missing->get_error_code(), 'an unmanaged item must answer with the code a missing item answers');
roster_item_assert(($update_foreign->get_error_data()['status'] ?? null) === ($update_missing->get_error_data()['status'] ?? null), 'an unmanaged item must answer with the status a missing item answers');
roster_item_assert($foreign_before === $db->items[999], 'a refused edit must leave the foreign item unchanged');

$delete_foreign = $edit_foreign === true ? $controller->delete_item(new Roster_Item_Request(array('id' => 999))) : $edit_foreign;
$delete_missing = $edit_missing === true ? $controller->delete_item(new Roster_Item_Request(array('id' => 123456))) : $edit_missing;
roster_item_assert(is_wp_error($delete_foreign) && is_wp_error($delete_missing), 'an unmanaged item must not be deletable');
roster_item_assert($delete_foreign->get_error_code() === $delete_missing->get_error_code(), 'a delete of an unmanaged item must answer with the code a missing item answers');
roster_item_assert(($delete_foreign->get_error_data()['status'] ?? null) === ($delete_missing->get_error_data()['status'] ?? null), 'a delete of an unmanaged item must answer with the status a missing item answers');
roster_item_assert(isset($db->items[999]), 'a refused delete must keep the foreign item');

echo "Roster item identity test passed ({$assertions} assertions).\n";
