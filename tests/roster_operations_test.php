<?php

declare(strict_types=1);

class WP_Error {
    public $code;
    public function __construct( $code ) { $this->code = $code; }
}
function __( $message ) { return $message; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_filter() {}

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-roster-operations.php';

function roster_operations_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Roster operations test failed: {$message}\n" );
        exit( 1 );
    }
}

$dst = IARF_Cal_Roster_Operations::local_period( '2026-03-29', 'Europe/Warsaw', 'daily' );
roster_operations_assert( ! is_wp_error( $dst ), 'DST-transition local date must remain a valid all-day period' );
roster_operations_assert( $dst['start_local'] === '2026-03-29 00:00:00' && $dst['end_local'] === '2026-03-29 23:59:59', 'local all-day boundaries must remain explicit across DST' );
roster_operations_assert( $dst['start_utc'] === '2026-03-28 23:00:00' && $dst['end_utc'] === '2026-03-29 21:59:59', 'stored UTC bounds must reflect the shortened spring-forward local day' );

$weekly = IARF_Cal_Roster_Operations::local_period( '2026-08-26', 'Europe/Warsaw', 'weekly' );
roster_operations_assert( $weekly['local_end_date'] === '2026-09-01', 'weekly generation preserves the supplied Wednesday anchor instead of imposing Monday' );
$next = IARF_Cal_Roster_Operations::next_period_start( $weekly );
roster_operations_assert( $next === '2026-09-02', 'consecutive weekly generated periods are contiguous' );

$invalid = IARF_Cal_Roster_Operations::local_period( '2026-2-3', 'Europe/Warsaw', 'weekly' );
roster_operations_assert( is_wp_error( $invalid ) && $invalid->code === 'rest_invalid_local_date', 'non-ISO local dates are rejected instead of normalized' );

$controller_source = file_get_contents(
    dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php'
);
roster_operations_assert(
    is_string( $controller_source )
        && preg_match(
            '/function\s+get_endpoint_args_for_item_schema\s*\(\s*\$method\s*=\s*WP_REST_Server::CREATABLE\s*\)/',
            $controller_source
        ) === 1,
    'the REST controller override must preserve the parent method default for WordPress runtime compatibility'
);

echo "Roster operations test passed.\n";
