<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

// Filters run in priority order, as WordPress runs them, so a test sees what a page would receive.
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    $GLOBALS['gravatar_privacy_filters'][ $hook ][ $priority ][] = $callback;
    return true;
}

function apply_filters( string $hook, $value, ...$args ) {
    $by_priority = $GLOBALS['gravatar_privacy_filters'][ $hook ] ?? [];
    ksort( $by_priority );
    foreach ( $by_priority as $callbacks ) {
        foreach ( $callbacks as $callback ) {
            $value = $callback( $value, ...$args );
        }
    }
    return $value;
}

// The local picture BuddyPress uses for a member without a photo; the small one at 50 pixels and under.
function bp_core_avatar_default( string $type = 'gravatar', array $params = [] ): string {
    $size = (int) ( $params['width'] ?? 0 ) <= 50 ? '-50' : '';
    return 'https://example.test/wp-content/plugins/buddypress/bp-core/images/mystery-man' . $size . '.jpg';
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/avatar-privacy.php';

function gravatar_privacy_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Gravatar privacy check failed: {$message}\n" );
        exit( 1 );
    }
}

$email    = 'member@example.test';
$hash     = md5( strtolower( $email ) );
$gravatar = 'https://secure.gravatar.com/avatar/' . $hash . '?d=mm&s=48';
$photo    = 'https://example.test/wp-content/uploads/avatars/7/thumb.jpg';

// WordPress passes its avatar data through the get_avatar_data filter, whatever path produced the URL.
$avatar_url = static fn( string $url, $id_or_email, int $size ): string =>
    apply_filters( 'get_avatar_data', [ 'url' => $url, 'size' => $size ], $id_or_email )['url'];

gravatar_privacy_assert( false === iarf_gravatar_enabled(), 'Gravatar is off unless a site turns it on.' );
gravatar_privacy_assert( true === apply_filters( 'bp_core_fetch_avatar_no_grav', false, [] ), 'BuddyPress is told not to build Gravatar URLs.' );

$small = $avatar_url( $gravatar, $email, 48 );
gravatar_privacy_assert( ! str_contains( $small, 'gravatar' ) && ! str_contains( $small, $hash ), 'A Gravatar URL carrying the email hash never reaches the page.' );
gravatar_privacy_assert( 'https://example.test/wp-content/plugins/buddypress/bp-core/images/mystery-man-50.jpg' === $small, 'A member without a photo gets the small local picture at 48 pixels.' );

$large = $avatar_url( str_replace( 's=48', 's=150', $gravatar ), $email, 150 );
gravatar_privacy_assert( str_contains( $large, 'mystery-man.jpg' ) && ! str_contains( $large, $hash ), 'A member without a photo gets the full-size local picture at 150 pixels.' );

gravatar_privacy_assert( $photo === $avatar_url( $photo, 7, 96 ), 'An uploaded photo is kept as it is.' );
gravatar_privacy_assert( '' === $avatar_url( '', $email, 96 ), 'An avatar without a URL stays without one.' );

// What was stored while Gravatar was still on: a published course, a calendar entry.
$stored = [ 'title' => 'About gravatar.com/ addresses', 'people' => [ [ 'name' => 'Ada', 'photo_url' => '//www.gravatar.com/avatar/' . $hash . '?s=300&' ], [ 'name' => 'Ben', 'photo_url' => $photo ], [ 'name' => 'Cleo', 'photo_url' => $gravatar ] ], 'id' => 7 ];
$read   = iarf_without_gravatar_addresses( $stored );
gravatar_privacy_assert( [ '', $photo, '' ] === array_column( $read['people'], 'photo_url' ), 'A stored Gravatar address is emptied when it is read, and an uploaded photo is kept.' );
gravatar_privacy_assert( $stored['title'] === $read['title'] && 7 === $read['id'] && ! str_contains( (string) json_encode( $read ), $hash ), 'The rest of the record is kept, and no hash is left.' );
$links = [ 'links' => [ 'https://gravatar.com/annasmith' ], 'body' => '//gravatar.com/ is a site for profiles' ];
gravatar_privacy_assert( $links === iarf_without_gravatar_addresses( $links ), 'A link to a Gravatar profile, and a text about Gravatar, stay.' );
gravatar_privacy_assert( null === iarf_without_gravatar_addresses( null ), 'A record that is missing stays missing.' );

add_filter( 'iarf_gravatar_enabled', static fn(): bool => true );
gravatar_privacy_assert( true === iarf_gravatar_enabled(), 'A site can turn Gravatar on through the filter.' );
gravatar_privacy_assert( $gravatar === $avatar_url( $gravatar, $email, 48 ), 'With Gravatar turned on, its URLs are left as they are.' );
gravatar_privacy_assert( false === apply_filters( 'bp_core_fetch_avatar_no_grav', false, [] ), 'With Gravatar turned on, BuddyPress keeps its own setting.' );

gravatar_privacy_assert( $stored === iarf_without_gravatar_addresses( $stored ), 'With Gravatar turned on, stored addresses are left as they are.' );

echo "Gravatar privacy checks passed.\n";
