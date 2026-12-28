<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$path = $root . '/wp-content/plugins/iarf-network/inc/services/class-group-avatar-derivative-service.php';
$source = file_get_contents( $path );
if ( false === $source ) {
    fwrite( STDERR, "Cannot read group avatar derivative service.\n" );
    exit( 1 );
}

$checks = [
    'private avatar URLs use the shared media signer' => '/IARF_Media_URL_Signer::build_url\s*\(/',
    'avatar requests resolve signed viewer identity' => '/IARF_Media_URL_Signer::resolve_viewer_id\s*\(/',
    'avatar signatures bind a policy generation' => '/GROUPMETA_POLICY_GENERATION/',
    'group visibility changes invalidate signed URLs' => '/groups_group_after_save/',
    'avatar replacement invalidates signed URLs' => '/groups_avatar_uploaded/',
    'public policy-bound avatars have a short cache lifetime' => "/public, max-age=60, must-revalidate/",
    'avatar routes accept head requests' => "/'methods'\s*=>\s*\[\s*'GET',\s*'HEAD'\s*\]/",
    'conditional requests expose etags' => "/header\( 'ETag: '/",
    'unauthorized private avatars do not disclose existence' => "/'avatar_not_found'.*'status'\s*=>\s*404/s",
    'canonical group avatars use generic portable delivery' => '/IARF_Media_Delivery_Service::url_for\s*\(/',
    'canonical group avatars use safe storage drivers' => '/IARF_Media_Storage_Manager::preferred_driver\s*\(/',
    'canonical group avatars retain dynamic group references' => "/'reference_type'\s*=>\s*'group_avatar'/",
    'group avatar copies are checksum verified' => '/group_avatar_storage_verification_failed/',
    'group avatar work uses the durable dispatcher' => '/IARF_Media_Job_Dispatcher::schedule_group_avatar\s*\(/',
    'BuddyPress group avatar URLs use canonical delivery' => "/bp_core_fetch_avatar_url.*filter_bp_avatar_url/",
    'BuddyPress group avatar HTML uses canonical delivery' => "/bp_core_fetch_avatar'.*filter_bp_avatar_html/",
    'private avatar uploads are staged outside the webroot' => '/quarantine_private_source\s*\(\s*\$group_id,\s*true\s*\)/',
    'private source moves are checksum verified' => '/group_avatar_quarantine_verification_failed/',
    'visibility changes protect legacy private sources' => '/protect_after_visibility_change\s*\(/',
    'private source migration is available through CLI' => '/protect-private-group-avatar-sources/',
    'private source exposure is reported for release gating' => '/private_source_status\s*\(/',
    'legacy edge cache can be purged during migration' => "/'purge-cache'/",
    'edge cache purges are batched for Cloudflare limits' => '/array_chunk\(\s*\$purge_urls,\s*30\s*\)/',
];

$failures = [];
foreach ( $checks as $name => $pattern ) {
    if ( ! preg_match( $pattern, $source ) ) {
        $failures[] = $name;
    }
}

if ( $failures ) {
    fwrite( STDERR, "Group avatar delivery contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Group avatar delivery contract passed (' . count( $checks ) . " checks).\n";
