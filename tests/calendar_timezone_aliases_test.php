<?php
/**
 * Calendar saves accept the retired IANA names browsers report and store the
 * canonical name PHP lists today, while unknown names are still refused.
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
require_once $calendar_includes . '/class-iarf-cal-database.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-store.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-command.php';
require_once $calendar_includes . '/class-iarf-cal-roster-operations.php';
require_once $calendar_includes . '/rest-api/class-iarf-cal-rest-events-controller.php';

function timezone_alias_assert($condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function timezone_alias_params(array $extra = array()): array {
    return array_merge(array(
        'title' => 'Timezone alias event',
        'description' => '<p>Body</p>',
        'location_type' => 'online',
        'online_link' => 'https://example.test/event',
        'organiser_type' => 'community',
        'category_id' => 7,
        'start_date' => '2026-12-01 10:00:00',
        'end_date' => '2026-12-01 11:00:00',
        'event_timezone' => 'UTC',
        'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
    ), $extra);
}

final class Timezone_Alias_Test_Controller extends IARF_Cal_REST_Events_Controller {
    public function prepare_item_for_response($item, $request) {
        return new WP_REST_Response((array) $item, 200);
    }
}

$local = IARF_Cal_Roster_Operations::local_period('2026-10-10', 'Asia/Calcutta', 'daily');
timezone_alias_assert(!is_wp_error($local), 'a duty period accepts a browser-reported zone alias');

calendar_save_reset();
$controller = (new ReflectionClass('Timezone_Alias_Test_Controller'))->newInstanceWithoutConstructor();

$created = $controller->create_item(new Calendar_Save_Request(
    timezone_alias_params(array('event_timezone' => 'Asia/Calcutta'))
));
timezone_alias_assert(!is_wp_error($created), 'an event save accepts Asia/Calcutta');
$row = $GLOBALS['wpdb']->find_test_event((int) $created->data['id']);
timezone_alias_assert('Asia/Kolkata' === $row['event_timezone'], 'the event stores the canonical Asia/Kolkata');

$updated = $controller->update_item(new Calendar_Save_Request(array(
    'id' => (int) $row['id'],
    'event_timezone' => 'Europe/Kiev',
)));
timezone_alias_assert(!is_wp_error($updated), 'an event update accepts Europe/Kiev');
$row = $GLOBALS['wpdb']->find_test_event((int) $row['id']);
timezone_alias_assert('Europe/Kyiv' === $row['event_timezone'], 'the event stores the canonical Europe/Kyiv');

$refused = $controller->create_item(new Calendar_Save_Request(
    timezone_alias_params(array('title' => 'Unknown zone', 'event_timezone' => 'Not/AZone'))
));
timezone_alias_assert(is_wp_error($refused), 'an unknown time zone is still refused');

echo "Calendar browser timezone alias tests passed\n";
