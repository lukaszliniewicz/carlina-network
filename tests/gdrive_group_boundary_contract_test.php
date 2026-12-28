<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$service = file_get_contents(
    $root . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php'
);
$controller = file_get_contents(
    $root . '/wp-content/plugins/iarf-network/inc/api/class-group-controller.php'
);
$drive = file_get_contents(
    $root . '/wp-content/plugins/iarf-network/inc/gdrive-service.php'
);

function boundary_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['boundary_test_passes'] = $passes;
}

boundary_assert(
    substr_count( $service, 'docs_authorize_object(' ) + substr_count( $service, 'docs_authorize_item(' ) >= 9,
    'every list, create, upload, and mutation path uses the containment guard'
);
boundary_assert(
    str_contains( $service, "'docs_object_outside_group'" )
        && str_contains( $service, "[ 'status' => 403 ]" ),
    'objects outside the group fail with a stable 403 error'
);
boundary_assert(
    str_contains( $service, 'docs_authorize_item( $service, $group_id, $file_id )' ),
    'destructive source operations cannot target a configured group root'
);
boundary_assert(
    str_contains( $service, 'docs_authorize_object( $service, $group_id, $new_parent_id, true )' ),
    'move destinations must be inside the same group roots'
);
boundary_assert(
    str_contains( $service, "set_file_permissions( \$authorized, 'reader' )" )
        && ! str_contains( $drive, "set_file_permissions( \$file->id, 'writer' )" ),
    'public links are read-only throughout the Drive service'
);
boundary_assert(
    ! str_contains( $controller, "get_param('role')" )
        && str_contains( $controller, 'docs_share_file((int)$request[\'id\'], $request[\'file_id\'])' ),
    'the API ignores browser-supplied sharing roles and passes the group boundary'
);

echo 'Drive group-boundary contract tests passed (' . (int) $GLOBALS['boundary_test_passes'] . " assertions).\n";
