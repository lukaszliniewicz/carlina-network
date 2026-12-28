<?php
/**
 * The calendar's user search offers approved accounts only, finds names with
 * apostrophes as typed, and searches the login only for administrators.
 *
 * Run with: php tests/calendar_user_search_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

$GLOBALS['user_search_failures'] = array();
$GLOBALS['user_search_passes'] = 0;

function user_search_check(bool $condition, string $message): void {
    if ($condition) {
        $GLOBALS['user_search_passes']++;
        return;
    }
    $GLOBALS['user_search_failures'][] = $message;
}

class WP_REST_Response {
    public $data;
    public int $status;

    public function __construct($data = null, $status = 200) {
        $this->data = $data;
        $this->status = (int) $status;
    }
}

class WP_REST_Server {
    public const READABLE = 'GET';
}

class WP_REST_Controller {
    protected $namespace = 'iarf-cal/v1';
}

final class User_Search_Request implements ArrayAccess {
    private array $params;

    public function __construct(array $params) {
        $this->params = $params;
    }

    public function offsetExists($key): bool {
        return isset($this->params[$key]);
    }

    public function offsetGet($key): mixed {
        return $this->params[$key] ?? null;
    }

    public function offsetSet($key, $value): void {
        $this->params[$key] = $value;
    }

    public function offsetUnset($key): void {
        unset($this->params[$key]);
    }
}

function sanitize_text_field($value) {
    return trim(strip_tags((string) $value));
}

function esc_sql($value) {
    $GLOBALS['user_search']['esc_sql_called'] = true;
    return addslashes((string) $value);
}

function iarf_unapproved_user_ids() {
    return array(5);
}

function current_user_can($capability) {
    return 'manage_options' === $capability && ! empty($GLOBALS['user_search']['admin']);
}

function get_avatar_url($user_id) {
    return 'https://example.test/avatar/' . (int) $user_id;
}

function get_users($args) {
    $GLOBALS['user_search']['args'] = $args;
    return array();
}

$GLOBALS['user_search'] = array('admin' => false);
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-users-controller.php';

$controller = (new ReflectionClass('IARF_Cal_REST_Users_Controller'))->newInstanceWithoutConstructor();

$controller->search_users(new User_Search_Request(array('search' => "O'Brien")));
$args = $GLOBALS['user_search']['args'] ?? array();
user_search_check("*O'Brien*" === ($args['search'] ?? null), 'a name with an apostrophe is searched as typed');
user_search_check(empty($GLOBALS['user_search']['esc_sql_called']), 'the term is not escaped twice');
user_search_check(array(5) === ($args['exclude'] ?? null), 'accounts that are not approved are left out of the results');
user_search_check(array('display_name') === ($args['search_columns'] ?? null), 'a member searches the display name only');

$controller->search_users(new User_Search_Request(array('search' => 'backslash\\term')));
user_search_check('*backslash\\term*' === ($GLOBALS['user_search']['args']['search'] ?? null), 'a backslash is searched as typed');

$GLOBALS['user_search']['admin'] = true;
$controller->search_users(new User_Search_Request(array('search' => 'ada')));
user_search_check(array('display_name', 'user_email', 'user_login') === ($GLOBALS['user_search']['args']['search_columns'] ?? null), 'an administrator also searches the address and the login');

if ($GLOBALS['user_search_failures']) {
    foreach ($GLOBALS['user_search_failures'] as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    exit(1);
}
echo "Calendar user search test passed ({$GLOBALS['user_search_passes']} checks).\n";
