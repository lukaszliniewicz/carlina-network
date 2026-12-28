<?php
/**
 * BuddyPress REST dates carry an explicit offset.
 *
 * BuddyPress sends "2026-11-23T00:02:48" (site time) and "2026-11-22T22:02:48"
 * (UTC) without offsets, and a browser reads both as its own local time. On
 * example.org (UTC+2) a post made at 22:02 UTC showed as 00:02 the next day to a
 * reader in London. After the filter every value names the same instant with
 * its offset, so the browser shows the reader's own time.
 */
declare(strict_types=1);
define('ABSPATH', dirname(__DIR__) . '/');

$GLOBALS['bp_rest_dates_tz'] = '+02:00';
$GLOBALS['bp_rest_dates_filters'] = [];

function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): void {
    $GLOBALS['bp_rest_dates_filters'][$hook][] = [$callback, $priority, $args];
}
function get_date_from_gmt(string $date, string $format = 'Y-m-d H:i:s'): string {
    $utc = new DateTimeImmutable($date, new DateTimeZone('UTC'));
    return $utc->setTimezone(new DateTimeZone($GLOBALS['bp_rest_dates_tz']))->format($format);
}
final class WP_REST_Response {
    public function __construct(private mixed $data = null) {}
    public function get_data(): mixed { return $this->data; }
    public function set_data(mixed $data): void { $this->data = $data; }
}

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/api/class-bp-rest-date-offsets.php';

function bp_rest_dates_assert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    $GLOBALS['bp_rest_dates_assertions'] = ($GLOBALS['bp_rest_dates_assertions'] ?? 0) + 1;
}
function bp_rest_dates_same_instant(string $a, string $b): bool {
    return (new DateTimeImmutable($a))->getTimestamp() === (new DateTimeImmutable($b))->getTimestamp();
}

/* An activity item, as BuddyPress prepares it on a UTC+2 site --------------- */
$activity = [
    'id'       => 5219,
    'date'     => '2026-11-23T00:03:18',
    'date_gmt' => '2026-11-22T22:03:18',
    'content'  => ['rendered' => '<p>2026-11-23T00:03:18 in the text stays as it is</p>'],
    'iarf_created_at' => '2026-11-22T22:03:18+00:00',
];
$out = IARF_BP_REST_Date_Offsets::normalise($activity);
bp_rest_dates_assert('2026-11-23T00:03:18+02:00' === $out['date'], 'the local date keeps the site time and gains its offset');
bp_rest_dates_assert('2026-11-22T22:03:18Z' === $out['date_gmt'], 'the UTC twin ends in Z');
bp_rest_dates_assert(bp_rest_dates_same_instant($out['date'], $out['date_gmt']), 'both fields name the same instant');
bp_rest_dates_assert(bp_rest_dates_same_instant($out['date'], '2026-11-22T22:03:18Z'), 'the instant is the moment of posting');
bp_rest_dates_assert($activity['content'] === $out['content'], 'text that looks like a date is not a date field');
bp_rest_dates_assert($activity['iarf_created_at'] === $out['iarf_created_at'], 'a value with an offset is left alone');
bp_rest_dates_assert(5219 === $out['id'], 'other fields are untouched');

/* The browser's reading: London sees 22:03 on 22 November, not 00:03 on the 23rd */
$london = (new DateTimeImmutable($out['date']))->setTimezone(new DateTimeZone('Europe/London'));
bp_rest_dates_assert('2026-11-22 22:03' === $london->format('Y-m-d H:i'), 'a reader in London sees the time it was posted there');

/* Idempotent: a second pass changes nothing --------------------------------- */
bp_rest_dates_assert($out === IARF_BP_REST_Date_Offsets::normalise($out), 'a second pass changes nothing');

/* Nested pairs: a member's last activity ------------------------------------ */
$member = IARF_BP_REST_Date_Offsets::normalise([
    'id' => 501,
    'last_activity' => ['timediff' => '5 minutes ago', 'date' => '2026-11-23T01:00:00', 'date_gmt' => '2026-11-22T23:00:00'],
    'registered_date' => '2026-11-18T05:33:00',
    'registered_date_gmt' => '2026-11-18T03:33:00',
]);
bp_rest_dates_assert('2026-11-23T01:00:00+02:00' === $member['last_activity']['date'], 'a nested local date gains its offset');
bp_rest_dates_assert('2026-11-22T23:00:00Z' === $member['last_activity']['date_gmt'], 'a nested UTC date ends in Z');
bp_rest_dates_assert('5 minutes ago' === $member['last_activity']['timediff'], 'a relative label is untouched');
bp_rest_dates_assert('2026-11-18T05:33:00+02:00' === $member['registered_date'], 'a pair with a longer name works too');

/* Messages: the thread pair, and each message's UTC date_sent --------------- */
$thread = IARF_BP_REST_Date_Offsets::normalise([
    'date' => '2026-11-23T09:00:00',
    'date_gmt' => '2026-11-23T07:00:00',
    'messages' => [
        ['id' => 1, 'date_sent' => '2026-11-23T06:59:00'],
        ['id' => 2, 'date_sent' => '2026-11-23T07:00:00'],
    ],
], ['date_sent']);
bp_rest_dates_assert('2026-11-23T06:59:00Z' === $thread['messages'][0]['date_sent'], 'a message date_sent is UTC');
bp_rest_dates_assert('2026-11-23T09:00:00+02:00' === $thread['date'], 'the thread date gains its offset');
$unlisted = IARF_BP_REST_Date_Offsets::normalise(['date_sent' => '2026-11-23T06:59:00']);
bp_rest_dates_assert('2026-11-23T06:59:00' === $unlisted['date_sent'], 'a lone field is UTC only where the endpoint says so');

/* A local date without its twin is left alone, and nulls survive ------------ */
$lone = IARF_BP_REST_Date_Offsets::normalise(['date' => '2026-11-23T00:03:18', 'date_gmt' => null]);
bp_rest_dates_assert('2026-11-23T00:03:18' === $lone['date'], 'a local date without a UTC twin is not guessed');
bp_rest_dates_assert(null === $lone['date_gmt'], 'a null stays null');

/* A zone with summer time: the offset follows the date, not the season of today */
$GLOBALS['bp_rest_dates_tz'] = 'Europe/London';
$summer = IARF_BP_REST_Date_Offsets::normalise(['date' => '2026-07-01T13:00:00', 'date_gmt' => '2026-07-01T12:00:00']);
$winter = IARF_BP_REST_Date_Offsets::normalise(['date' => '2026-12-01T12:00:00', 'date_gmt' => '2026-12-01T12:00:00']);
bp_rest_dates_assert('2026-07-01T13:00:00+01:00' === $summer['date'], 'summer time carries +01:00');
bp_rest_dates_assert('2026-12-01T12:00:00+00:00' === $winter['date'], 'winter time carries +00:00');
$GLOBALS['bp_rest_dates_tz'] = '+02:00';

/* Responses and arrays through the filter ---------------------------------- */
$response = new WP_REST_Response(['date' => '2026-11-23T00:03:18', 'date_gmt' => '2026-11-22T22:03:18']);
$filtered = IARF_BP_REST_Date_Offsets::filter_response($response);
bp_rest_dates_assert($filtered === $response, 'the same response object comes back');
bp_rest_dates_assert('2026-11-23T00:03:18+02:00' === $response->get_data()['date'], 'a response gets offsets');
bp_rest_dates_assert('x' === IARF_BP_REST_Date_Offsets::filter_response('x'), 'anything else passes through');

/* Hooks: every BuddyPress item filter that carries dates, after enrichment -- */
IARF_BP_REST_Date_Offsets::register_hooks();
IARF_BP_REST_Date_Offsets::register_hooks();
foreach ([
    'bp_rest_activity_prepare_value', 'bp_rest_notifications_prepare_value', 'bp_rest_messages_prepare_value',
    'bp_rest_message_prepare_value', 'bp_rest_groups_prepare_value', 'bp_rest_group_members_prepare_value',
    'bp_rest_group_membership_requests_prepare_value', 'bp_rest_group_invites_prepare_value', 'bp_rest_members_prepare_value',
] as $hook) {
    $hooks = $GLOBALS['bp_rest_dates_filters'][$hook] ?? [];
    bp_rest_dates_assert(1 === count($hooks), "{$hook} is filtered once");
    bp_rest_dates_assert(100 === $hooks[0][1], "{$hook} runs after the enrichment at priority 10");
}
$requests = $GLOBALS['bp_rest_dates_filters']['bp_rest_group_membership_requests_prepare_value'][0][0];
$request = $requests(new WP_REST_Response(['date_modified' => '2026-11-22T10:00:00']));
bp_rest_dates_assert('2026-11-22T10:00:00Z' === $request->get_data()['date_modified'], 'a membership request date is UTC');
$message = $GLOBALS['bp_rest_dates_filters']['bp_rest_message_prepare_value'][0][0];
bp_rest_dates_assert('2026-11-23T06:59:00Z' === $message(['date_sent' => '2026-11-23T06:59:00'])['date_sent'], 'a single message is UTC');

/* The creation time the feed shows when a post was never bumped ------------- */
bp_rest_dates_assert('2026-11-22T22:03:18+00:00' === IARF_BP_REST_Date_Offsets::utc_iso('2026-11-22T22:03:18'), 'a naive UTC date reads as UTC');
bp_rest_dates_assert('2026-11-22T22:03:18+00:00' === IARF_BP_REST_Date_Offsets::utc_iso('2026-11-22T22:03:18Z'), 'a Z date reads as UTC');
bp_rest_dates_assert('2026-11-22T22:03:18+00:00' === IARF_BP_REST_Date_Offsets::utc_iso('2026-11-23T00:03:18+02:00'), 'an offset date converts to UTC');
bp_rest_dates_assert('2026-11-22T22:03:18+00:00' === IARF_BP_REST_Date_Offsets::utc_iso('2026-11-22 22:03:18'), 'a database UTC value reads as UTC');
bp_rest_dates_assert(null === IARF_BP_REST_Date_Offsets::utc_iso(null), 'no date gives null');
bp_rest_dates_assert(null === IARF_BP_REST_Date_Offsets::utc_iso(''), 'an empty date gives null');

/* The feed's fallbacks read the UTC twin ------------------------------------ */
$plugin = dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/';
foreach (['api/class-activity-controller.php' => '$object', 'api/class-api-enrichment.php' => '$data'] as $file => $var) {
    $source = (string) file_get_contents($plugin . $file);
    bp_rest_dates_assert(str_contains($source, "IARF_BP_REST_Date_Offsets::utc_iso( {$var}['date_gmt'] ?? null )"), "{$file} falls back to the UTC date");
    bp_rest_dates_assert(!str_contains($source, ") ) : {$var}['date'];"), "{$file} no longer falls back to the site-time date alone");
}
bp_rest_dates_assert(str_contains((string) file_get_contents($plugin . 'class-iarf-plugin-loader.php'), 'IARF_BP_REST_Date_Offsets::register_hooks();'), 'the plugin registers the filter');
bp_rest_dates_assert(str_contains((string) file_get_contents($plugin . 'api/class-api-enrichment.php'), "'date' => IARF_BP_REST_Date_Offsets::utc_iso( \$original->date_recorded )"), 'a shared post carries its UTC date');
bp_rest_dates_assert(str_contains((string) file_get_contents($plugin . 'services/class-member-service.php'), "'date_modified' => IARF_BP_REST_Date_Offsets::utc_iso( \$invitation->date_modified ?? null )"), 'a group invitation carries its UTC date');

echo 'bp_rest_date_offsets_test: ' . $GLOBALS['bp_rest_dates_assertions'] . " assertions passed\n";
