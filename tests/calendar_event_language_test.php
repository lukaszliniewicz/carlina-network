<?php
/**
 * E1 event content language: storage, effective value, REST writes and
 * propagation, plus the recurring identity contract.
 */
declare(strict_types=1);
if ( ! function_exists( 'get_date_from_gmt' ) ) {
    function get_date_from_gmt( string $string, string $format = 'Y-m-d H:i:s' ): string {
        $datetime = date_create( $string, new DateTimeZone( 'UTC' ) );
        if ( false === $datetime ) return gmdate( $format, 0 );
        $datetime->setTimezone( new DateTimeZone( 'Europe/Warsaw' ) );
        return $datetime->format( $format );
    }
}

$root = dirname(__DIR__);
$calendar_includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';
require_once __DIR__ . '/fixtures/calendar-multisession-database.php';

if (!function_exists('get_option')) {
    function get_option($name, $default = false) {
        return $default;
    }
}
if (!function_exists('wp_next_scheduled')) {
    function wp_next_scheduled($hook, $args = array()) {
        return false;
    }
}
if (!function_exists('wp_schedule_single_event')) {
    function wp_schedule_single_event($timestamp, $hook, $args = array()) {
        return true;
    }
}
require_once $root . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require_once $calendar_includes . '/class-iarf-cal-database.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-store.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-command.php';
require_once $calendar_includes . '/rest-api/class-iarf-cal-rest-events-controller.php';

$GLOBALS['calendar_language_enabled'] = array('en', 'pl', 'de');
$GLOBALS['calendar_language_course'] = 'de';
function iarf_network_course_source_language(int $course_id): string {
    return 301 === $course_id ? (string) $GLOBALS['calendar_language_course'] : '';
}
function iarf_network_enabled_registry_languages(): array {
    return $GLOBALS['calendar_language_enabled'];
}

final class Event_Language_Test_Controller extends IARF_Cal_REST_Events_Controller {
    public array $created_with = array();
    public array $created_languages = array();
    public bool $record_creation = false;

    public function prepare_item_for_response($item, $request) {
        return new WP_REST_Response((array) $item, 200);
    }

    public function create_item($request, $recurrence_id = null, $content_language = null) {
        if ($this->record_creation) {
            $this->created_with[] = $recurrence_id;
            $this->created_languages[] = $content_language;
            return new WP_REST_Response(array('id' => 0), 201);
        }
        return parent::create_item($request, $recurrence_id, $content_language);
    }
}

function event_language_controller(): Event_Language_Test_Controller {
    return (new ReflectionClass('Event_Language_Test_Controller'))->newInstanceWithoutConstructor();
}

function event_language_assert($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['event_language_assertions'] = ($GLOBALS['event_language_assertions'] ?? 0) + 1;
}

function event_language_params(array $extra = array()): array {
    return array_merge(array(
        'title' => 'Event',
        'description' => '<p>Body</p>',
        'location_type' => 'online',
        'online_link' => 'https://example.test/event',
        'organiser_type' => 'community',
        'category_id' => 7,
        'event_timezone' => 'UTC',
        'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
    ), $extra);
}

function event_language_events(): array {
    return $GLOBALS['wpdb']->tables['wp_iarf_cal_events'];
}

function event_language_rows(string $title): array {
    return array_values(array_filter(event_language_events(), static function ($row) use ($title) {
        return $title === $row['title'];
    }));
}

/* Effective language ------------------------------------------------------ */
$default_row = array('id' => 5, 'content_language' => 'pl', 'source_type' => null, 'source_id' => 0);
event_language_assert('pl' === iarf_cal_event_content_language($default_row), 'stored language must win');
event_language_assert('pl-PL' === iarf_cal_event_content_language(array('content_language' => 'PL-pl')), 'stored language must normalise');
event_language_assert('en' === iarf_cal_event_content_language(array('content_language' => null)), 'NULL must use the site default');
event_language_assert('en' === iarf_cal_event_content_language(array('content_language' => '')), 'empty must use the site default');
event_language_assert('en' === iarf_cal_event_content_language(array('content_language' => 'not a tag')), 'invalid stored value must use the site default');
event_language_assert('de' === iarf_cal_event_content_language(array('content_language' => 'pl', 'source_type' => 'iarf_lms', 'source_id' => 301)), 'LMS rows must use the course language');
event_language_assert('pl' === iarf_cal_event_content_language(array('content_language' => 'pl', 'source_type' => 'iarf_lms', 'source_id' => 999)), 'an unknown course must fall back to the stored value');

/* Validation -------------------------------------------------------------- */
event_language_assert(null === iarf_cal_validate_content_language(null), 'null clears the language');
event_language_assert(null === iarf_cal_validate_content_language(''), 'an empty string clears the language');
event_language_assert('pl-PL' === iarf_cal_validate_content_language('pl-PL'), 'a valid tag is normalised');
event_language_assert('pl' === iarf_cal_validate_content_language('PL'), 'a case-only tag is normalised');
$invalid = iarf_cal_validate_content_language('not a tag');
event_language_assert(is_wp_error($invalid) && 'invalid_content_language' === $invalid->get_error_code(), 'an invalid tag must be refused');
$disabled = iarf_cal_validate_content_language('ja');
event_language_assert(is_wp_error($disabled) && 'invalid_content_language' === $disabled->get_error_code(), 'a disabled registry language must be refused');

/* Schema contract --------------------------------------------------------- */
$database_source = (string) file_get_contents($calendar_includes . '/class-iarf-cal-database.php');
event_language_assert(str_contains($database_source, 'content_language varchar(35) DEFAULT NULL'), 'the events table must declare content_language');
$calendar_source = (string) file_get_contents($root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php');
preg_match("/define\('IARF_CAL_VERSION', '([^']+)'\)/", $calendar_source, $version_match);
event_language_assert(isset($version_match[1]) && version_compare($version_match[1], '1.3.30', '>='), 'the calendar schema version must be bumped for the new column');

/* Recurring creation ------------------------------------------------------ */
calendar_save_reset();
$controller = event_language_controller();
$recurring = event_language_params(array(
    'title' => 'Recurring language',
    'start_date' => '2026-12-01 10:00:00',
    'end_date' => '2026-12-01 11:00:00',
    'is_recurring' => true,
    'recurrence_type' => 'weekly',
    'recurrence_end_type' => 'after_occurrences',
    'recurrence_occurrences' => 3,
    'content_language' => 'pl',
));
$created = $controller->create_item(new Calendar_Save_Request($recurring));
event_language_assert(!is_wp_error($created), 'recurring creation must succeed');
$occurrences = event_language_rows('Recurring language');
event_language_assert(3 === count($occurrences), 'three occurrences must be created');
$series_id = (string) $occurrences[0]['recurrence_id'];
event_language_assert('' !== $series_id, 'occurrences must share a recurrence id');
foreach ($occurrences as $occurrence) {
    event_language_assert('pl' === $occurrence['content_language'], 'each occurrence must carry the language');
    event_language_assert($series_id === (string) $occurrence['recurrence_id'], 'each occurrence must share the series identity');
}
event_language_assert('pl' === $created->data['content_language'], 'the response must expose the effective language');

/* A whole-series rewrite is refused; one date keeps the series identity ----- */
$controller->record_creation = true;
$whole = event_language_params(array(
    'title' => 'Recurring language edited',
    'start_date' => '2026-12-02 10:00:00',
    'end_date' => '2026-12-02 11:00:00',
    'is_recurring' => true,
    'recurrence_type' => 'weekly',
    'recurrence_end_type' => 'after_occurrences',
    'recurrence_occurrences' => 2,
));
unset($whole['content_language']);
$whole['id'] = (int) $occurrences[0]['id'];
$refused = $controller->update_item(new Calendar_Save_Request($whole));
event_language_assert(is_wp_error($refused) && 409 === (int) ($refused->get_error_data()['status'] ?? 0), 'a whole-series rewrite must be refused with 409');
event_language_assert(array() === $controller->created_with, 'a refused whole-series rewrite must not reach creation');
$controller->record_creation = false;
$single = event_language_params(array(
    'title' => 'Recurring language edited',
    'start_date' => '2026-12-02 10:00:00',
    'end_date' => '2026-12-02 11:00:00',
));
unset($single['content_language']);
$single['id'] = (int) $occurrences[0]['id'];
$edited = $controller->update_item(new Calendar_Save_Request($single));
event_language_assert(!is_wp_error($edited), 'a one-date edit must succeed');
$edited_row = event_language_rows('Recurring language edited');
event_language_assert(1 === count($edited_row) && $series_id === (string) $edited_row[0]['recurrence_id'], 'a one-date edit must keep the series identity');
event_language_assert('pl' === $edited_row[0]['content_language'], 'a one-date edit must keep the stored language');

/* Multi-session creation and update ---------------------------------------- */
calendar_save_reset();
$controller = event_language_controller();
$sessions = array(
    array('title' => 'Part one', 'start_date' => '2026-12-05 10:00:00', 'end_date' => '2026-12-05 11:00:00'),
    array('title' => 'Part two', 'start_date' => '2026-12-06 10:00:00', 'end_date' => '2026-12-06 11:00:00'),
);
$multi = event_language_params(array('title' => 'Multi language', 'has_sessions' => true, 'sessions' => $sessions, 'content_language' => 'pl'));
$multi_created = $controller->create_item(new Calendar_Save_Request($multi));
event_language_assert(!is_wp_error($multi_created), 'multi-session creation must succeed');
foreach (event_language_rows('Multi language') as $row) {
    event_language_assert('parent' === $row['event_type'] ? 'pl' === $row['content_language'] : true, 'the parent must carry the language');
}
foreach (array('Part one', 'Part two') as $title) {
    $rows = event_language_rows($title);
    event_language_assert(1 === count($rows) && 'pl' === $rows[0]['content_language'], 'sessions must carry the language');
}
$parent_id = (int) event_language_rows('Multi language')[0]['id'];
$session_edit = event_language_params(array(
    'title' => 'Multi language',
    'sessions' => array(
        array('id' => (string) event_language_rows('Part one')[0]['id'], 'title' => 'Part one', 'start_date' => '2026-12-05 10:00:00', 'end_date' => '2026-12-05 11:00:00'),
        array('id' => (string) event_language_rows('Part two')[0]['id'], 'title' => 'Part two', 'start_date' => '2026-12-06 10:00:00', 'end_date' => '2026-12-06 11:00:00'),
    ),
    'content_language' => 'de',
));
$session_edit['id'] = $parent_id;
$session_result = $controller->update_item(new Calendar_Save_Request($session_edit));
event_language_assert(!is_wp_error($session_result), 'multi-session update must succeed: ' . (is_wp_error($session_result) ? $session_result->get_error_code() : ''));
event_language_assert('de' === event_language_rows('Multi language')[0]['content_language'], 'the parent language must update');
foreach (array('Part one', 'Part two') as $title) {
    $rows = event_language_rows($title);
    event_language_assert('de' === $rows[0]['content_language'], 'session languages must follow the parent');
}

/* Invalid and cleared values ---------------------------------------------- */
$bad = event_language_params(array('title' => 'Bad language', 'start_date' => '2026-12-10 10:00:00', 'end_date' => '2026-12-10 11:00:00', 'content_language' => 'not a tag'));
$bad_result = $controller->create_item(new Calendar_Save_Request($bad));
event_language_assert(is_wp_error($bad_result) && 'invalid_content_language' === $bad_result->get_error_code(), 'an invalid language must be a 400');
event_language_assert(array() === event_language_rows('Bad language'), 'an invalid language must not create rows');

$cleared = event_language_params(array('title' => 'Cleared language', 'start_date' => '2026-12-11 10:00:00', 'end_date' => '2026-12-11 11:00:00', 'content_language' => 'pl'));
$controller->create_item(new Calendar_Save_Request($cleared));
$clear_id = (int) (event_language_rows('Cleared language')[0]['id'] ?? 0);
$clear = event_language_params(array('title' => 'Cleared language', 'content_language' => ''));
$clear['id'] = $clear_id;
$clear_result = $controller->update_item(new Calendar_Save_Request($clear));
event_language_assert(!is_wp_error($clear_result), 'clearing the language must succeed');
event_language_assert(null === event_language_rows('Cleared language')[0]['content_language'], 'an empty string must store NULL');

/* Resending the stored language survives its removal from the registry ---- */
$GLOBALS['calendar_language_enabled'] = array('en', 'pl', 'de');
calendar_save_reset();
$controller = event_language_controller();
$resend = event_language_params(array('title' => 'Stored language', 'start_date' => '2027-03-01 10:00:00', 'end_date' => '2027-03-01 11:00:00', 'content_language' => 'pl'));
$controller->create_item(new Calendar_Save_Request($resend));
$resend_id = (int) (event_language_rows('Stored language')[0]['id'] ?? 0);
$GLOBALS['calendar_language_enabled'] = array('en');
$resend_edit = event_language_params(array('title' => 'Stored language', 'content_language' => 'pl'));
$resend_edit['id'] = $resend_id;
$resend_result = $controller->update_item(new Calendar_Save_Request($resend_edit));
event_language_assert(!is_wp_error($resend_result), 'a single-event edit may resend the stored language: ' . (is_wp_error($resend_result) ? $resend_result->get_error_code() : ''));
event_language_assert('pl' === event_language_rows('Stored language')[0]['content_language'], 'the disabled stored language is kept');
$other = event_language_params(array('title' => 'Stored language', 'content_language' => 'de'));
$other['id'] = $resend_id;
$other_result = $controller->update_item(new Calendar_Save_Request($other));
event_language_assert(is_wp_error($other_result) && 'invalid_content_language' === $other_result->get_error_code(), 'another disabled language is still refused');
$GLOBALS['calendar_language_enabled'] = array('en', 'pl', 'de');

/* A disabled language is refused before a recurring series is deleted (F2) - */
calendar_save_reset();
$controller = event_language_controller();
$GLOBALS['calendar_language_enabled'] = array('en', 'pl', 'de');
$disabled_series = event_language_params(array(
    'title' => 'Disabled series',
    'start_date' => '2027-04-06 10:00:00',
    'end_date' => '2027-04-06 11:00:00',
    'is_recurring' => true,
    'recurrence_type' => 'weekly',
    'recurrence_end_type' => 'after_occurrences',
    'recurrence_occurrences' => 3,
    'content_language' => 'pl',
));
$disabled_created = $controller->create_item(new Calendar_Save_Request($disabled_series));
event_language_assert(!is_wp_error($disabled_created), 'the series is created in a language that is about to be disabled');
$disabled_rows = event_language_rows('Disabled series');
event_language_assert(3 === count($disabled_rows), 'three occurrences exist before the disputed edit');
$GLOBALS['calendar_language_enabled'] = array('en');
$refused_series = event_language_params(array(
    'title' => 'Disabled series',
    'start_date' => '2027-04-07 10:00:00',
    'end_date' => '2027-04-07 11:00:00',
    'is_recurring' => true,
    'recurrence_type' => 'weekly',
    'recurrence_end_type' => 'after_occurrences',
    'recurrence_occurrences' => 2,
    'content_language' => 'de',
));
$refused_series['id'] = (int) $disabled_rows[0]['id'];
$refused_result = $controller->update_item(new Calendar_Save_Request($refused_series));
event_language_assert(is_wp_error($refused_result) && 'invalid_content_language' === $refused_result->get_error_code(), 'a disabled language refuses the recurring edit');
event_language_assert(3 === count(event_language_rows('Disabled series')), 'a refused language leaves every occurrence in place');

$carried_series = event_language_params(array(
    'title' => 'Disabled series',
    'start_date' => '2027-04-08 10:00:00',
    'end_date' => '2027-04-08 11:00:00',
));
$carried_series['id'] = (int) $disabled_rows[0]['id'];
$carried_result = $controller->update_item(new Calendar_Save_Request($carried_series));
event_language_assert(!is_wp_error($carried_result), 'a one-date edit carries the stored language over: ' . (is_wp_error($carried_result) ? $carried_result->get_error_code() : ''));
$carried_rows = event_language_rows('Disabled series');
event_language_assert(3 === count($carried_rows), 'the one-date edit keeps every occurrence');
foreach ($carried_rows as $carried_row) {
    event_language_assert('pl' === $carried_row['content_language'], 'the occurrences keep the disabled stored language');
}
$GLOBALS['calendar_language_enabled'] = array('en', 'pl', 'de');

/* Clients cannot set read-only fields (F3) -------------------------------- */
calendar_save_reset();
$controller = event_language_controller();
$forged = event_language_params(array(
    'title' => 'Forged fields',
    'start_date' => '2027-05-04 10:00:00',
    'end_date' => '2027-05-04 11:00:00',
    'id' => 4242,
    'slug' => 'forged-slug',
    'recurrence_id' => 'rec-forged',
    'event_type' => 'parent',
    'parent_id' => 77,
));
// A client id would make the created row unusable; the create must ignore it
// rather than fail while preparing the response.
$forged_error = null;
try {
    $forged_created = $controller->create_item(new Calendar_Save_Request($forged));
} catch (Throwable $error) {
    $forged_created = null;
    $forged_error = $error;
}
event_language_assert(null === $forged_error && !is_wp_error($forged_created), 'a create carrying forged read-only fields still saves: ' . ($forged_error ? $forged_error->getMessage() : (is_wp_error($forged_created) ? $forged_created->get_error_code() : '')));
$forged_rows = event_language_rows('Forged fields');
event_language_assert(1 === count($forged_rows), 'the forged create makes exactly one event');
$forged_row = $forged_rows[0];
event_language_assert(4242 !== (int) $forged_row['id'], 'a client id is ignored');
event_language_assert('forged-slug' !== $forged_row['slug'] && '' !== (string) $forged_row['slug'], 'a client slug is ignored');
event_language_assert(null === $forged_row['recurrence_id'] && 'single' === $forged_row['event_type'] && 0 === (int) $forged_row['parent_id'], 'client series identity and event type are ignored');

$forged_edit = event_language_params(array(
    'title' => 'Forged fields edited',
    'slug' => 'hijacked',
    'recurrence_id' => 'rec-hijack',
    'event_type' => 'parent',
    'parent_id' => 99,
));
$forged_edit['id'] = (int) $forged_row['id'];
$forged_updated = $controller->update_item(new Calendar_Save_Request($forged_edit));
event_language_assert(!is_wp_error($forged_updated), 'an update carrying forged read-only fields still saves: ' . (is_wp_error($forged_updated) ? $forged_updated->get_error_code() : ''));
$edited_row = event_language_rows('Forged fields edited')[0] ?? null;
event_language_assert(is_array($edited_row) && (int) $edited_row['id'] === (int) $forged_row['id'], 'the edit keeps the event identity');
event_language_assert('hijacked' !== $edited_row['slug'] && 'rec-hijack' !== $edited_row['recurrence_id'] && 'parent' !== $edited_row['event_type'] && 99 !== (int) $edited_row['parent_id'], 'a client cannot retype or reject an event through read-only fields');

/* An LMS-style payload still creates its parent and sessions -------------- */
if (!class_exists('IARF_LMS_Access_Policy')) {
    class IARF_LMS_Access_Policy {
        public static function can_manage_course_id($course_id, $user_id): bool { return (int) $course_id > 0; }
    }
}
calendar_save_reset();
$controller = event_language_controller();
$lms_sessions = array(
    array('title' => 'LMS part one', 'start_date' => '2027-06-01 10:00:00', 'end_date' => '2027-06-01 11:00:00'),
    array('title' => 'LMS part two', 'start_date' => '2027-06-02 10:00:00', 'end_date' => '2027-06-02 11:00:00'),
);
$lms = event_language_params(array(
    'title' => 'LMS course event',
    'has_sessions' => true,
    'sessions' => $lms_sessions,
    'source_type' => 'iarf_lms',
    'source_id' => 301,
    'source_sync' => true,
    'parent_id' => 500,
    'event_type' => 'session',
    'content_language' => 'pl',
));
$lms_created = $controller->create_item(new Calendar_Save_Request($lms));
event_language_assert(!is_wp_error($lms_created), 'an LMS-style payload still creates its event: ' . (is_wp_error($lms_created) ? $lms_created->get_error_code() : ''));
$lms_parent = event_language_rows('LMS course event')[0] ?? null;
event_language_assert(is_array($lms_parent) && 'parent' === $lms_parent['event_type'] && 0 === (int) $lms_parent['parent_id'], 'the LMS parent keeps its internal type');
foreach (array('LMS part one', 'LMS part two') as $lms_title) {
    $lms_rows = event_language_rows($lms_title);
    event_language_assert(1 === count($lms_rows) && 'session' === $lms_rows[0]['event_type'], 'LMS sessions are created as sessions');
    event_language_assert((int) $lms_rows[0]['parent_id'] === (int) $lms_parent['id'], 'LMS sessions point at their created parent');
    event_language_assert('pl' === $lms_rows[0]['content_language'] && 'iarf_lms' === $lms_rows[0]['source_type'], 'LMS sessions keep the language and source');
}

/* An empty registry value never reaches the column (F11) ------------------ */
$GLOBALS['calendar_language_enabled'] = array('en', 'pl', 'de');
event_language_assert('' === iarf_cal_normalize_content_language('this is not a language tag'), 'a non-tag must normalise to nothing');
event_language_assert('en-GB' === iarf_cal_validate_content_language('en-GB'), 'a regional tag of an enabled language is admitted');

/* Turning one event into a series is one transaction (LOC-04e1) ----------- */
/*
 * The delete & re-create path that makes a single event into a series must not
 * lose the event when the series payload is refused after the delete. Each case
 * owns a fresh database. A stored series is never rebuilt this way.
 */

function event_replace_single(Event_Language_Test_Controller $controller, string $title = 'Atomic series'): array {
    $created = $controller->create_item(new Calendar_Save_Request(event_language_params(array(
        'title' => $title,
        'start_date' => '2027-07-06 10:00:00',
        'end_date' => '2027-07-06 11:00:00',
    ))));
    event_language_assert(!is_wp_error($created), 'the probe event must be created');
    $rows = event_language_rows($title);
    event_language_assert(1 === count($rows) && '' === (string) ($rows[0]['recurrence_id'] ?? ''), 'the probe must be one single event');
    return $rows;
}

function event_replace_edit(array $series, array $overrides = array()): array {
    return array_merge(event_language_params(array(
        'title' => 'Atomic series',
        'start_date' => '2027-07-07 10:00:00',
        'end_date' => '2027-07-07 11:00:00',
        'is_recurring' => true,
        'recurrence_type' => 'weekly',
        'recurrence_end_type' => 'after_occurrences',
        'recurrence_occurrences' => 2,
    )), $overrides, array('id' => (int) $series[0]['id']));
}

function event_replace_shape(array $rows): array {
    return array_map(static function ($row) {
        return array((int) $row['id'], (string) $row['title'], (string) ($row['recurrence_id'] ?? ''));
    }, $rows);
}

function event_replace_status($result) {
    return is_wp_error($result) ? ($result->get_error_data()['status'] ?? null) : null;
}

/* 1. An invalid timezone is refused before the series can be lost. */
$database = calendar_save_reset();
$controller = event_language_controller();
$series = event_replace_single($controller);
$before = event_replace_shape($series);
// Notifications and tag links belong to the occurrences too: the rollback has
// to restore them, not just the event rows.
$first_id = (int) $series[0]['id'];
$database->tables['wp_iarf_cal_notifications'][] = array('id' => 900, 'event_id' => $first_id, 'email' => 'series@example.test', 'notify_at' => '2027-07-05 00:00:00');
$database->tables['wp_iarf_cal_event_tags'][] = array('event_id' => $first_id, 'tag_id' => 1);
$result = $controller->update_item(new Calendar_Save_Request(event_replace_edit($series, array('event_timezone' => 'Not/AZone'))));
event_language_assert(is_wp_error($result) && 400 === event_replace_status($result), 'an invalid timezone must still be a 400');
event_language_assert($before === event_replace_shape(event_language_rows('Atomic series')), 'a refused timezone must leave every occurrence in place with its id, title and series key');
event_language_assert(1 === count(array_filter($database->tables['wp_iarf_cal_notifications'], static function ($row) { return 900 === (int) $row['id']; })), 'a refused timezone must keep the occurrence notifications');
event_language_assert(1 === count(array_filter($database->tables['wp_iarf_cal_event_tags'], static function ($row) use ($first_id) { return $first_id === (int) $row['event_id']; })), 'a refused timezone must keep the occurrence tag links');
event_language_assert(array('START', 'ROLLBACK') === $database->control_calls, 'a refused recurring edit must roll back the transaction it owns');

/* 2. A missing required field is refused before the series can be lost. */
$database = calendar_save_reset();
$controller = event_language_controller();
$series = event_replace_single($controller);
$before = event_replace_shape($series);
$missing = event_replace_edit($series);
unset($missing['description']);
$result = $controller->update_item(new Calendar_Save_Request($missing));
event_language_assert(is_wp_error($result) && 400 === event_replace_status($result), 'a recurring edit without a required field must be a 400');
event_language_assert($before === event_replace_shape(event_language_rows('Atomic series')), 'a refused required field must leave every occurrence in place');
event_language_assert(array('START', 'ROLLBACK') === $database->control_calls, 'a refused required field must roll back the transaction it owns');

/* 3. A single event that generates no occurrences survives the refusal. */
$database = calendar_save_reset();
$controller = event_language_controller();
$single = $controller->create_item(new Calendar_Save_Request(event_language_params(array(
    'title' => 'Single to series',
    'start_date' => '2027-07-06 10:00:00',
    'end_date' => '2027-07-06 11:00:00',
))));
event_language_assert(!is_wp_error($single), 'the single event must be created');
$single_row = event_language_rows('Single to series')[0];
$result = $controller->update_item(new Calendar_Save_Request(array_merge(event_language_params(array(
    'title' => 'Single to series',
    'start_date' => '2027-07-20 10:00:00',
    'end_date' => '2027-07-20 11:00:00',
    'is_recurring' => true,
    'recurrence_type' => 'weekly',
    'recurrence_end_type' => 'on_date',
    'recurrence_end_date' => '2027-07-01',
)), array('id' => (int) $single_row['id']))));
event_language_assert(is_wp_error($result) && 400 === event_replace_status($result), 'a recurring conversion without occurrences must be a 400');
$survivor = event_language_rows('Single to series');
event_language_assert(1 === count($survivor) && (int) $survivor[0]['id'] === (int) $single_row['id'], 'a refused conversion must keep the single event');
event_language_assert(array('START', 'ROLLBACK') === $database->control_calls, 'a refused conversion must roll back the transaction it owns');

/* 4. A valid conversion replaces the event with its occurrences and commits. */
$database = calendar_save_reset();
$controller = event_language_controller();
$series = event_replace_single($controller);
$result = $controller->update_item(new Calendar_Save_Request(event_replace_edit($series, array('title' => 'Atomic series revised'))));
event_language_assert($result instanceof WP_REST_Response && 201 === $result->status, 'a valid conversion must be accepted');
// The double reuses a freed maximum id, unlike AUTO_INCREMENT, so the old rows
// are identified by their title and dates rather than by id.
event_language_assert(array() === event_language_rows('Atomic series'), 'the replaced event must be gone');
$replaced = event_language_rows('Atomic series revised');
event_language_assert(2 === count($replaced), 'the valid conversion must create the requested occurrences');
$starts = array_map(static function ($row) {
    return (string) $row['start_date'];
}, $replaced);
sort($starts);
event_language_assert(array('2027-07-07 10:00:00', '2027-07-14 10:00:00') === $starts, 'the re-created occurrences must follow the edited schedule');
$series_key = (string) $replaced[0]['recurrence_id'];
event_language_assert('' !== $series_key, 'the new occurrences must share a series key');
foreach ($replaced as $row) {
    event_language_assert($series_key === (string) $row['recurrence_id'], 'every new occurrence keeps the series key');
}
event_language_assert(array('START', 'COMMIT') === $database->control_calls, 'a valid conversion must commit and never roll back');

/* 5. An unknown transaction state refuses to delete anything. */
$database = calendar_save_reset();
$controller = event_language_controller();
$series = event_replace_single($controller);
$before = event_replace_shape($series);
$database->autocommit = 0;
$writes_before = count($database->write_log);
$result = $controller->update_item(new Calendar_Save_Request(event_replace_edit($series)));
event_language_assert(is_wp_error($result) && 503 === event_replace_status($result), 'an unknown transaction state must be a 503');
event_language_assert($before === event_replace_shape(event_language_rows('Atomic series')), 'an unknown transaction state must delete nothing');
event_language_assert(empty($database->control_calls) && $writes_before === count($database->write_log), 'an unknown transaction state must not write or take control');

/* 6. A caller-owned transaction is joined, never taken over. */
$database = calendar_save_reset();
$controller = event_language_controller();
$series = event_replace_single($controller);
$database->in_transaction = true;
$database->transaction_marker = 'caller-owned';
$result = $controller->update_item(new Calendar_Save_Request(event_replace_edit($series, array('event_timezone' => 'Not/AZone'))));
event_language_assert(is_wp_error($result) && 400 === event_replace_status($result), 'a borrowed transaction returns the original error');
event_language_assert(empty($database->control_calls), 'a borrowed transaction must not be started, committed or rolled back here');
event_language_assert(true === $database->in_transaction && 'caller-owned' === $database->transaction_marker, 'a borrowed transaction stays with its owner');

/* The rendered title and description carry their own language when it differs from the page. */
if (!function_exists('esc_attr')) {
    function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('get_bloginfo')) {
    function get_bloginfo($show = '') { return 'language' === $show ? 'en-GB' : ''; }
}
if (!function_exists('iarf_network_content_language')) {
    function iarf_network_content_language() { return $GLOBALS['event_language_page_prefix'] ?? null; }
}
$GLOBALS['event_language_page_prefix'] = null;
event_language_assert('' === iarf_cal_text_language_attribute((object) array('text_language' => 'en')), 'English text on an en-GB page needs no attribute');
event_language_assert(' lang="de"' === iarf_cal_text_language_attribute((object) array('text_language' => 'de')), 'German text on the English page is marked');
event_language_assert('' === iarf_cal_text_language_attribute((object) array('title' => 'No language')), 'an event without text_language gets no attribute');
event_language_assert('' === iarf_cal_text_language_attribute((object) array('text_language' => '"><script>')), 'an unusable tag never reaches the markup');
$GLOBALS['event_language_page_prefix'] = 'pl';
event_language_assert('' === iarf_cal_text_language_attribute((object) array('text_language' => 'pl')), 'Polish text on a Polish page needs no attribute');
event_language_assert(' lang="de"' === iarf_cal_text_language_attribute((object) array('text_language' => 'de')), 'the prefix language, not the site locale, is the page language');
$GLOBALS['event_language_page_prefix'] = null;

echo 'Calendar event language test passed (', $GLOBALS['event_language_assertions'] ?? 0, " assertions).\n";
