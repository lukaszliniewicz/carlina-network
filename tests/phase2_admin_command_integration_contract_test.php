<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$read = static function( string $path ) use ( $root ): string {
    $contents = file_get_contents( $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $path ) );
    return is_string( $contents ) ? $contents : '';
};

$sources = [
    'loader'     => $read( 'wp-content/plugins/iarf-network/inc/class-iarf-plugin-loader.php' ),
    'main'       => $read( 'wp-content/plugins/iarf-network/iarf-network.php' ),
    'system'     => $read( 'wp-content/plugins/iarf-network/inc/api/class-system-controller.php' ),
    'analytics'  => $read( 'wp-content/plugins/iarf-network/inc/api/class-analytics-controller.php' ),
    'lms'        => $read( 'wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php' ),
    'security'   => $read( 'wp-content/plugins/iarf-network/inc/security-core.php' ),
];

$required = [
    'loader creates the shared command bus' => [ 'loader', '/new\s+IARF_Admin_Command_Bus/' ],
    'loader registers the default typed commands' => [ 'loader', '/IARF_Admin_Command_Registry::register_defaults/' ],
    'global settings enter the command dispatcher' => [ 'system', '/system\.global-settings\.update/' ],
    'bulk preferences enter the command dispatcher' => [ 'system', '/notifications\.preferences\.bulk-update/' ],
    'analytics preferences enter the command dispatcher' => [ 'analytics', '/analytics\.preferences\.update/' ],
    'analytics purge enters the command dispatcher' => [ 'analytics', '/analytics\.stats\.purge/' ],
    'Zoom settings enter the command dispatcher' => [ 'lms', '/lms\.zoom-settings\.update/' ],
    'LMS settings enter the command dispatcher' => [ 'lms', '/lms\.settings\.update/' ],
    'wp-admin maintenance uses server preview' => [ 'main', '/->preview\s*\(\s*\$command/' ],
    'wp-admin maintenance uses server execution' => [ 'main', '/->execute\s*\(\s*\$command/' ],
    'wp-admin confirmation state is actor scoped and short lived' => [ 'main', '/get_current_user_id.*10\s*\*\s*MINUTE_IN_SECONDS/s' ],
    'VAPID credentials are host-only' => [ 'security', '/function\s+iarf_vapid_private_key.*?return\s+[\'"][\'"]\s*;/s' ],
];

$forbidden = [
    'VAPID private key has no database fallback' => [ 'security', '/return\s+\(string\)\s+get_option\s*\(\s*[\'"]iarf_vapid_private_key/' ],
    'VAPID private key has no administrator field' => [ 'main', '/name=[\'"]private_key[\'"]/' ],
    'Zoom REST settings never accept a secret field' => [ 'lms', '/update_zoom_settings.*client_secret/s' ],
];

$failures = [];
foreach ( $required as $message => [ $source, $pattern ] ) {
    if ( ! preg_match( $pattern, $sources[ $source ] ) ) $failures[] = $message;
}
foreach ( $forbidden as $message => [ $source, $pattern ] ) {
    if ( preg_match( $pattern, $sources[ $source ] ) ) $failures[] = $message;
}
if ( $failures ) {
    fwrite( STDERR, "Phase 2 admin-command integration contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Phase 2 admin-command integration contract passed (' . ( count( $required ) + count( $forbidden ) ) . " checks).\n";
