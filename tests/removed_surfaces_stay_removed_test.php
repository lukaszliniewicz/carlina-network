<?php

/**
 * Keeps retired surfaces from coming back: unprefixed topic aliases, the replay cleanup hook, dead
 * helpers, the spent chat unread option, the shared-meetings and pending-member routes, the activity
 * upload route and its client, and the group-single body class rules.
 */

$root = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network';

function retired_surface_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, $message . "\n" );
        exit( 1 );
    }
}

function retired_surface_php_sources( string $plugin ): string {
    $paths = [ $plugin . '/iarf-network.php' ];
    $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin . '/inc', FilesystemIterator::SKIP_DOTS ) );
    foreach ( $files as $file ) {
        if ( $file->isFile() && $file->getExtension() === 'php' ) {
            $paths[] = $file->getPathname();
        }
    }
    $text = '';
    foreach ( $paths as $path ) {
        $text .= (string) file_get_contents( $path ) . "\n";
    }
    return $text;
}

function retired_surface_frontend_sources( string $dir ): string {
    $text = '';
    $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
    foreach ( $files as $file ) {
        if ( $file->isFile() && in_array( $file->getExtension(), [ 'ts', 'tsx', 'js', 'jsx' ], true ) ) {
            $text .= (string) file_get_contents( $file->getPathname() ) . "\n";
        }
    }
    return $text;
}

$php = retired_surface_php_sources( $plugin );
$inventory = (string) file_get_contents( $plugin . '/config/route-policy-inventory.json' );
$frontend = retired_surface_frontend_sources( $root . '/frontend/src' );
$index_css = (string) file_get_contents( $root . '/frontend/src/index.css' );

foreach ( [ 'can_view_group_topic', 'can_reply_group_topic', 'can_invite_external_to_topic' ] as $alias ) {
    retired_surface_assert(
        ! preg_match( '/^function ' . $alias . '\s*\(/m', $php ),
        "The unprefixed topic alias {$alias}() is defined again."
    );
}

foreach ( [ 'iarf_delete_replay_claim', 'iarf_group_admin_permissions', 'occurrence_context_is_supported', 'iarf_chat_legacy_migration_pending', 'group-single' ] as $name ) {
    retired_surface_assert( strpos( $php, $name ) === false, "{$name} is back in the plugin." );
}

foreach ( [ 'activity/upload', 'admin/users/pending', 'shared-meetings', 'meetings/shared' ] as $route ) {
    retired_surface_assert( strpos( $php, $route ) === false, "The retired route {$route} is registered again." );
    retired_surface_assert( strpos( $inventory, $route ) === false, "The route inventory lists the retired route {$route} again." );
}

retired_surface_assert( strpos( $frontend, 'uploadActivityFile' ) === false, 'The unused activity upload client is back.' );
retired_surface_assert( strpos( $frontend, 'admin/users/pending' ) === false, 'A client for the pending-members route is back.' );
retired_surface_assert( strpos( $frontend, 'activity/upload' ) === false, 'A client for the activity upload route is back.' );
retired_surface_assert( strpos( $index_css, 'group-single' ) === false, 'The group-single body class rules are back.' );

echo "Retired surfaces stay removed.\n";
