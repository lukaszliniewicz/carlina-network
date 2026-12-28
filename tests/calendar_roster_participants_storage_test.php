<?php
/**
 * A signed-in writer's roster participants are stored from the account, not
 * from the request. A role with a user id names a member of the roster's
 * group, and its name and address are the account's own. A role without an
 * account keeps the name and address typed for it.
 *
 * Run with: php tests/calendar_roster_participants_storage_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

$GLOBALS['roster_storage_failures'] = array();
$GLOBALS['roster_storage_passes'] = 0;

function roster_storage_check(bool $condition, string $message): void {
    if ($condition) {
        $GLOBALS['roster_storage_passes']++;
        return;
    }
    $GLOBALS['roster_storage_failures'][] = $message;
}

class WP_Error {
    public string $code;
    public string $message;
    public array $data;

    public function __construct($code = '', $message = '', $data = array()) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = (array) $data;
    }

    public function get_error_code() {
        return $this->code;
    }
}

class WP_REST_Controller {
}

function is_wp_error($value): bool {
    return $value instanceof WP_Error;
}

function __($text, $domain = 'default') {
    unset($domain);
    return $text;
}

function sanitize_text_field($value) {
    return trim(strip_tags((string) $value));
}

function is_email($email) {
    return filter_var((string) $email, FILTER_VALIDATE_EMAIL) ? (string) $email : false;
}

function wp_json_encode($value) {
    return json_encode($value);
}

/** Accounts: 1 and 2 are members of group 10; 9 is not; 3 is a member of nothing. */
function get_userdata($user_id) {
    $accounts = array(
        1 => array('display_name' => 'Ada Member', 'user_email' => 'ada@example.org'),
        2 => array('display_name' => 'Ben Member', 'user_email' => 'ben@example.org'),
        9 => array('display_name' => 'Outsider', 'user_email' => 'outsider@example.org'),
    );
    $user_id = (int) $user_id;
    return isset($accounts[$user_id]) ? (object) array_merge(array('ID' => $user_id), $accounts[$user_id]) : false;
}

function groups_is_user_member($user_id, $group_id): bool {
    return in_array((int) $user_id, array(1, 2), true) && 10 === (int) $group_id;
}

/** Rosters: 3 belongs to group 10, 4 to group 11, 5 to no group. */
class Roster_Storage_Test_DB {
    public string $prefix = 'wp_';

    public function prepare($sql, ...$args) {
        return vsprintf(str_replace('%d', '%s', (string) $sql), array_map('strval', $args));
    }

    public function get_var($sql) {
        if (preg_match('/WHERE id = (\d+)/', (string) $sql, $match)) {
            return array('3' => '10', '4' => '11', '5' => '0')[$match[1]] ?? null;
        }
        return null;
    }
}
$GLOBALS['wpdb'] = new Roster_Storage_Test_DB();

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php';

$controller = (new ReflectionClass('IARF_Cal_REST_Roster_Controller'))->newInstanceWithoutConstructor();
$stores = method_exists($controller, 'writer_participants');
roster_storage_check($stores, 'the roster controller has a step that decides what a writer may store');

/** The roles of a stored result, or none when the writer refused it. */
function roster_storage_roles($stored): array {
    return is_string($stored) ? (json_decode($stored, true) ?: array()) : array();
}

/** Store the participants as a writer sent them, on the given roster, over what the entry stores now. */
function roster_storage_store($controller, array $sent, int $roster_id = 3, string $stored = '') {
    if (!method_exists($controller, 'writer_participants')) {
        return null;
    }
    $method = new ReflectionMethod($controller, 'writer_participants');
    return $method->invoke($controller, json_encode($sent), $roster_id, $stored);
}

$stored = roster_storage_store($controller, array(
    'Coordinator' => array('id' => 1, 'name' => 'Someone typed', 'email' => 'typed@attacker.example'),
));
roster_storage_check(is_string($stored), 'a member of the group is stored');
$roles = json_decode((string) $stored, true) ?: array();
roster_storage_check(1 === ($roles['Coordinator']['id'] ?? null), 'the member keeps the user id');
roster_storage_check('Ada Member' === ($roles['Coordinator']['name'] ?? null), 'the name is the account\'s, not the typed one');
roster_storage_check('ada@example.org' === ($roles['Coordinator']['email'] ?? null), 'the address is the account\'s, never the typed one');

$outsider = roster_storage_store($controller, array('Helper' => array('id' => 9, 'name' => 'Outsider', 'email' => 'o@example.org')));
roster_storage_check(is_wp_error($outsider) && 'rest_invalid_param' === $outsider->get_error_code(), 'a user id outside the roster\'s group is refused');

$missing = roster_storage_store($controller, array('Helper' => array('id' => 99)));
roster_storage_check(is_wp_error($missing), 'a user id with no account is refused');

$other_roster = roster_storage_store($controller, array('Helper' => array('id' => 1)), 4);
roster_storage_check(is_wp_error($other_roster), 'a member of another group is refused for this roster');

$typed = roster_storage_store($controller, array(
    'Guest' => array('name' => ' Typed Guest ', 'email' => 'guest@example.org'),
    'Bad'   => array('name' => 'Bad address', 'email' => 'not-an-address'),
));
$typed_roles = json_decode((string) $typed, true) ?: array();
roster_storage_check(array('name' => 'Typed Guest', 'email' => 'guest@example.org') === ($typed_roles['Guest'] ?? null), 'a role without an account keeps its typed name and address');
roster_storage_check(array('name' => 'Bad address') === ($typed_roles['Bad'] ?? null), 'an address that does not validate is not kept');
roster_storage_check(!isset($typed_roles['Guest']['id']), 'a role without an account has no user id');

$empty = roster_storage_store($controller, array('Open' => null, 'Other' => array()));
roster_storage_check(array() === json_decode((string) $empty, true), 'empty roles stay empty');

$broken = roster_storage_store($controller, array());
roster_storage_check(is_string($broken) && array() === json_decode($broken, true), 'no roles store no people');

$controller_source = (string) file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php');
roster_storage_check(substr_count($controller_source, '$this->writer_participants(') === 2, 'create and update both store writers\' participants through this step');

/* An entry whose person has since left the group stays editable, and a save that sends the whole object back is accepted. */
$former_entry = json_encode(array('Helper' => array('id' => 9, 'name' => 'Outsider', 'email' => 'outsider@example.org')));
$unchanged = roster_storage_store($controller, array('Helper' => array('id' => 9, 'name' => 'Outsider', 'email' => 'outsider@example.org')), 3, $former_entry);
roster_storage_check(is_string($unchanged), 'an unchanged entry whose person has left the group saves');
roster_storage_check(array('id' => 9, 'name' => 'Outsider', 'email' => 'outsider@example.org') === (roster_storage_roles($unchanged)['Helper'] ?? null), 'the former member keeps the role, with the account\'s name and address');

$moved = roster_storage_store($controller, array('Guest' => array('id' => 9, 'name' => 'Typed again', 'email' => 'typed@attacker.example')), 3, json_encode(array('Helper' => array('id' => 9, 'name' => 'Old name', 'email' => 'old@example.org'))));
roster_storage_check(is_string($moved) && array('id' => 9, 'name' => 'Outsider', 'email' => 'outsider@example.org') === (roster_storage_roles($moved)['Guest'] ?? null), 'a former member moved to another role takes the account\'s name and address, not the typed ones');

$gone = roster_storage_store($controller, array('Helper' => array('id' => 77, 'name' => 'Typed', 'email' => 'typed@example.org')), 3, json_encode(array('Helper' => array('id' => 77, 'name' => 'Kept name', 'email' => 'kept@example.org'))));
roster_storage_check(is_string($gone) && array('id' => 77, 'name' => 'Kept name') === (roster_storage_roles($gone)['Helper'] ?? null), 'a person whose account is gone keeps the name stored for it, and no address');

/* A new person who is not a member is refused, while the others on the entry are kept. */
$new_non_member = roster_storage_store($controller, array(
    'Coordinator' => array('id' => 1, 'name' => 'Ada Member', 'email' => 'ada@example.org'),
    'Helper' => array('id' => 9, 'name' => 'Outsider', 'email' => 'outsider@example.org'),
), 3, json_encode(array('Coordinator' => array('id' => 1, 'name' => 'Ada Member', 'email' => 'ada@example.org'))));
roster_storage_check(is_wp_error($new_non_member) && 'rest_invalid_param' === $new_non_member->get_error_code(), 'a new person who is not a member is refused while the others on the entry are kept');

/* A roster without a group has no membership to check: its accounts are accepted, and a user id without an account is not. */
$no_group = roster_storage_store($controller, array('Helper' => array('id' => 9, 'name' => 'Typed', 'email' => 'typed@example.org')), 5);
roster_storage_check(is_string($no_group) && array('id' => 9, 'name' => 'Outsider', 'email' => 'outsider@example.org') === (roster_storage_roles($no_group)['Helper'] ?? null), 'a roster without a group stores an account with the account\'s name and address');
$no_group_missing = roster_storage_store($controller, array('Helper' => array('id' => 99)), 5);
roster_storage_check(is_wp_error($no_group_missing), 'a roster without a group refuses a user id with no account');

roster_storage_check(1 === preg_match('/writer_participants\(\s*\$data\[\'participants\'\],\s*\$existing_item->roster_id,\s*\$existing_item->participants\s*\)/', $controller_source), 'an update checks its participants against the entry as it is stored');

if ($GLOBALS['roster_storage_failures']) {
    foreach ($GLOBALS['roster_storage_failures'] as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    exit(1);
}
echo "Calendar roster participant storage test passed ({$GLOBALS['roster_storage_passes']} checks).\n";
