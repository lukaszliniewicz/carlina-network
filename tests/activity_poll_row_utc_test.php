<?php

declare(strict_types=1);

// The poll row's created_at must carry the UTC time itself. The zone below is not
// UTC, so a server-local value (what the database would store) fails the check.
date_default_timezone_set( 'Europe/Warsaw' );

define( 'ABSPATH', __DIR__ . '/' );

final class Activity_Poll_Row_Test_Wpdb {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public array $inserts = [];

    public function insert( $table, $data, $format = null ) {
        $this->inserts[] = [ 'table' => $table, 'data' => $data ];
        $this->insert_id = 7;
        return 1;
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-write-operations.php';

final class Activity_Poll_Row_Test_Harness {
    use IARF_Activity_Write_Operations_Trait;
}

$GLOBALS['wpdb'] = new Activity_Poll_Row_Test_Wpdb();

$method = new ReflectionMethod( Activity_Poll_Row_Test_Harness::class, 'insert_poll_row' );
$method->invoke( new Activity_Poll_Row_Test_Harness(), 5, [ 'question' => 'Which day?', 'is_anonymous' => false, 'max_choices' => 2 ] );

$inserts = $GLOBALS['wpdb']->inserts;
if ( count( $inserts ) !== 1 || 'wp_iarf_activity_polls' !== $inserts[0]['table'] ) {
    fwrite( STDERR, "FAIL: the poll row is written to the activity polls table once\n" );
    exit( 1 );
}

$row = $inserts[0]['data'];
if ( ! isset( $row['created_at'] ) ) {
    fwrite( STDERR, "FAIL: the poll insert carries created_at\n" );
    exit( 1 );
}
$stamp = strtotime( $row['created_at'] . ' UTC' );
if ( false === $stamp || abs( $stamp - time() ) > 5 ) {
    fwrite( STDERR, "FAIL: created_at is the UTC time, not the server-local time\n" );
    exit( 1 );
}

echo "activity poll row utc: ok\n";
