<?php
/**
 * The subscriber list says what each person subscribed to. A subscriber with no categories has none, and gets nothing
 * by category; the organisers they chose are shown in their own column, so a subscriber who chose only organisers is
 * not taken for one who gets everything.
 */

$root = dirname(__DIR__);
$includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';

$GLOBALS['subscriber_assertions'] = 0;

function subscriber_assert(bool $ok, string $message): void {
    if (!$ok) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
    $GLOBALS['subscriber_assertions']++;
}

// Stand-ins for the WordPress functions the subscriber page calls.
function add_action(...$args) {}
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function sanitize_key($key) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $key)); }

// The rows are stored as the subscribe path writes them: category ids and organiser names, comma-separated.
class IARF_Cal_Database {
    public static function get_all_subscribers() {
        return array(
            (object) array('id' => 1, 'email' => 'organisers-only@example.test', 'categories' => '', 'organisers' => 'Choir,Youth Group', 'timezone' => 'Europe/Warsaw', 'status' => 'active', 'created_at' => '2026-11-02 10:00:00'),
            (object) array('id' => 2, 'email' => 'categories-only@example.test', 'categories' => '2,3', 'organisers' => '', 'timezone' => 'UTC', 'status' => 'active', 'created_at' => '2026-11-03 10:00:00'),
            (object) array('id' => 3, 'email' => 'both@example.test', 'categories' => '3', 'organisers' => 'Library', 'timezone' => 'UTC', 'status' => 'active', 'created_at' => '2026-11-04 10:00:00'),
        );
    }

    public static function get_categories() {
        return array(
            (object) array('id' => 2, 'category_name' => 'Worship'),
            (object) array('id' => 3, 'category_name' => 'Youth & Families'),
        );
    }
}

require_once $includes . '/class-iarf-cal-admin.php';

ob_start();
(new IARF_Cal_Admin())->subscribers_page();
$html = (string) ob_get_clean();

/** The cells of the subscriber's row, with their text trimmed. */
function subscriber_cells(string $html, int $id): array {
    if (!preg_match('/<tr data-subscriber-id="' . $id . '">(.*?)<\/tr>/s', $html, $row)) {
        fwrite(STDERR, "FAIL: subscriber $id has no row\n");
        exit(1);
    }
    preg_match_all('/<td>(.*?)<\/td>/s', $row[1], $cells);
    return array_map('trim', $cells[1]);
}

subscriber_assert(!str_contains($html, 'All Categories'), 'no subscriber is shown as subscribed to all categories');
subscriber_assert(str_contains($html, '<th>Subscribed Organisers</th>'), 'the list has a column for the organisers');

// Organisers only: no categories, so the categories say None and the organisers are named.
$cells = subscriber_cells($html, 1);
subscriber_assert('<em>None</em>' === $cells[1], 'a subscriber with no categories is shown as having none');
subscriber_assert('Choir, Youth Group' === $cells[2], 'the organisers of a subscriber are named in their column');

// Categories only: the categories are named, and no organisers are shown as None.
$cells = subscriber_cells($html, 2);
subscriber_assert('Worship, Youth &amp; Families' === $cells[1], 'the categories of a subscriber are named');
subscriber_assert('<em>None</em>' === $cells[2], 'a subscriber with no organisers is shown as having none');

// Both kinds, each in its own column.
$cells = subscriber_cells($html, 3);
subscriber_assert('Youth &amp; Families' === $cells[1] && 'Library' === $cells[2], 'a subscriber to both is shown with each');

echo 'Calendar subscriber list test passed (' . (int) $GLOBALS['subscriber_assertions'] . " assertions).\n";
