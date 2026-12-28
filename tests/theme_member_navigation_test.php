<?php

/**
 * The links the Network gives the theme for its phone menu.
 *
 * Called as the theme calls it: apply_filters( 'iarf_theme_member_navigation',
 * [ 'heading' => '', 'links' => [] ] ), and read as the theme reads it: a heading, and links of
 * key, label and URL. The theme prints them in parts/utility-bar.php and has an icon for each key.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['member_navigation'] = [ 'filters' => [], 'user' => 0, 'approved' => true ];

function add_filter( $tag, $callback ) {
    $GLOBALS['member_navigation']['filters'][ $tag ] = $callback;
}
function __( $text, $domain ) {
    return $text;
}
function home_url( $path = '' ) {
    return 'https://site.example' . $path;
}
function wp_get_current_user() {
    return new class( $GLOBALS['member_navigation']['user'] ) {
        public string $user_nicename = 'ana maria';
        public function __construct( public int $ID ) {}
        public function exists(): bool {
            return $this->ID > 0;
        }
    };
}
function iarf_user_is_approved( $user_id ) {
    return $GLOBALS['member_navigation']['approved'];
}
function iarf_network_name(): string {
    return 'Example Network';
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/theme-member-navigation.php';

function member_navigation_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$empty = [ 'heading' => '', 'links' => [] ];
$ask   = static fn() => $GLOBALS['member_navigation']['filters']['iarf_theme_member_navigation']( $empty );

member_navigation_check( $empty === $ask(), 'A visitor gets no member links.' );

$GLOBALS['member_navigation']['user'] = 7;
$navigation = $ask();
member_navigation_check( 'Example Network' === $navigation['heading'], 'The heading is the name of the network.' );
member_navigation_check(
    [ 'activity', 'groups', 'messages', 'notifications' ] === array_column( $navigation['links'], 'key' ),
    'The four places have the keys the theme has icons for.'
);
foreach ( $navigation['links'] as $link ) {
    member_navigation_check( [ 'key', 'label', 'url' ] === array_keys( $link ), 'A link is a key, a label and a URL.' );
    member_navigation_check( str_starts_with( $link['url'], 'https://site.example/network/' ), 'A link leads into the app.' );
}
member_navigation_check(
    'https://site.example/network/members/ana%20maria/notifications' === $navigation['links'][3]['url'],
    'Notifications belong to the member who reads.'
);

$GLOBALS['member_navigation']['approved'] = false;
member_navigation_check( $empty === $ask(), 'Somebody who waits for approval gets no links to places they cannot open.' );

echo "Theme member navigation passed.\n";
