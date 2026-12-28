<?php
/** Focused source contracts for roster assignment serialization and canonical retry payloads. */
declare( strict_types=1 );

function roster_idempotency_contract_assert( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "Roster idempotency/assignment contract failed: {$message}\n" );
        exit( 1 );
    }
}

$source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php' );
$begin = substr( $source, strpos( $source, 'private function begin_roster_idempotency' ), strpos( $source, 'private function complete_roster_idempotency' ) - strpos( $source, 'private function begin_roster_idempotency' ) );

roster_idempotency_contract_assert( str_contains( $source, "'iarf-roster-assignment-' . \$roster_id" ) && str_contains( $source, "SELECT GET_LOCK(%s, 5)" ) && str_contains( $source, "SELECT RELEASE_LOCK(%s)" ), 'assignment uses its own bounded named lock and releases it' );
roster_idempotency_contract_assert( str_contains( $source, 'IARF_Cal_Database::get_roster_item( $item_id )' ) && str_contains( $source, 'IARF_Cal_Roster_Operations::overlaps( $roster_id, $period, $item_id )' ), 'assignment re-selects/re-reads the period and checks overlaps while holding the lock' );
$lock_at = strpos( $source, "'iarf-roster-assignment-' . \$roster_id" );
$select_at = strpos( $source, "IARF_Cal_Database::get_roster_items( \$roster_id, 'upcoming' )", (int) $lock_at );
$release_at = strpos( $source, 'SELECT RELEASE_LOCK(%s)', (int) $lock_at );
roster_idempotency_contract_assert( false !== $lock_at && false !== $select_at && false !== $release_at && $lock_at < $select_at && $select_at < $release_at, 'the next unassigned item is chosen between taking and releasing the assignment lock' );
roster_idempotency_contract_assert( str_contains( $source, "'start_date' => \$start_date" ) && str_contains( $source, "'count' => \$count" ) && str_contains( $source, "'period_type' => \$period_type" ) && str_contains( $source, "'timezone' => \$timezone" ), 'generation claims an explicit canonical semantic payload' );
roster_idempotency_contract_assert( str_contains( $source, "'item_id' => \$requested_item_id" ) && str_contains( $source, "'next_unassigned' => \$next_unassigned" ) && str_contains( $source, "'role' => \$role" ) && str_contains( $source, "'user_id' => \$user_id" ), 'assignment claims an explicit canonical semantic payload' );
roster_idempotency_contract_assert( str_contains( $begin, "\$request->get_param( 'idempotency_key' )" ) && ! str_contains( $begin, 'get_json_params' ), 'body key is read through the encoding-neutral REST parameter API rather than JSON only' );
roster_idempotency_contract_assert( str_contains( $begin, 'key_from_request( $request, $key_params )' ), 'header/body key reconciliation remains delegated to the shared ledger' );

echo "Roster idempotency/assignment contract tests passed.\n";
