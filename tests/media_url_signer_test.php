<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['iarf_test_current_user_id'] = 0;
$GLOBALS['iarf_test_cookie_user_id'] = 0;
$GLOBALS['iarf_test_cookie_reads'] = 0;
// Accounts for the real approval authority in security-core.php: 1 is a site
// administrator (its own status reads pending; administrators pass anyway), 23
// an approved member, 31 pending and 32 suspended.
$GLOBALS['iarf_test_approval_status'] = [ 1 => 'pending', 23 => 'approved', 31 => 'pending', 32 => 'suspended' ];
$GLOBALS['iarf_test_administrators'] = [ 1 ];

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function sanitize_text_field( $value ) {
    return trim( (string) $value );
}

function absint( $value ) {
    return abs( (int) $value );
}

function get_current_user_id() {
    return (int) $GLOBALS['iarf_test_current_user_id'];
}

function wp_validate_auth_cookie( $cookie = '', $scheme = '' ) {
    assert( '' === $cookie && 'logged_in' === $scheme );
    $GLOBALS['iarf_test_cookie_reads']++;
    return (int) $GLOBALS['iarf_test_cookie_user_id'];
}

function add_filter( ...$args ) {}

function add_action( ...$args ) {}

function get_user_meta( $user_id, $key = '', $single = false ) {
    return 'iarf_approval_status' === $key ? ( $GLOBALS['iarf_test_approval_status'][ (int) $user_id ] ?? '' ) : '';
}

function get_option( $name, $default = false ) {
    return $default;
}

function user_can( $user_id, $capability ) {
    return in_array( (int) $user_id, $GLOBALS['iarf_test_administrators'], true );
}

function is_super_admin( $user_id = false ) {
    return false;
}

function get_current_blog_id() {
    return 7;
}

function wp_salt( $scheme = 'auth' ) {
    return 'test-salt-' . $scheme;
}

function apply_filters( $hook, $value ) {
    return $value;
}

function add_query_arg( $args, $url ) {
    return $url . ( strpos( $url, '?' ) === false ? '?' : '&' ) . http_build_query( $args );
}

function esc_url_raw( $url ) {
    return (string) $url;
}

final class IARF_Test_Request {
    private array $params;

    /** @param array<string, string> $headers Keyed as WordPress canonicalises them (sec_fetch_site). */
    public function __construct( array $params, private string $method = 'GET', private array $headers = [] ) {
        $this->params = $params;
    }

    public function get_method(): string { return $this->method; }

    public function get_param( $key ) {
        return $this->params[$key] ?? null;
    }

    public function get_header( $key ) {
        return $this->headers[ strtolower( str_replace( '-', '_', (string) $key ) ) ] ?? null;
    }
}

/** A request object that cannot report its headers. */
final class IARF_Test_Headerless_Request {
    public function get_method(): string { return 'GET'; }

    public function get_param( $key ) { return null; }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-url-signer.php';

function assert_signer( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Media URL signer test failed: {$message}\n" );
        exit( 1 );
    }
}

// Without the approval authority nobody is a member here.
assert_signer( IARF_Media_URL_Signer::approved_viewer_id( 23 ) === 0, 'an account must be a visitor when approval cannot be checked' );
$GLOBALS['iarf_test_cookie_user_id'] = 23;
assert_signer( IARF_Media_URL_Signer::authenticated_viewer_id( new IARF_Test_Request( [] ) ) === 0, 'a browser session must not count when approval cannot be checked' );
$GLOBALS['iarf_test_cookie_user_id'] = 0;
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security-core.php';

function request_from_url( string $url ): IARF_Test_Request {
    parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $params );
    return new IARF_Test_Request( $params );
}

$expiration = new ReflectionMethod( IARF_Media_URL_Signer::class, 'expiration_for' );
$expiration->setAccessible( true );
foreach ( [ 1, 2, 30, 300, 900, 3600 ] as $ttl ) {
    for ( $now = 1800000000; $now < 1800000600; $now++ ) {
        $expires = $expiration->invoke( null, $now, $ttl );
        assert_signer( $expires > $now && $expires <= $now + $ttl, 'reuse must never extend the configured signature lifetime' );
        assert_signer( $expires - $now >= (int) ceil( 2 * $ttl / 3 ), 'short TTLs must retain a useful validity window' );
    }
}
assert_signer(
    $expiration->invoke( null, 1800000000, 900 ) === $expiration->invoke( null, 1800000299, 900 ),
    'independent projections within five minutes must produce the same expiration'
);
assert_signer(
    $expiration->invoke( null, 1800000300, 900 ) > $expiration->invoke( null, 1800000299, 900 ),
    'the next reuse window must issue a fresh expiration'
);

$signed = IARF_Media_URL_Signer::build_url(
    'https://example.test/wp-json/iarf/v1/groups/13/avatar/thumb',
    'group_avatar',
    13,
    'thumb',
    8,
    3,
    1701
);

assert_signer( strpos( $signed, 'viewer=8' ) !== false, 'private URLs must identify the intended viewer' );
assert_signer( strpos( $signed, 'policy=3' ) !== false, 'private URLs must bind the policy generation' );
assert_signer(
    IARF_Media_URL_Signer::resolve_viewer_id( request_from_url( $signed ), 'group_avatar', 13, 'thumb', 3 ) === 8,
    'a valid signature must resolve the intended viewer'
);
assert_signer(
    IARF_Media_URL_Signer::resolve_viewer_id( request_from_url( $signed ), 'group_avatar', 13, 'full', 3 ) === 0,
    'a signature must not be reusable for another variant'
);
assert_signer(
    IARF_Media_URL_Signer::resolve_viewer_id( request_from_url( $signed ), 'group_avatar', 13, 'thumb', 4 ) === 0,
    'a policy generation change must invalidate an existing URL'
);

$tampered = str_replace( 'v=1701', 'v=1702', $signed );
assert_signer(
    IARF_Media_URL_Signer::resolve_viewer_id( request_from_url( $tampered ), 'group_avatar', 13, 'thumb', 3 ) === 0,
    'a content-version query parameter must be covered by the signature'
);

$public = IARF_Media_URL_Signer::build_url(
    'https://example.test/wp-json/iarf/v1/groups/4/avatar/full',
    'group_avatar',
    4,
    'full',
    0,
    2,
    99
);
assert_signer( strpos( $public, 'signature=' ) === false, 'public URLs must remain unsigned and cacheable' );
assert_signer( strpos( $public, 'policy=2' ) !== false, 'public URLs must carry the policy generation for cache busting' );

$GLOBALS['iarf_test_current_user_id'] = 23;
assert_signer(
    IARF_Media_URL_Signer::resolve_viewer_id( new IARF_Test_Request( [] ), 'group_avatar', 13, 'thumb', 3 ) === 23,
    'an authenticated REST request may use its current viewer identity'
);

$GLOBALS['iarf_test_current_user_id'] = 0;
$uuid = 'a3b2c1d0-1234-4abc-9def-0123456789ab';
$asset_url = IARF_Media_URL_Signer::build_url(
    'https://example.test/wp-json/iarf/v1/assets/' . $uuid . '/medium',
    'asset',
    $uuid,
    'medium',
    8,
    5,
    2
);
assert_signer(
    IARF_Media_URL_Signer::resolve_viewer_id( request_from_url( $asset_url ), 'asset', $uuid, 'medium', 5 ) === 8,
    'opaque UUID media identifiers must be signable'
);

$expired_params = [];
parse_str( (string) parse_url( $asset_url, PHP_URL_QUERY ), $expired_params );
$expired_params['expires'] = time() - 60;
assert_signer( IARF_Media_URL_Signer::resolve_viewer_id( new IARF_Test_Request( $expired_params ), 'asset', $uuid, 'medium', 5 ) === 0, 'anonymous expired links must remain denied' );
$GLOBALS['iarf_test_cookie_user_id'] = 23;
assert_signer( IARF_Media_URL_Signer::resolve_viewer_id( new IARF_Test_Request( $expired_params ), 'asset', $uuid, 'medium', 5 ) === 23, 'a valid browser session must use its own identity for an expired link' );
assert_signer( IARF_Media_URL_Signer::authenticated_viewer_id( new IARF_Test_Request( [], 'HEAD' ) ) === 23, 'HEAD downloads must accept a validated browser session' );
assert_signer( IARF_Media_URL_Signer::authenticated_viewer_id( new IARF_Test_Request( [], 'POST' ) ) === 0, 'browser session fallback must never authenticate a mutating request' );
$GLOBALS['iarf_test_cookie_user_id'] = 0;
assert_signer( IARF_Media_URL_Signer::resolve_viewer_id( new IARF_Test_Request( $expired_params ), 'asset', $uuid, 'medium', 5 ) === 0, 'revoked or invalid browser sessions must not bypass link expiry' );

// Fetch metadata: the session counts for the site's own pages and for a page
// opened from anywhere, never for another site's script, embed or frame, which
// could tell a refusal from a delivery.
$fetch_cases = [
    'no-metadata'                 => [ [], true ],
    'same-origin-image'           => [ [ 'sec-fetch-site' => 'same-origin', 'sec-fetch-mode' => 'no-cors', 'sec-fetch-dest' => 'image' ], true ],
    'same-origin-video'           => [ [ 'sec-fetch-site' => 'same-origin', 'sec-fetch-mode' => 'no-cors', 'sec-fetch-dest' => 'video' ], true ],
    'same-origin-fetch'           => [ [ 'sec-fetch-site' => 'same-origin', 'sec-fetch-mode' => 'cors', 'sec-fetch-dest' => 'empty' ], true ],
    'same-origin-frame'           => [ [ 'sec-fetch-site' => 'same-origin', 'sec-fetch-mode' => 'navigate', 'sec-fetch-dest' => 'iframe' ], true ],
    'typed-address'               => [ [ 'sec-fetch-site' => 'none', 'sec-fetch-mode' => 'navigate', 'sec-fetch-dest' => 'document' ], true ],
    'link-from-elsewhere'         => [ [ 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'navigate', 'sec-fetch-dest' => 'document' ], true ],
    'link-from-sibling-site'      => [ [ 'sec-fetch-site' => 'same-site', 'sec-fetch-mode' => 'navigate', 'sec-fetch-dest' => 'document' ], true ],
    'header-case-and-space'       => [ [ 'sec-fetch-site' => ' Cross-Site ', 'sec-fetch-mode' => 'NAVIGATE', 'sec-fetch-dest' => ' Document' ], true ],
    'cross-site-fetch'            => [ [ 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'cors', 'sec-fetch-dest' => 'empty' ], false ],
    'cross-site-no-cors-fetch'    => [ [ 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'no-cors', 'sec-fetch-dest' => 'empty' ], false ],
    'cross-site-image'            => [ [ 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'no-cors', 'sec-fetch-dest' => 'image' ], false ],
    'cross-site-video'            => [ [ 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'no-cors', 'sec-fetch-dest' => 'video' ], false ],
    'cross-site-frame'            => [ [ 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'navigate', 'sec-fetch-dest' => 'iframe' ], false ],
    'cross-site-navigate-no-dest' => [ [ 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'navigate' ], false ],
    'cross-site-document-no-nav'  => [ [ 'sec-fetch-site' => 'cross-site', 'sec-fetch-mode' => 'no-cors', 'sec-fetch-dest' => 'document' ], false ],
    'same-site-fetch'             => [ [ 'sec-fetch-site' => 'same-site', 'sec-fetch-mode' => 'cors', 'sec-fetch-dest' => 'empty' ], false ],
    'same-site-image'             => [ [ 'sec-fetch-site' => 'same-site', 'sec-fetch-mode' => 'no-cors', 'sec-fetch-dest' => 'image' ], false ],
    'same-site-video'             => [ [ 'sec-fetch-site' => 'same-site', 'sec-fetch-mode' => 'no-cors', 'sec-fetch-dest' => 'video' ], false ],
    'same-site-frame'             => [ [ 'sec-fetch-site' => 'same-site', 'sec-fetch-mode' => 'navigate', 'sec-fetch-dest' => 'iframe' ], false ],
    'unknown-site-value'          => [ [ 'sec-fetch-site' => 'elsewhere', 'sec-fetch-mode' => 'no-cors', 'sec-fetch-dest' => 'image' ], false ],
];
foreach ( $fetch_cases as $label => [ $headers, $honoured ] ) {
    $canonical = [];
    foreach ( $headers as $name => $value ) {
        $canonical[ str_replace( '-', '_', $name ) ] = $value;
    }
    foreach ( [ 'GET', 'HEAD' ] as $method ) {
        $GLOBALS['iarf_test_cookie_user_id'] = 23;
        $GLOBALS['iarf_test_cookie_reads'] = 0;
        $viewer = IARF_Media_URL_Signer::authenticated_viewer_id( new IARF_Test_Request( [], $method, $canonical ) );
        assert_signer( $viewer === ( $honoured ? 23 : 0 ), "fetch metadata {$label} ({$method}) must " . ( $honoured ? 'use' : 'not use' ) . ' the browser session' );
        assert_signer( $GLOBALS['iarf_test_cookie_reads'] === ( $honoured ? 1 : 0 ), "fetch metadata {$label} ({$method}) must read the session cookie only when it is honoured" );
    }
}
$GLOBALS['iarf_test_cookie_user_id'] = 23;
$GLOBALS['iarf_test_cookie_reads'] = 0;
foreach ( [ 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS' ] as $method ) {
    assert_signer( IARF_Media_URL_Signer::authenticated_viewer_id( new IARF_Test_Request( [], $method, [ 'sec_fetch_site' => 'same-origin' ] ) ) === 0, "a {$method} request must never use the browser session" );
}
assert_signer( IARF_Media_URL_Signer::authenticated_viewer_id( new IARF_Test_Headerless_Request() ) === 0, 'a request that cannot report its fetch metadata must not use the browser session' );
assert_signer( IARF_Media_URL_Signer::authenticated_viewer_id( null ) === 0, 'a missing request must not use the browser session' );
assert_signer( 0 === $GLOBALS['iarf_test_cookie_reads'], 'refused requests must not read the session cookie' );

// Signed addresses are not browser sessions: one minted for the viewer still
// works in another site's embed, and the session alone does not.
$member_url = IARF_Media_URL_Signer::build_url( 'https://example.test/wp-json/iarf/v1/groups/13/avatar/thumb', 'group_avatar', 13, 'thumb', 23, 3, 1 );
parse_str( (string) parse_url( $member_url, PHP_URL_QUERY ), $member_params );
$cross_site_image = [ 'sec_fetch_site' => 'cross-site', 'sec_fetch_mode' => 'no-cors', 'sec_fetch_dest' => 'image' ];
assert_signer( IARF_Media_URL_Signer::resolve_viewer_id( new IARF_Test_Request( $member_params, 'GET', $cross_site_image ), 'group_avatar', 13, 'thumb', 3 ) === 23, 'a valid signed address must resolve its viewer in another site\'s embed' );
assert_signer( IARF_Media_URL_Signer::resolve_viewer_id( new IARF_Test_Request( [], 'GET', $cross_site_image ), 'group_avatar', 13, 'thumb', 3 ) === 0, 'another site\'s embed must get the visitor\'s answer without a signed address' );
assert_signer( IARF_Media_URL_Signer::resolve_viewer_id( new IARF_Test_Request( [], 'GET', [ 'sec_fetch_site' => 'same-origin' ] ), 'group_avatar', 13, 'thumb', 3 ) === 23, 'the site\'s own page must use the browser session without a signed address' );

// Account approval, on every path that names a viewer.
$accounts = [
    'site administrator' => [ 1, 1 ],
    'approved member'    => [ 23, 23 ],
    'pending account'    => [ 31, 0 ],
    'suspended account'  => [ 32, 0 ],
];
foreach ( $accounts as $label => [ $user_id, $expected ] ) {
    assert_signer( IARF_Media_URL_Signer::approved_viewer_id( $user_id ) === $expected, "approved_viewer_id must " . ( $expected ? 'return' : 'refuse' ) . " a {$label}" );

    $GLOBALS['iarf_test_current_user_id'] = 0;
    $GLOBALS['iarf_test_cookie_user_id'] = $user_id;
    assert_signer( IARF_Media_URL_Signer::authenticated_viewer_id( new IARF_Test_Request( [], 'GET', [ 'sec_fetch_site' => 'same-origin' ] ) ) === $expected, "the browser session path must " . ( $expected ? 'return' : 'refuse' ) . " a {$label}" );
    assert_signer( IARF_Media_URL_Signer::authenticated_viewer_id( new IARF_Test_Request( [] ) ) === $expected, "a browser without fetch metadata must " . ( $expected ? 'return' : 'refuse' ) . " a {$label}" );

    $GLOBALS['iarf_test_cookie_user_id'] = 0;
    $GLOBALS['iarf_test_current_user_id'] = $user_id;
    $GLOBALS['iarf_test_cookie_reads'] = 0;
    assert_signer( IARF_Media_URL_Signer::authenticated_viewer_id( new IARF_Test_Request( [] ) ) === $expected, "the current-user path must " . ( $expected ? 'return' : 'refuse' ) . " a {$label}" );
    assert_signer( 0 === $GLOBALS['iarf_test_cookie_reads'], "the current-user path must not consult the session cookie for a {$label}" );

    $GLOBALS['iarf_test_current_user_id'] = 0;
    $signed_for_account = IARF_Media_URL_Signer::build_url( 'https://example.test/wp-json/iarf/v1/assets/' . $uuid . '/medium', 'asset', $uuid, 'medium', $user_id, 5, 2 );
    assert_signer( strpos( $signed_for_account, 'signature=' ) !== false, "an address for a {$label} must be signed for the test to mean anything" );
    assert_signer( IARF_Media_URL_Signer::resolve_viewer_id( request_from_url( $signed_for_account ), 'asset', $uuid, 'medium', 5 ) === $expected, "a valid signed address must " . ( $expected ? 'resolve' : 'refuse' ) . " a {$label}" );
}

// A pending account that also holds a session cookie stays a visitor.
$GLOBALS['iarf_test_current_user_id'] = 31;
$GLOBALS['iarf_test_cookie_user_id'] = 31;
assert_signer( IARF_Media_URL_Signer::resolve_viewer_id( new IARF_Test_Request( [] ), 'asset', $uuid, 'medium', 5 ) === 0, 'a pending account with a nonce and a session must stay a visitor' );
$GLOBALS['iarf_test_current_user_id'] = 0;

// An address minted while the member was approved stops working when the
// account is suspended.
$GLOBALS['iarf_test_cookie_user_id'] = 0;
$before_suspension = IARF_Media_URL_Signer::build_url( 'https://example.test/wp-json/iarf/v1/assets/' . $uuid . '/medium', 'asset', $uuid, 'medium', 23, 5, 2 );
assert_signer( IARF_Media_URL_Signer::resolve_viewer_id( request_from_url( $before_suspension ), 'asset', $uuid, 'medium', 5 ) === 23, 'an approved member\'s signed address must work' );
$GLOBALS['iarf_test_approval_status'][23] = 'suspended';
assert_signer( IARF_Media_URL_Signer::resolve_viewer_id( request_from_url( $before_suspension ), 'asset', $uuid, 'medium', 5 ) === 0, 'a signed address must stop working once its member is suspended' );
$GLOBALS['iarf_test_approval_status'][23] = 'approved';

echo "Media URL signer test passed (signatures, fetch metadata, account approval).\n";
