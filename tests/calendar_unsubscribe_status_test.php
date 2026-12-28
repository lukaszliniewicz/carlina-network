<?php
/**
 * The unsubscribe pages answer with the status of their outcome: a confirmation or a success is 200,
 * a link that cannot be used is 400. WordPress sends wp_die() without a status as 500.
 *
 * The calendar bootstrap loads the whole module, so the page helpers are read from that file by their
 * declaration and run as the file declares them; wp_die() is stubbed to report the status it is given.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$bootstrap = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php';

function unsubscribe_status_load_functions(string $file, array $names): void {
    $tokens = token_get_all((string) file_get_contents($file));
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || T_FUNCTION !== $tokens[$i][0]) {
            continue;
        }
        $j = $i + 1;
        while (is_array($tokens[$j]) && T_WHITESPACE === $tokens[$j][0]) {
            $j++;
        }
        $name = is_array($tokens[$j]) ? $tokens[$j][1] : '';
        if (!in_array($name, $names, true)) {
            continue;
        }
        $code = '';
        $depth = 0;
        $opened = false;
        for ($k = $i; $k < $count; $k++) {
            $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            $code .= $text;
            if ('{' === $text) {
                $depth++;
                $opened = true;
            } elseif ('}' === $text && --$depth === 0 && $opened) {
                break;
            }
        }
        eval($code);
    }
}

final class Unsubscribe_Status_Die extends RuntimeException {
    public int $status;

    public function __construct(int $status) {
        parent::__construct('wp_die');
        $this->status = $status;
    }
}

function __($text, $domain = null) {
    return $text;
}

function esc_html__($text, $domain = null) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function home_url($path = '') {
    return 'https://example.test' . $path;
}

function sanitize_text_field($value) {
    return trim((string) $value);
}

function wp_die($message = '', $title = '', $args = array()) {
    // WordPress answers 500 when no status is given; the test reports whatever the code passed.
    throw new Unsubscribe_Status_Die(is_array($args) && isset($args['response']) ? (int) $args['response'] : 500);
}

unsubscribe_status_load_functions($bootstrap, array(
    'iarf_cal_unsubscribe_response_headers',
    'iarf_cal_unsubscribe_escape',
    'iarf_cal_unsubscribe_page',
    'iarf_cal_unsubscribe_request_value',
    'iarf_cal_handle_calendar_unsubscribe_action',
));

function unsubscribe_status_of(callable $page): int {
    try {
        $page();
    } catch (Unsubscribe_Status_Die $die) {
        return $die->status;
    }
    throw new RuntimeException('the page did not end in wp_die()');
}

$assertions = 0;
$check = static function (bool $condition, string $message) use (&$assertions): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $assertions++;
};

$check(200 === unsubscribe_status_of(static function () {
    iarf_cal_unsubscribe_page('Unsubscribed Successfully', 'Done.');
}), 'a success page is answered with 200');

$check(400 === unsubscribe_status_of(static function () {
    iarf_cal_unsubscribe_page('Unsubscribe Failed', 'The link has expired.', '', '', 400);
}), 'a page for a link that cannot be used is answered with 400');

$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = array('iarf_cal_action' => 'unsubscribe');
$_POST = array();
$check(400 === unsubscribe_status_of(static function () {
    iarf_cal_handle_calendar_unsubscribe_action('unsubscribe');
}), 'a link without its token is answered with 400');

echo "Calendar unsubscribe status test passed ({$assertions} assertions).\n";
