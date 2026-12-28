<?php
/**
 * SQL-backed regressions for dense pages, bulk tags, facets and worship search.
 *
 * SQLite exercises the actual query builder without a WordPress installation
 * or changes to any persistent database. Production MariaDB acceptance remains
 * in tests/integration/worship-calendar-native-integration.php.
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

final class WP_Error {
    public function __construct(public string $code = '', public string $message = '', public array $data = array()) {}
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function __($text, $domain = null) { return $text; }
function add_action(...$args) {}
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function wp_parse_args($args, $defaults) { return array_merge($defaults, $args); }
function get_current_user_id() { return 0; }
function is_user_logged_in() { return ! empty( $GLOBALS['collection_logged_in'] ); }
function current_user_can($capability) { return false; }
function rest_authorization_required_code() { return 401; }
function apply_filters($tag, $value, ...$args) { return 'iarf_cal_worship_source' === $tag ? ($GLOBALS['collection_source'] ?? $value) : $value; }
function get_option($key, $default = false) { return $GLOBALS['collection_options'][$key] ?? $default; }
function iarf_cal_public_cache_key($type, $parts = array()) { return $type . ':' . $GLOBALS['collection_calendar_version'] . ':' . json_encode($parts); }
function iarf_cal_public_cache_get($key) { return is_user_logged_in() ? false : ($GLOBALS['collection_cache'][$key] ?? false); }
function iarf_cal_public_cache_set($key, $value) { if (is_user_logged_in()) { return false; } $GLOBALS['collection_cache'][$key] = $value; return true; }
function iarf_cal_public_cache_ttl() { return 300; }
function iarf_cal_get_public_cache_version() { return $GLOBALS['collection_calendar_version']; }
function get_transient($key) { return $GLOBALS['collection_transients'][$key] ?? false; }
function set_transient($key, $value, $ttl = 0) { unset($ttl); $GLOBALS['collection_transients'][$key] = $value; return true; }

final class Collection_Test_Wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $queries = array();

    public function __construct(public PDO $db) {}

    public function prepare($sql, ...$params) {
        if (1 === count($params) && is_array($params[0])) $params = $params[0];
        $index = 0;
        return preg_replace_callback('/%[ids]/', function ($match) use (&$index, $params) {
            if (!array_key_exists($index, $params)) throw new RuntimeException('Missing SQL parameter.');
            $value = $params[$index++];
            if ('%d' === $match[0]) return (string) (int) $value;
            if ('%i' === $match[0]) return '`' . str_replace('`', '``', (string) $value) . '`';
            return $this->db->quote((string) $value);
        }, $sql);
    }

    public function get_results($sql) {
        $this->queries[] = $sql;
        $this->last_error = '';
        try {
            return $this->db->query($sql)->fetchAll(PDO::FETCH_OBJ);
        } catch (PDOException $error) {
            $this->last_error = $error->getMessage();
            return null;
        }
    }

    public function get_col($sql) {
        $rows = $this->get_results($sql);
        return null === $rows ? null : array_map(static fn($row) => array_values((array) $row)[0], $rows);
    }

    public function get_var($sql) { return $this->get_col($sql)[0] ?? null; }
    public function esc_like($text) { return addcslashes((string) $text, '_%\\'); }
}

set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

function collection_assert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    ++$GLOBALS['collection_checks'];
}

$db = class_exists('Pdo\\Sqlite') ? new Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$register_function = method_exists($db, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
$db->{$register_function}('FIND_IN_SET', static function ($needle, $haystack) {
    if (null === $needle || null === $haystack) return null;
    $position = array_search((string) $needle, explode(',', (string) $haystack), true);
    return false === $position ? 0 : $position + 1;
}, 2);
$GLOBALS['wpdb'] = new Collection_Test_Wpdb($db);
$wpdb = $GLOBALS['wpdb'];
$GLOBALS['collection_checks'] = 0;
$GLOBALS['collection_options'] = array('iarf_cal_worship_category_id' => 5, 'iarf_cal_worship_schema_version' => '1');
$GLOBALS['collection_audience'] = true;
$GLOBALS['collection_source_version'] = 'source-1';
$GLOBALS['collection_calendar_version'] = 'cal-1';
$GLOBALS['collection_cache'] = array();
$GLOBALS['collection_catalogue'] = array(array(
    'member' => array('id' => 10, 'name' => 'Public member'),
    'community' => array('id' => 100, 'name' => 'Public community', 'country' => 'GB', 'entries' => array(
        array('id' => 'live-one', 'type' => 'live_meeting', 'languages' => array('en')),
        array('id' => 'live-two', 'type' => 'live_broadcast', 'languages' => array('en')),
    )),
));
$db->exec("CREATE TABLE wp_iarf_cal_events (
    id INTEGER PRIMARY KEY, title TEXT NOT NULL, description TEXT DEFAULT '',
    status TEXT DEFAULT 'approved',
    category_id INTEGER DEFAULT 5, start_date TEXT DEFAULT '2026-12-06 10:00:00',
    event_type TEXT DEFAULT 'single', recurrence_id TEXT DEFAULT NULL,
    allowed_users TEXT DEFAULT NULL, working_group_id INTEGER DEFAULT 0,
    highlighted INTEGER DEFAULT 0, parent_id INTEGER DEFAULT 0
)");
$db->exec("CREATE TABLE wp_iarf_cal_categories (id INTEGER PRIMARY KEY, category_name TEXT, kind TEXT NOT NULL DEFAULT '')");
$db->exec("INSERT INTO wp_iarf_cal_categories (id, category_name) VALUES (5, 'Service'), (7, 'General')");
$db->exec('CREATE TABLE wp_iarf_cal_tags (id INTEGER PRIMARY KEY, tag_name TEXT)');
$db->exec('CREATE TABLE wp_iarf_cal_event_tags (event_id INTEGER, tag_id INTEGER)');
$db->exec('CREATE TABLE wp_iarf_cal_worship_links (event_id INTEGER, entity_id INTEGER, offering_id TEXT, language_codes TEXT)');
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require_once __DIR__ . '/fixtures/worship_source_stand_in.php';
$GLOBALS['collection_source'] = new Worship_Source_Stand_In(array(
    'current_user_can_view' => static fn() => $GLOBALS['collection_audience'],
    'cache_version' => static fn() => $GLOBALS['collection_source_version'],
    'catalogue' => static fn() => $GLOBALS['collection_catalogue'],
));

$insert_event = $db->prepare('INSERT INTO wp_iarf_cal_events (id, title) VALUES (?, ?)');
foreach (range(130, 1) as $id) $insert_event->execute(array($id, 'Same-time Sunday service'));
foreach (array('ASC', 'DESC') as $direction) {
    foreach (array(17, 50, 73) as $page_size) {
        $ids = array();
        for ($offset = 0; $offset < 130; $offset += $page_size) {
            $rows = IARF_Cal_Database::get_events_with_categories(array(
                'upcoming' => null, 'limit' => $page_size, 'offset' => $offset,
                'order' => $direction, 'prioritize_highlighted' => false,
            ));
            $ids = array_merge($ids, array_map(static fn($row) => (int) $row->id, $rows));
        }
        $expected = 'ASC' === $direction ? range(1, 130) : range(130, 1);
        collection_assert($ids === $expected, 'Equal-time pagination changed order, repeated or skipped an event.');
        // A dated view orders by start date alone, so the index can serve the
        // page; the order must be exactly the same as the undated-last one.
        $ids = array();
        for ($offset = 0; $offset < 130; $offset += $page_size) {
            $rows = IARF_Cal_Database::get_events_with_categories(array(
                'upcoming' => null, 'limit' => $page_size, 'offset' => $offset,
                'order' => $direction, 'prioritize_highlighted' => false, 'requires_start_date' => true,
            ));
            $ids = array_merge($ids, array_map(static fn($row) => (int) $row->id, $rows));
        }
        collection_assert($ids === $expected, 'Dated-view pagination changed order, repeated or skipped an event.');
    }
}
$last_sql = static fn(): string => (string) end($wpdb->queries);
$wpdb->queries = array();
IARF_Cal_Database::get_events_with_categories(array('upcoming' => null, 'limit' => 5, 'prioritize_highlighted' => false, 'requires_start_date' => true));
collection_assert(!str_contains($last_sql(), 'DISTINCT') && str_contains($last_sql(), 'ORDER BY e.start_date ASC, e.id ASC'), 'A dated collection without joins still copied rows for DISTINCT or sorted by the constant undated term.');
IARF_Cal_Database::get_events_with_categories(array('upcoming' => null, 'limit' => 5, 'prioritize_highlighted' => false));
collection_assert(str_contains($last_sql(), "ORDER BY (e.start_date IS NULL) ASC"), 'An undated-capable collection lost its undated-last order.');
IARF_Cal_Database::get_events_with_categories(array('upcoming' => null, 'limit' => 5, 'prioritize_highlighted' => false, 'tags' => array('Music')));
collection_assert(str_contains($last_sql(), 'SELECT DISTINCT e.*'), 'A tag join that can repeat rows lost DISTINCT.');

$db->exec("INSERT INTO wp_iarf_cal_tags VALUES (1, 'Music'), (2, 'Worship'), (3, 'Discussion')");
$db->exec('INSERT INTO wp_iarf_cal_event_tags VALUES (1, 1), (1, 2), (3, 3)');
$wpdb->queries = array();
$tags = IARF_Cal_Database::get_event_tags_for_events(array(1, 2, 2, 0, -5, 3));
collection_assert(1 === count($wpdb->queries), 'A bounded collection made more than one tag query.');
collection_assert(array(1, 2, 3) === array_keys($tags), 'Tag IDs were not deduplicated/validated.');
collection_assert(array('Music', 'Worship') === $tags[1] && array() === $tags[2] && array('Discussion') === $tags[3], 'Bulk tag assignment changed the per-event tags.');
$db->exec('INSERT INTO wp_iarf_cal_event_tags VALUES (2, 3)');
$tags = IARF_Cal_Database::get_event_tags_for_events(array(2));
collection_assert(array('Discussion') === $tags[2], 'A later collection read reused stale tags within the same request.');
$wpdb->queries = array();
collection_assert(array() === IARF_Cal_Database::get_event_tags_for_events(array(0, -1)), 'Invalid-only IDs must return no tag map.');
collection_assert(array() === $wpdb->queries, 'An empty tag collection queried the database.');
$wpdb->queries = array();
$tags = IARF_Cal_Database::get_event_tags_for_events(range(1, 501));
collection_assert(501 === count($tags) && 2 === count($wpdb->queries), 'Large child-session sets must use bounded chunks.');

$insert_link = $db->prepare('INSERT INTO wp_iarf_cal_worship_links VALUES (?, ?, ?, ?)');
$fixtures = array(
    201 => array(array(), 100, 'live-one', 'fr'),
    202 => array(array(), 100, 'live-one', ''),
    203 => array(array(), 100, 'live-one', null),
    204 => array(array(), 100, 'orphan', 'zz'),
    205 => array(array('status' => 'private'), 100, 'live-one', 'ja'),
    206 => array(array('allowed_users' => '45'), 100, 'live-one', 'de'),
    207 => array(array('working_group_id' => 99), 100, 'live-one', 'pl'),
    208 => array(array('category_id' => 7), 100, 'live-one', 'ru'),
    209 => array(array('status' => 'pending'), 100, 'live-one', 'es'),
    210 => array(array('start_date' => null), 100, 'live-one', 'it'),
    211 => array(array('event_type' => 'parent'), 100, 'live-one', 'nl'),
    212 => array(array('recurrence_id' => 'series'), 100, 'live-one', 'hu'),
    213 => array(array(), 999, 'unpublished', 'sk'),
    214 => array(array(), 100, 'live-one', 'fr'),
    215 => array(array(), 100, 'live-two', 'cy,fr'),
    216 => array(array('event_type' => 'session', 'parent_id' => 211), 100, 'live-one', 'sv'),
    217 => array(array('start_date' => null), 100, 'live-one', 'pt'),
);
foreach ($fixtures as $id => [$changes, $entity_id, $offering_id, $languages]) {
    $insert_event->execute(array($id, 'Language boundary fixture'));
    foreach ($changes as $field => $value) {
        $db->prepare('UPDATE wp_iarf_cal_events SET ' . $field . ' = ? WHERE id = ?')->execute(array($value, $id));
    }
    $insert_link->execute(array($id, $entity_id, $offering_id, $languages));
}
// An ineligible sibling relation must not be exposed merely because its event
// has another valid link. Language and eligibility must match the same row.
$insert_link->execute(array(214, 100, 'orphan', 'uk'));
$wpdb->queries = array();
$facet = IARF_Cal_Worship_Query::public_language_codes();
collection_assert(array('cy', 'fr', 'hu', 'und') === $facet, 'Language facet leaked an ineligible/private/undated/wrong-category or inherited code, or dropped a dated series occurrence.');
$facet_queries = static fn() => count(array_filter($GLOBALS['wpdb']->queries, static fn($sql) => str_contains($sql, 'SELECT DISTINCT r.entity_id, r.offering_id, r.language_codes')));
collection_assert(1 === $facet_queries(), 'Language facet did not use one DISTINCT query.');
collection_assert($facet === IARF_Cal_Worship_Query::public_language_codes() && 1 === $facet_queries(), 'A warm public facet was not reused.');
$GLOBALS['collection_audience'] = false;
collection_assert(array() === IARF_Cal_Worship_Query::public_language_codes(), 'A cached facet bypassed the audience boundary.');
$GLOBALS['collection_audience'] = true;
collection_assert($facet === IARF_Cal_Worship_Query::public_language_codes(), 'Facet did not recover after audience reopened.');

// A signed-in member reads the same facet. Its copy lives in a transient keyed by the calendar version, the source's
// version and the category, and a closed audience still answers before that copy is read.
$GLOBALS['collection_logged_in'] = true;
$GLOBALS['collection_transients'] = array();
$facet_count_before = $facet_queries();
collection_assert($facet === IARF_Cal_Worship_Query::public_language_codes(), 'A signed-in viewer must get the language facet.');
$facet_count_first = $facet_queries();
collection_assert(1 === $facet_count_first - $facet_count_before, 'A signed-in viewer must read a cold facet with one query.');
collection_assert($facet === IARF_Cal_Worship_Query::public_language_codes() && $facet_count_first === $facet_queries(), 'A signed-in viewer must reuse a warm facet.');
$GLOBALS['collection_audience'] = false;
collection_assert(array() === IARF_Cal_Worship_Query::public_language_codes(), 'A warm facet must not reach a signed-in viewer whose audience is closed.');
$GLOBALS['collection_audience'] = true;
$GLOBALS['collection_calendar_version'] = 'cal-facets-published';
$facet_count_published = $facet_queries();
collection_assert($facet === IARF_Cal_Worship_Query::public_language_codes() && $facet_count_published + 1 === $facet_queries(), 'A published event must make the facet read again.');
$source_version_before = $GLOBALS['collection_source_version'];
$GLOBALS['collection_source_version'] = 'source-facets-changed';
$facet_count_source = $facet_queries();
collection_assert($facet === IARF_Cal_Worship_Query::public_language_codes() && $facet_count_source + 1 === $facet_queries(), 'A changed worship catalogue must make the facet read again.');
$GLOBALS['collection_source_version'] = $source_version_before;
$GLOBALS['collection_logged_in'] = false;
$db->exec("UPDATE wp_iarf_cal_worship_links SET language_codes = 'de' WHERE event_id = 201");
$GLOBALS['collection_calendar_version'] = 'cal-2';
collection_assert(array('cy', 'de', 'fr', 'hu', 'und') === IARF_Cal_Worship_Query::public_language_codes(), 'Calendar cache invalidation left stale override languages.');
array_pop($GLOBALS['collection_catalogue'][0]['community']['entries']);
$GLOBALS['collection_source_version'] = 'source-2';
collection_assert(array('de', 'fr', 'hu', 'und') === IARF_Cal_Worship_Query::public_language_codes(), 'An offering unpublished in the source left a stale language choice.');
$db->exec('UPDATE wp_iarf_cal_worship_links SET language_codes = NULL WHERE event_id = 202');
$GLOBALS['collection_calendar_version'] = 'cal-3';
collection_assert(array('de', 'fr', 'hu') === IARF_Cal_Worship_Query::public_language_codes(), 'Inherited language incorrectly contributed an explicit unknown option.');
$GLOBALS['collection_options']['iarf_cal_worship_category_id'] = 7;
collection_assert(array('ru') === IARF_Cal_Worship_Query::public_language_codes(), 'Category selection reused another category facet.');
$db->exec('DELETE FROM wp_iarf_cal_categories WHERE id = 7');
collection_assert(array() === IARF_Cal_Worship_Query::public_language_codes(), 'A removed category reused a cached public facet.');

// Calendar-specific choices include only communities with actual dated public
// occurrences, with each relation's effective language rather than the whole
// catalogue. These choices remain global across historical and future months.
$GLOBALS['collection_options']['iarf_cal_worship_category_id'] = 5;
$facet_communities = array(
    200 => array('NL', array('ja')),
    300 => array('DE', array('fi')), // Published directory offering, no event.
    400 => array('CZ', array()),
    500 => array('HU', array('hu')),
    600 => array('RO', array('ro')),
    700 => array('FR', array('it')),
    800 => array('IE', array('ga')),
    900 => array('ES', array('es')),
);
foreach ($facet_communities as $id => [$country, $languages]) {
    $GLOBALS['collection_catalogue'][] = array(
        'member' => array('id' => 10, 'name' => 'Public member'),
        'community' => array('id' => $id, 'name' => 'Facet community', 'country' => $country, 'entries' => array(
            array('id' => 'public-offering', 'type' => 'live_meeting', 'languages' => $languages),
        )),
    );
}
$facet_events = array(
    301 => array(200, 'fr', array('start_date' => '2025-01-01 10:00:00')),
    302 => array(400, null, array('start_date' => '2028-01-01 10:00:00')),
    303 => array(500, '', array()),
    304 => array(600, null, array('allowed_users' => '45')),
    305 => array(800, null, array('category_id' => 7)),
    306 => array(900, null, array('start_date' => null)),
);
foreach ($facet_events as $id => [$entity_id, $languages, $changes]) {
    $insert_event->execute(array($id, 'Country and effective language fixture'));
    foreach ($changes as $field => $value) {
        $db->prepare('UPDATE wp_iarf_cal_events SET ' . $field . ' = ? WHERE id = ?')->execute(array($value, $id));
    }
    $insert_link->execute(array($id, $entity_id, 'public-offering', $languages));
}
// A published French community with only an orphan relation on an otherwise
// eligible event must not add its country or language to Calendar choices.
$insert_link->execute(array(214, 700, 'orphan', null));
$GLOBALS['collection_source_version'] = 'source-facets-1';
$GLOBALS['collection_calendar_version'] = 'cal-facets-1';
$wpdb->queries = array();
$facets = IARF_Cal_Worship_Query::public_filter_facets();
collection_assert(array('countries' => array('CZ', 'GB', 'HU', 'NL'), 'languages' => array('de', 'en', 'fr', 'hu', 'und')) === $facets, 'Calendar facets included a directory-only, restricted, orphan, undated, wrong-category or overridden inherited value, or dropped a dated series occurrence.');
collection_assert(1 === $facet_queries(), 'Country and language facets did not share one query.');
collection_assert(array('de', 'fr', 'hu', 'und') === IARF_Cal_Worship_Query::public_language_codes() && 1 === $facet_queries(), 'Compatibility language wrapper changed semantics or performed another query.');
collection_assert($facets === IARF_Cal_Worship_Query::public_filter_facets() && 1 === $facet_queries(), 'Warm global Calendar facets were not reused.');
$GLOBALS['collection_audience'] = false;
$empty_facets = array('countries' => array(), 'languages' => array());
collection_assert($empty_facets === IARF_Cal_Worship_Query::public_filter_facets(), 'Warm Calendar facets bypassed a closed audience.');
$GLOBALS['collection_audience'] = true;
collection_assert($facets === IARF_Cal_Worship_Query::public_filter_facets(), 'Calendar facets did not recover after audience reopened.');
// Geography and inherited-language edits in the source invalidate the same projection.
$GLOBALS['collection_catalogue'][1]['community']['country'] = 'BE';
$GLOBALS['collection_catalogue'][0]['community']['entries'][0]['languages'] = array('cs');
$GLOBALS['collection_source_version'] = 'source-facets-2';
$facets = IARF_Cal_Worship_Query::public_filter_facets();
collection_assert(array('BE', 'CZ', 'GB', 'HU') === $facets['countries'], 'Calendar countries were stale or unsorted after a geography update.');
collection_assert(array('cs', 'de', 'fr', 'hu', 'und') === $facets['languages'], 'Calendar effective inherited languages were stale after a catalogue update.');
$db->exec("UPDATE wp_iarf_cal_events SET status = 'private' WHERE id = 301");
$GLOBALS['collection_calendar_version'] = 'cal-facets-2';
collection_assert(array('CZ', 'GB', 'HU') === IARF_Cal_Worship_Query::public_filter_facets()['countries'], 'Privatizing the last dated occurrence left its country in the Calendar.');
$GLOBALS['collection_catalogue'][4]['community']['entries'] = array();
$GLOBALS['collection_source_version'] = 'source-facets-3';
collection_assert(array('CZ', 'GB') === IARF_Cal_Worship_Query::public_filter_facets()['countries'], 'Unpublishing the last linked offering left its country in the Calendar.');
$GLOBALS['collection_catalogue'][3]['community']['entries'][0]['languages'] = array('sk');
$GLOBALS['collection_source_version'] = 'source-facets-4';
collection_assert(array('cs', 'de', 'fr', 'hu', 'sk') === IARF_Cal_Worship_Query::public_filter_facets()['languages'], 'An inherited empty language was not treated as unknown, or an obsolete unknown choice survived updates.');
$GLOBALS['collection_options']['iarf_cal_worship_schema_version'] = '';
collection_assert($empty_facets === IARF_Cal_Worship_Query::public_filter_facets(), 'Unavailable relation schema reused cached Calendar facets.');

// Worship text search combines public event fields with public catalogue text,
// while country/type/effective language still have to match the same relation.
$GLOBALS['collection_options']['iarf_cal_worship_schema_version'] = '1';
$GLOBALS['collection_source_version'] = 'source-search-1';
$GLOBALS['collection_catalogue'] = array(
    array(
        'member' => array('id' => 10, 'name' => 'QA Worship'),
        'community' => array('id' => 1100, 'name' => 'Canal Fellowship', 'country' => 'NL', 'entries' => array(
            array('id' => 'morning', 'title' => 'Morning chapel', 'type' => 'live_meeting', 'languages' => array('en')),
            array('id' => 'dutch', 'title' => 'Dutch offering', 'type' => 'live_meeting', 'languages' => array('nl')),
            array('id' => 'broadcast', 'title' => 'Broadcast offering', 'type' => 'live_broadcast', 'languages' => array('en')),
        )),
    ),
    array(
        'member' => array('id' => 11, 'name' => 'Other member'),
        'community' => array('id' => 1200, 'name' => 'River Community', 'country' => 'GB', 'entries' => array(
            array('id' => 'river', 'title' => 'River gathering', 'type' => 'live_meeting', 'languages' => array('fr')),
        )),
    ),
);
$search_fixtures = array(
    401 => array('Dutch special service', array(), array(array(1100, 'morning', 'nl'))),
    402 => array('Ordinary dated service', array('description' => 'Join the Dutch special service today.'), array(array(1100, 'morning', 'nl'))),
    403 => array('Ordinary English gathering', array(), array(array(1100, 'morning', null))),
    404 => array('Shared gathering', array(), array(array(1100, 'morning', null), array(1200, 'river', null))),
    405 => array('Dutch special service', array(), array(array(1200, 'river', 'nl'))),
    406 => array('Dutch special service', array('status' => 'private'), array(array(1100, 'morning', 'nl'))),
    407 => array('Dutch special service', array('category_id' => 7), array(array(1100, 'morning', 'nl'))),
    408 => array('Dutch special service', array('allowed_users' => '45'), array(array(1100, 'morning', 'nl'))),
    409 => array('Dutch special service', array('working_group_id' => 99), array(array(1100, 'morning', 'nl'))),
    410 => array('Dutch special service', array('status' => 'pending'), array(array(1100, 'morning', 'nl'))),
    411 => array('Dutch special service', array('start_date' => null), array(array(1100, 'morning', 'nl'))),
    412 => array('Dutch special service', array(), array(array(1100, 'orphan', 'nl'))),
    413 => array('Dutch special service', array(), array()),
    414 => array('Shared inherited offering', array(), array(array(1100, 'morning', null), array(1100, 'dutch', null))),
    415 => array('Shared overridden offering', array(), array(array(1100, 'morning', null), array(1100, 'dutch', 'en'))),
    416 => array('Wildcard 100%_! service', array(), array(array(1100, 'morning', 'nl'))),
    417 => array('Wildcard 100ABZ! service', array(), array(array(1100, 'morning', 'nl'))),
    418 => array("Quotation O'Brien \\ chapel", array(), array(array(1100, 'morning', 'nl'))),
    419 => array('Dutch special service', array(), array(array(1100, 'broadcast', 'nl'))),
    420 => array('Dutch special service', array(), array(array(1100, 'dutch', 'en'))),
    421 => array('Dutch special service', array('start_date' => null), array(array(1100, 'morning', 'nl'))),
    422 => array('Dutch special service', array('event_type' => 'parent'), array(array(1100, 'morning', 'nl'))),
    // A materialised recurring single occurrence is a concrete dated row and
    // must appear exactly like any other dated single event.
    423 => array('Dutch special service', array('recurrence_id' => 'series'), array(array(1100, 'morning', 'nl'))),
    424 => array('Dutch special service', array(), array(array(9999, 'unpublished', 'nl'))),
);
foreach ($search_fixtures as $id => [$title, $changes, $links]) {
    $insert_event->execute(array($id, $title));
    foreach ($changes as $field => $value) {
        $db->prepare('UPDATE wp_iarf_cal_events SET ' . $field . ' = ? WHERE id = ?')->execute(array($value, $id));
    }
    foreach ($links as [$entity_id, $offering_id, $languages]) {
        $insert_link->execute(array($id, $entity_id, $offering_id, $languages));
    }
}
$search_scope = array(
    'worship_country' => 'NL', 'worship_organisation' => 10,
    'worship_type' => 'live_meeting', 'worship_language' => 'nl',
);
$search_ids = static function (string $search, array $overrides = array()) use ($search_scope, $wpdb): array {
    $args = IARF_Cal_Worship_Query::collection_args(array_merge($search_scope, $overrides, array('worship_search' => $search)));
    if (is_wp_error($args)) throw new RuntimeException('Unexpected search error: ' . $args->code);
    $rows = IARF_Cal_Database::get_events_with_categories(array_merge(
        array('upcoming' => null, 'limit' => 1000, 'prioritize_highlighted' => false),
        $args
    ));
    if ('' !== $wpdb->last_error) throw new RuntimeException('Search SQL failed: ' . $wpdb->last_error);
    $ids = array_map(static fn($row) => (int) $row->id, $rows);
    sort($ids, SORT_NUMERIC);
    return $ids;
};
$wpdb->queries = array();
$search_ids('Dutch special service');
$worship_sql = implode("\n", $wpdb->queries);
collection_assert(str_contains($worship_sql, '(r.entity_id, r.offering_id) IN ((') && !str_contains($worship_sql, 'r.entity_id = '), 'The worship link predicate is not one row-value IN list.');
collection_assert(array(401, 402, 423) === $search_ids('Dutch special service'), 'Title/description search missed public events or bypassed audience/category/date/tuple filters.');
collection_assert(array(401, 402, 423) === $search_ids('  <b>Dutch special service</b>  '), 'Event search did not use the normalized worship search.');
collection_assert(array(402) === $search_ids('Join the Dutch'), 'Public description-only search did not match.');
collection_assert(array(401, 402, 414, 416, 417, 418, 423) === $search_ids('QA Worship'), 'Member search lost eligible language overrides or widened the audience.');
collection_assert(array(401, 402, 414, 416, 417, 418, 423) === $search_ids('Canal Fellowship'), 'Community name search did not preserve its public matching links.');
collection_assert(array(401, 402, 416, 417, 418, 423) === $search_ids('Morning chapel'), 'Offering text search incorrectly borrowed a sibling relation language.');
collection_assert(array() === $search_ids('ZZZ no such synthetic worship service ZZZ'), 'A non-matching search returned events.');
collection_assert(array() === $search_ids('River Community', array('worship_language' => 'en')), 'A host on a different country/organisation tuple satisfied the search.');
collection_assert(array() === $search_ids('River Community', array('worship_country' => '', 'worship_organisation' => 0, 'worship_language' => 'en')), 'A matching host borrowed the language of an unrelated linked offering.');
collection_assert(array(415, 420) === $search_ids('Dutch offering', array('worship_language' => 'en')), 'Effective language and search text were not enforced on the same offering link.');
collection_assert(array() === $search_ids('Dutch special service', array('worship_organisation' => 11)), 'A title match bypassed the organisation/country tuple intersection.');
collection_assert(array() === $search_ids('Dutch special service', array('worship_community' => 1100, 'worship_offering' => 'dutch')), 'A title match bypassed the selected offering and its effective language.');
collection_assert(array(405) === $search_ids('Dutch special service', array('worship_country' => 'GB', 'worship_organisation' => 11)), 'An eligible title-only event failed outside the original community.');
collection_assert(array(416) === $search_ids('%_!'), 'Literal percent/underscore/escape search was interpreted as SQL wildcards.');
collection_assert(array(416) === $search_ids('100%'), 'A literal percent search widened the result.');
collection_assert(array(416) === $search_ids('_'), 'A literal underscore search widened the result.');
collection_assert(array(416, 417) === $search_ids('!'), 'An explicit escape character did not match literally.');
collection_assert(array(418) === $search_ids("O'Brien"), 'Quoted public text was not prepared correctly.');
collection_assert(array(418) === $search_ids('\\'), 'A literal backslash was not preserved in public text search.');
collection_assert(array() === $search_ids("' OR 1 = 1 --"), 'SQL-like search text changed the eligibility predicate.');
$GLOBALS['collection_audience'] = false;
collection_assert(is_wp_error(IARF_Cal_Worship_Query::collection_args(array('worship_search' => 'Dutch special service'))), 'Search bypassed a closed audience after a warm catalogue read.');
$GLOBALS['collection_audience'] = true;

foreach ($wpdb->queries as $statement) {
    collection_assert(!preg_match('/\b(?:[A-Za-z_]+\.)?(?:start_date|end_date)\s*(?:=|!=|<>)\s*\'\'|NULLIF\(\s*(?:[A-Za-z_]+\.)?(?:start_date|end_date)\s*,\s*\'\'\s*\)/', $statement), 'A collection statement compares a date column with an empty string.');
}

echo 'Calendar collection SQL behavior passed (' . $GLOBALS['collection_checks'] . " checks).\n";
