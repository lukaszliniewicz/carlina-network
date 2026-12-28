<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    private string $code;
    private array $data;
    public function __construct( string $code, string $message = '', array $data = [] ) { $this->code = $code; $this->data = $data; }
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
class WP_REST_Controller {}
final class WP_REST_Request {
    private array $params = [];
    public function set_param( string $key, $value ): void { $this->params[$key] = $value; }
    public function get_params(): array { return $this->params; }
}
function check_policy( $condition, $message ): void {
    if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); }
}

final class Publication_Policy_DB {
    public string $prefix = 'wp_';
    public string $payload = '';
    public int $reads = 0;
    public function prepare( $sql, ...$args ) { return $sql; }
    public function get_var( $sql ) { ++$this->reads; return $this->payload; }
}
$GLOBALS['wpdb'] = new Publication_Policy_DB();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-notification-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-notification-reminders.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-events-controller.php';

final class Policy_Calendar_Helpers { use IARF_Cal_Notification_Reminders_Trait; }
final class IARF_Cal_Database {
    public static $parent;
    public static function get_event( $event_id ) { return self::$parent; }
}

$policy_class = IARF_LMS_Publication_Notification_Policy::class;
check_policy( [ 'announcements' => 'default', 'reminders' => 'inherit' ] === $policy_class::defaults(), 'Legacy defaults changed.' );
check_policy( [ 'announcements' => 'suppress', 'reminders' => 'inherit' ] === $policy_class::normalize_request( [ 'announcements' => 'suppress' ] ), 'Omitted reminder choice did not inherit.' );
check_policy( [ 'announcements' => 'default', 'reminders' => 'suppress' ] === $policy_class::normalize_request( [ 'reminders' => 'suppress' ] ), 'Reminder-only suppression altered announcements.' );
foreach ( [ 'invalid', [ 'announcements' => 'silent' ], [ 'reminders' => 'off' ], [ 'extra' => 'suppress' ] ] as $invalid ) {
    $error = $policy_class::normalize_request( $invalid );
    check_policy( is_wp_error( $error ) && 400 === $error->get_error_data()['status'], 'Invalid policy was accepted.' );
}
check_policy( $policy_class::defaults() === $policy_class::from_snapshot( [] ), 'Old snapshots lost legacy defaults.' );

$quiet = [ 'announcements' => 'suppress', 'reminders' => 'suppress' ];
$GLOBALS['wpdb']->payload = json_encode( [ 'publication_options' => [ 'notification_policy' => $quiet ] ] );
$event = (object) [ 'id' => 12, 'source_type' => 'iarf_lms', 'source_id' => 7, 'parent_id' => 0 ];
check_policy( $quiet === $policy_class::for_event( $event ), 'Published course policy was not resolved.' );
IARF_Cal_Database::$parent = $event;
$child = (object) [ 'id' => 13, 'parent_id' => 12, 'source_type' => '', 'source_id' => 0 ];
check_policy( $quiet === $policy_class::for_event( $child ), 'Child event did not inherit its LMS parent policy.' );
$request_policy = new ReflectionMethod( IARF_Cal_REST_Events_Controller::class, 'notification_policy_for_request' );
$controller = ( new ReflectionClass( IARF_Cal_REST_Events_Controller::class ) )->newInstanceWithoutConstructor();
$ordinary = new WP_REST_Request();
$ordinary->set_param( 'source_type', 'iarf_lms' );
$ordinary->set_param( 'source_id', 7 );
$ordinary->set_param( 'notification_policy', $policy_class::defaults() );
check_policy( $quiet === $request_policy->invoke( $controller, $ordinary ), 'Ordinary source-manager create lifted published suppression.' );
check_policy( $quiet === $request_policy->invoke( $controller, $ordinary, $event ), 'Ordinary source-manager update lifted published suppression.' );
$child_request = new WP_REST_Request();
$child_request->set_param( 'notification_policy', $policy_class::defaults() );
check_policy( $quiet === $request_policy->invoke( $controller, $child_request, $child ), 'Child event update lifted parent LMS suppression.' );
$trusted = new WP_REST_Request();
$trusted->set_param( 'source_type', 'iarf_lms' );
$trusted->set_param( 'source_id', 7 );
check_policy( true === $policy_class::bind_request( $trusted, $policy_class::defaults() ), 'Trusted request binding failed.' );
check_policy( $policy_class::defaults() === $policy_class::bound_request_policy( $trusted ), 'Exact request did not retain its binding.' );
check_policy( null === $policy_class::bound_request_policy( $ordinary ), 'Foreign request borrowed trusted binding.' );
check_policy( $policy_class::defaults() === $request_policy->invoke( $controller, $trusted ), 'Trusted new publication could not replace old quiet policy.' );
$policy_class::unbind_request( $trusted );
check_policy( null === $policy_class::bound_request_policy( $trusted ), 'Trusted binding survived dispatch cleanup.' );
check_policy( $quiet === $request_policy->invoke( $controller, $trusted ), 'Unbound request lifted published suppression.' );
$legacy = new WP_REST_Request();
check_policy( $policy_class::defaults() === $request_policy->invoke( $controller, $legacy ), 'Source-less Calendar legacy policy changed.' );
check_policy( 0 === Policy_Calendar_Helpers::create_reminders_for_event( $child ), 'Quiet event scheduled a reminder.' );
check_policy( false === Policy_Calendar_Helpers::send_event_reminder_notification( (object) [], $child ), 'Pending quiet reminder was delivered.' );
$eligible = $policy_class::admission_receipt( $policy_class::defaults() );
check_policy( 'eligible' === $eligible['announcements']['status'] && 'eligible' === $eligible['reminders']['status'], 'Admission claimed unobserved queueing.' );
$suppressed = $policy_class::admission_receipt( $quiet );
check_policy( 'suppressed' === $suppressed['announcements']['status'] && 'suppressed' === $suppressed['reminders']['status'], 'Suppression receipt is incorrect.' );
echo "LMS publication notification policy test passed.\n";
