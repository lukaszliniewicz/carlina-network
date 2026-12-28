<?php

// The reader's translation: the English source in these checks.
function esc_attr__( $text, $domain = 'default' ) {
	return (string) $text;
}
function esc_html__( $text, $domain = 'default' ) {
	return (string) $text;
}

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}
/**
 * The wp-admin event lists (All, Archived and Trash) show 50 events a page and reach every event: the list asks the
 * database how many rows its arguments match, then for the rows of the page it shows. A page past the last shows the
 * last one, and a sort header keeps the filter but starts again on page one. The database orders the rows; the list
 * keeps the order it is given and does not sort them again.
 */

$root = dirname(__DIR__);
$includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';

$GLOBALS['paging_assertions'] = 0;

function paging_assert(bool $ok, string $message): void {
    if (!$ok) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
    $GLOBALS['paging_assertions']++;
}

// Stand-ins for the WordPress functions the event lists call. add_query_arg() and remove_query_arg() keep the
// placeholder of paginate_links() as WordPress does; the rest only keep or print their input.
$GLOBALS['paging_request_uri'] = '/wp-admin/admin.php?page=iarf-calendar&tab=all';
$GLOBALS['paging_calls'] = array();
$GLOBALS['paging_events'] = array();

function add_action(...$args) {}
function get_option($name, $default = false) { return $default; }
function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : stripslashes($value); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_key($key) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $key)); }
function absint($value) { return abs((int) $value); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function esc_js($text) { return addslashes((string) $text); }
function wp_trim_words($text, $num_words = 55, $more = null) { return (string) $text; }
function get_user_by(...$args) { return false; }
function submit_button(...$args) {}
function iarf_network_short_name() { return 'IARF'; }

function paging_split_url($url) {
    $parts = explode('?', (string) $url, 2);
    $query = array();
    foreach (explode('&', $parts[1] ?? '') as $pair) {
        if ('' === $pair) {
            continue;
        }
        [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
        $query[$key] = $value;
    }
    return array($parts[0], $query);
}

function paging_join_url($base, array $query) {
    $pairs = array();
    foreach ($query as $key => $value) {
        $pairs[] = $key . '=' . $value;
    }
    return $base . ($pairs ? '?' . implode('&', $pairs) : '');
}

function add_query_arg(...$args) {
    if (is_array($args[0])) {
        $pairs = $args[0];
        $url = $args[1] ?? $GLOBALS['paging_request_uri'];
    } else {
        $pairs = array($args[0] => $args[1]);
        $url = $args[2] ?? $GLOBALS['paging_request_uri'];
    }
    [$base, $query] = paging_split_url($url);
    foreach ($pairs as $key => $value) {
        $query[$key] = $value;
    }
    return paging_join_url($base, $query);
}

function remove_query_arg($key, $url = null) {
    [$base, $query] = paging_split_url($url ?? $GLOBALS['paging_request_uri']);
    unset($query[$key]);
    return paging_join_url($base, $query);
}

function paginate_links($args) {
    $html = '';
    for ($page = 1; $page <= (int) $args['total']; $page++) {
        $html .= (int) $args['current'] === $page
            ? '<span class="page-numbers current">' . $page . '</span>'
            : '<a class="page-numbers" href="' . str_replace('%#%', (string) $page, $args['base']) . '">' . $page . '</a>';
    }
    return $html;
}

class IARF_Cal_Helpers {
    public static function get_event_url($event) {
        return 'https://example.test/event/' . $event->id;
    }
}

// The database stand-in answers with the rows in the order it is given, as the database orders them, and records
// what the list asked for.
class IARF_Cal_Database {
    public static function get_events_with_categories($args = array()) {
        $GLOBALS['paging_calls'][] = $args;
        $status = $args['status'];
        $rows = array_values(array_filter($GLOBALS['paging_events'], static function ($event) use ($status) {
            return is_array($status) ? in_array($event->status, $status, true) : $event->status === $status;
        }));
        if (!empty($args['count_only'])) {
            return count($rows);
        }
        $limit = (int) ($args['limit'] ?? -1);
        return array_slice($rows, (int) ($args['offset'] ?? 0), $limit > 0 ? $limit : null);
    }

    public static function count_events_by_status($status) {
        return count(array_filter($GLOBALS['paging_events'], static fn($event) => $event->status === $status));
    }

    public static function count_pending_events($search = '') {
        return 0;
    }
}

function paging_event(string $status, string $title, int $id): object {
    return (object) array(
        'id' => $id,
        'title' => $title,
        'description' => '',
        'organiser_detail' => 'Organiser',
        'start_date' => '2027-03-01 10:00:00',
        'end_date' => null,
        'all_day' => 0,
        'event_timezone' => 'UTC',
        'highlighted' => 0,
        'recurrence_id' => '',
        'event_type' => 'parent',
        'status' => $status,
    );
}

// 120 approved events in the order the database gives them (upcoming first), and 60 in Trash.
$GLOBALS['paging_events'] = array();
for ($n = 1; $n <= 120; $n++) {
    $GLOBALS['paging_events'][] = paging_event('approved', sprintf('Approved %03d', $n), $n);
}
for ($n = 1; $n <= 60; $n++) {
    $GLOBALS['paging_events'][] = paging_event('trash', sprintf('Trash %02d', $n), 1000 + $n);
}

require_once $includes . '/class-iarf-cal-admin.php';
$admin = new IARF_Cal_Admin();

function paging_show(string $tab, array $get = array(), string $uri = ''): string {
    $_GET = array('page' => 'iarf-calendar', 'tab' => $tab) + $get;
    $GLOBALS['paging_request_uri'] = $uri !== '' ? $uri : '/wp-admin/admin.php?' . http_build_query($_GET);
    $GLOBALS['paging_calls'] = array();
    ob_start();
    $GLOBALS['paging_admin']->admin_page();
    return (string) ob_get_clean();
}
$GLOBALS['paging_admin'] = $admin;

// The All list starts with what is coming: the database is asked for the upcoming-first order, for every event (past
// and upcoming), without highlighted events moved to the top, and the first page of 50 rows.
$html = paging_show('all');
$count_call = $GLOBALS['paging_calls'][0];
$rows_call = $GLOBALS['paging_calls'][1];
paging_assert(!empty($count_call['count_only']) && !array_key_exists('limit', $count_call), 'the count asks for the number of matching events, without a page');
paging_assert('upcoming_first' === $rows_call['orderby'], 'the All list asks for what is coming first by default');
paging_assert(array('approved', 'private') === $rows_call['status'] && null === $rows_call['upcoming'], 'the All list keeps approved and private events, upcoming and past');
paging_assert(false === $rows_call['prioritize_highlighted'], 'the admin lists do not move highlighted events above the date order');
paging_assert(50 === $rows_call['limit'] && 0 === $rows_call['offset'], 'the first page asks for the first 50 rows');
paging_assert(str_contains($html, '<strong>Approved 001</strong>') && str_contains($html, '<strong>Approved 050</strong>'), 'the first page shows its first 50 events');
paging_assert(!str_contains($html, '<strong>Approved 051</strong>'), 'the first page does not show the events after its 50');
paging_assert(str_contains($html, 'paged=2') && str_contains($html, 'paged=3'), 'the list links to the other pages');
paging_assert(str_contains($html, '<span class="page-numbers current">1</span>'), 'the first page is marked as current');

// Page three shows the last twenty, in the order the database gave them.
$html = paging_show('all', array('paged' => '3'));
$rows_call = $GLOBALS['paging_calls'][1];
paging_assert(100 === $rows_call['offset'] && 50 === $rows_call['limit'], 'page three asks for the rows after the first hundred');
paging_assert(str_contains($html, '<strong>Approved 101</strong>') && str_contains($html, '<strong>Approved 120</strong>'), 'page three shows events 101 to 120');
paging_assert(!str_contains($html, '<strong>Approved 100</strong>'), 'page three does not repeat the events of page two');
paging_assert(str_contains($html, '<span class="page-numbers current">3</span>'), 'page three is marked as current');

// A page past the last one shows the last page.
$html = paging_show('all', array('paged' => '9'));
$rows_call = $GLOBALS['paging_calls'][1];
paging_assert(100 === $rows_call['offset'], 'a page past the last one shows the last page');
paging_assert(str_contains($html, '<span class="page-numbers current">3</span>'), 'a page past the last one is marked as the last');

// A sort header keeps the list and its search, and starts again on page one.
$html = paging_show('all', array('paged' => '2', 'orderby' => 'organiser_detail', 'order' => 'ASC'), '/wp-admin/admin.php?page=iarf-calendar&tab=all&paged=2&orderby=organiser_detail&order=ASC');
$rows_call = $GLOBALS['paging_calls'][1];
paging_assert('organiser_detail' === $rows_call['orderby'], 'the Organiser column is passed to the database as a sort order');
paging_assert(str_contains($html, 'tab=all') && str_contains($html, 'orderby=title&order=ASC'), 'a sort header keeps the list and sorts by its own column');
preg_match_all('/<th scope="col"[^>]*><a href="([^"]*)"/', $html, $headers);
paging_assert(4 === count($headers[1]), 'the four sortable headers of the All list are printed');
paging_assert(array() === array_filter($headers[1], static fn($href) => str_contains($href, 'paged=')), 'a sort header starts again on page one');

// Trash: every trashed event can be reached, including the oldest.
$html = paging_show('trash', array('paged' => '2'));
$rows_call = $GLOBALS['paging_calls'][1];
paging_assert('trash' === $rows_call['status'] && 'upcoming_first' === $rows_call['orderby'], 'Trash asks for the trashed events, what is coming first');
paging_assert(50 === $rows_call['offset'] && 50 === $rows_call['limit'], 'page two of Trash asks for rows 51 to 100');
paging_assert(str_contains($html, '<strong>Trash 51</strong>') && str_contains($html, '<strong>Trash 60</strong>'), 'page two of Trash shows the last ten trashed events');
paging_assert(!str_contains($html, '<strong>Trash 50</strong>'), 'page two of Trash does not repeat page one');
paging_assert(str_contains($html, 'paged=1'), 'Trash links back to the first page');

// Archived: an empty list says so and has no page links.
$html = paging_show('archived');
paging_assert(str_contains($html, 'No archived events found.'), 'an empty Archived list says that nothing is there');
paging_assert(!str_contains($html, 'tablenav-pages'), 'an empty list has no page links');

echo 'Calendar admin event paging test passed (' . (int) $GLOBALS['paging_assertions'] . " assertions).\n";
