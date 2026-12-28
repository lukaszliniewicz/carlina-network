<?php
/**
 * The collection answer of the calendar events, with and without fields=summary. Without the parameter, or with any
 * value other than "summary", the answer comes back as it was: the same array, so the same bytes. With summary, each
 * event keeps exactly the summary keys, in their order, with the values the full answer gives them.
 *
 * Run with: php tests/calendar_event_summary_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$calendar = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar';

if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/');
}

require_once $calendar . '/includes/class-iarf-cal-event-summary.php';

function summary_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar event summary test failed: {$message}\n");
        exit(1);
    }
}

final class Summary_Test_Request {
    /** @param array<string,mixed> $params */
    public function __construct(private array $params) {
    }

    public function get_param(string $name) {
        return $this->params[$name] ?? null;
    }
}

// A full event as the collection answers it, with the keys a card, a carousel slide and the details modal use.
$full_event = array(
    'id' => 41,
    'title' => 'Spring conference',
    'event_type' => 'parent',
    'start_date' => '2027-03-01T09:00:00+01:00',
    'end_date' => '2027-03-02T17:00:00+01:00',
    'all_day' => false,
    'event_timezone' => 'Europe/Warsaw',
    'image_url' => 'https://uploads.example.test/spring.jpg',
    'image_sizes' => array('thumbnail' => 'https://uploads.example.test/spring-150.jpg'),
    'status' => 'approved',
    'description' => str_repeat('A long description of the conference. ', 20),
    'location' => 'Online',
    'organisers' => array('Anna'),
    'tags' => array('retreat', 'prayer'),
    'sessions' => array(
        array('id' => 301, 'title' => 'Opening', 'start_date' => '2027-03-01T09:00:00+01:00', 'end_date' => '2027-03-01T10:30:00+01:00'),
        array('id' => 302, 'title' => 'Closing', 'start_date' => '2027-03-02T16:00:00+01:00', 'end_date' => '2027-03-02T17:00:00+01:00'),
    ),
);
$second_event = array(
    'id' => 42,
    'title' => 'Evening prayer',
    'event_type' => 'single',
    'start_date' => '2027-02-06T18:00:00+01:00',
    'end_date' => '2027-02-06T19:00:00+01:00',
    'all_day' => false,
    'event_timezone' => 'Europe/Warsaw',
    'image_url' => '',
    'image_sizes' => array(),
    'status' => 'approved',
    'description' => 'Short.',
    'location' => 'Hall',
    'organisers' => array(),
    'tags' => array(),
    'sessions' => array(),
);
$items = array($full_event, $second_event);
$summary_keys = array('id', 'title', 'event_type', 'start_date', 'end_date', 'all_day', 'event_timezone', 'image_url', 'sessions');

// Without the parameter, and with any other value, the very same answer comes back.
foreach (array(new Summary_Test_Request(array()), new Summary_Test_Request(array('fields' => '')), new Summary_Test_Request(array('fields' => 'full')), new Summary_Test_Request(array('fields' => 'Summary')), new Summary_Test_Request(array('fields' => array('summary')))) as $request) {
    $answer = IARF_Cal_Event_Summary::project_collection($items, $request);
    summary_assert($answer === $items, 'an answer without fields=summary must come back as it was');
    summary_assert(wp_json_encode_for_test($answer) === wp_json_encode_for_test($items), 'an answer without fields=summary must have the same bytes');
}

// With fields=summary, each event keeps the summary keys, in their order, with the values the full answer gives.
$summary_request = new Summary_Test_Request(array('fields' => 'summary'));
$summary = IARF_Cal_Event_Summary::project_collection($items, $summary_request);
summary_assert(2 === count($summary), 'every event is still in the answer');
summary_assert(array_keys($summary[0]) === $summary_keys, 'an event keeps exactly the summary keys, in their order');
summary_assert(array_keys($summary[1]) === $summary_keys, 'the second event keeps the same summary keys');
foreach ($summary_keys as $key) {
    summary_assert($summary[0][$key] === $full_event[$key], "the summary value of {$key} is the full answer's value");
}
summary_assert(array() === array_intersect_key($summary[0], array('description' => true, 'location' => true, 'tags' => true, 'organisers' => true, 'image_sizes' => true, 'status' => true)), 'the summary has none of the keys a card does not draw');
summary_assert(strlen(wp_json_encode_for_test($summary)) < strlen(wp_json_encode_for_test($items)), 'the summary is smaller than the full answer');

// Items that are not arrays pass through untouched.
$mixed = IARF_Cal_Event_Summary::project_collection(array($full_event, null), $summary_request);
summary_assert(null === $mixed[1], 'a non-array item is left as it is');

// The summary keys are the ones the carousel reads.
summary_assert(IARF_Cal_Event_Summary::FIELDS === $summary_keys, 'the summary keys are the carousel keys');

echo "Calendar event summary test passed.\n";

function wp_json_encode_for_test($value): string {
    return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
