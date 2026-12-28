<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$path = $root . '/wp-content/plugins/iarf-network/inc/services/class-user-avatar-media-service.php';
$source = file_get_contents( $path );
if ( false === $source ) {
    fwrite( STDERR, "Cannot read user avatar media service.\n" );
    exit( 1 );
}

$checks = [
    'BuddyPress uploads enqueue avatar work' => "/'bp_members_avatar_uploaded'/",
    'BuddyPress deletion retires canonical avatars' => "/'bp_core_delete_existing_avatar'/",
    'WordPress avatar URLs use canonical display assets' => "/'get_avatar_url'/",
    'BuddyPress avatar URLs use canonical display assets' => "/'bp_core_fetch_avatar_url'/",
    'BuddyPress avatar HTML uses canonical display assets' => "/'bp_core_fetch_avatar'/",
    'avatar masters are separate private objects' => "/'user_avatar_master'.*'user_private'/s",
    'display avatars are separate public objects' => "/'user_avatar'.*'user_avatar_public'/s",
    'display avatars use generic portable delivery' => '/IARF_Media_Delivery_Service::url_for\s*\(/',
    'avatar storage uses the portable manager' => '/IARF_Media_Storage_Manager::preferred_driver\s*\(/',
    'avatar storage copies are checksum verified' => '/user_avatar_storage_verification_failed/',
    'avatar derivatives are created in background jobs' => '/IARF_Media_Job_Dispatcher::schedule_user_avatar\s*\(/',
    'existing avatars have a copy-first migration command' => "/migrate-user-avatars/",
];

$failures = [];
foreach ( $checks as $name => $pattern ) {
    if ( ! preg_match( $pattern, $source ) ) $failures[] = $name;
}
if ( $failures ) {
    fwrite( STDERR, "User avatar media contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'User avatar media contract passed (' . count( $checks ) . " checks).\n";
