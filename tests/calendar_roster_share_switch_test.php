<?php
/**
 * A share link of a roster that is switched off answers as not found: the
 * token route, the roster share checks and the contact form all treat it so.
 * The roster of a group that is switched on keeps working.
 *
 * Run with: php tests/calendar_roster_share_switch_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

$GLOBALS['share_switch_failures'] = array();
$GLOBALS['share_switch_passes'] = 0;

function share_switch_check(bool $condition, string $message): void {
    if ($condition) {
        $GLOBALS['share_switch_passes']++;
        return;
    }
    $GLOBALS['share_switch_failures'][] = $message;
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

    public function get_error_data() {
        return $this->data;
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

/** Group 10 has its rosters switched on, group 11 has them switched off. */
function groups_get_groupmeta($group_id, $key, $single = false) {
    unset($single);
    return 'iarf_cal_roster_enabled' === $key ? ($GLOBALS['share_switch']['enabled'][(int) $group_id] ?? '') : '';
}

/** The rosters, by share token. Roster 3 belongs to group 10, roster 4 to group 11. */
final class IARF_Cal_Database {
    public static function get_roster_by_token($token) {
        foreach ($GLOBALS['share_switch']['rosters'] as $roster) {
            if ($roster->share_token === $token) {
                return $roster;
            }
        }
        return null;
    }

    public static function get_roster_share_token($roster_id) {
        foreach ($GLOBALS['share_switch']['rosters'] as $roster) {
            if ((int) $roster->id === (int) $roster_id) {
                return $roster->share_token;
            }
        }
        return null;
    }
}

$GLOBALS['share_switch'] = array(
    'enabled' => array(10 => 1, 11 => ''),
    'rosters' => array(
        3 => (object) array('id' => 3, 'group_id' => 10, 'share_token' => 'open-token'),
        4 => (object) array('id' => 4, 'group_id' => 11, 'share_token' => 'closed-token'),
    ),
);

final class Share_Switch_Request implements ArrayAccess {
    private array $params;

    public function __construct(array $params) {
        $this->params = $params;
    }

    public function get_param($key) {
        return $this->params[$key] ?? null;
    }

    public function get_header($name) {
        unset($name);
        return null;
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

final class Share_Switch_DB {
    public string $prefix = 'wp_';

    public function prepare($sql, ...$args) {
        return vsprintf(str_replace('%d', '%s', (string) $sql), array_map('strval', $args));
    }

    public function get_var($sql) {
        if (preg_match('/WHERE id = (\d+)/', (string) $sql, $match)) {
            foreach ($GLOBALS['share_switch']['rosters'] as $roster) {
                if ((int) $roster->id === (int) $match[1]) {
                    return (string) $roster->group_id;
                }
            }
        }
        return null;
    }
}
$GLOBALS['wpdb'] = new Share_Switch_DB();

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php';

$controller = (new ReflectionClass('IARF_Cal_REST_Roster_Controller'))->newInstanceWithoutConstructor();

$closed = $controller->get_roster_by_token(new Share_Switch_Request(array('token' => 'closed-token')));
share_switch_check(is_wp_error($closed) && 'rest_not_found' === $closed->get_error_code(), 'a share link of a roster that is switched off is not found');
share_switch_check(is_wp_error($closed) && 404 === ($closed->get_error_data()['status'] ?? null), 'and it answers 404');

$matches = new ReflectionMethod($controller, 'roster_token_matches');
share_switch_check(false === $matches->invoke($controller, 4, 'closed-token'), 'a switched-off roster does not match its token for guests');
share_switch_check(true === $matches->invoke($controller, 3, 'open-token'), 'a switched-on roster matches its token');
share_switch_check(false === $matches->invoke($controller, 3, 'closed-token'), 'a token of another roster does not match');

$controller_source = (string) file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php');
share_switch_check(substr_count($controller_source, '$this->roster_is_enabled_for_group(') === 3, 'the token route, the contact form and the token match all read the switch');

if ($GLOBALS['share_switch_failures']) {
    foreach ($GLOBALS['share_switch_failures'] as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    exit(1);
}
echo "Calendar roster share switch test passed ({$GLOBALS['share_switch_passes']} checks).\n";
