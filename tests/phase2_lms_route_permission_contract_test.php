<?php

declare(strict_types=1);

$routes = file_get_contents( __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/api/routes.php' );
$controller = file_get_contents( __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php' );

if ( ! is_string( $routes ) || ! is_string( $controller ) ) {
    fwrite( STDERR, "FAIL: LMS route sources are readable\n" );
    exit( 1 );
}

$assertions = [
    str_contains( $routes, "'callback' => [\$controller, 'search_library_authors']" ),
    str_contains( $routes, "'permission_callback' => [\$controller, 'can_use_author_tools']" ),
    str_contains( $controller, 'public function can_use_author_tools(' ),
];
foreach ( $assertions as $index => $passed ) {
    if ( ! $passed ) {
        fwrite( STDERR, 'FAIL ' . ( $index + 1 ) . ": LMS author search is authorized before handler dispatch\n" );
        exit( 1 );
    }
}

fwrite( STDOUT, "PASS: LMS route permission contract (3 assertions)\n" );
