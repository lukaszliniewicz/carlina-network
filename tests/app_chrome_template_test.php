<?php

/**
 * App chrome template choice (N-02, D9).
 *
 * Signed-in members on Network app routes get the theme's app-shell.php;
 * signed-out visitors, the register shell, onboarding, the public course
 * catalogue and overview, a public poll and translations keep page.php;
 * a theme without app-shell.php falls back to page.php. The body class
 * iarf-app-chrome appears only when app-shell.php will be used.
 *
 * The request predicates this choice composes live in files the full
 * plugin loads; here they are doubled from the same paths and flags the
 * rewrites produce, and the wiring in iarf-network.php is asserted from
 * source. Production behaviour of each predicate is covered by its own
 * tests (course equivalents, identity presentation, LMS SEO).
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['iarf_chrome'] = array(
    'logged_in'         => false,
    'query_vars'        => array(),
    'theme_files'       => array( 'app-shell.php', 'page.php', 'index.php' ),
    'last_locate_args'  => null,
    'filters'           => array(),
    'catalogue'         => false,
    'overview'          => false,
    'course'            => null,
    'onboarding'        => false,
    'prefixed_not_found' => false,
    'languages'         => array( 'pl', 'de' ),
);

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['iarf_chrome']['filters'][ $tag ][] = $callback;
    return true;
}

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
    return add_filter( $tag, $callback, $priority, $accepted_args );
}

function is_user_logged_in() {
    return (bool) $GLOBALS['iarf_chrome']['logged_in'];
}

function get_query_var( $key ) {
    return $GLOBALS['iarf_chrome']['query_vars'][ $key ] ?? '';
}

function locate_template( $templates ) {
    $GLOBALS['iarf_chrome']['last_locate_args'] = $templates;
    foreach ( (array) $templates as $template ) {
        if ( in_array( $template, $GLOBALS['iarf_chrome']['theme_files'], true ) ) {
            return '/theme/' . $template;
        }
    }
    return '';
}

function home_url( $path = '' ) {
    return 'https://iarf.test' . ( '' === (string) $path ? '' : '/' . ltrim( (string) $path, '/' ) );
}

function wp_parse_url( $url, $component = -1 ) {
    return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component );
}

function untrailingslashit( $value ) {
    return rtrim( (string) $value, '/' );
}

function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}

function wp_unslash( $value ) {
    return $value;
}

/* Mirrors iarf-network.php (loaded by the plugin in production). */
function iarf_network_request_path() {
    return isset( $_SERVER['REQUEST_URI'] )
        ? ( wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) ?: '' )
        : '';
}

/* Mirrors the public poll route regex in iarf-network.php. */
function iarf_network_is_public_poll_route() {
    return (bool) preg_match( '#^/network/poll/[^/]+/[^/]+/?$#', iarf_network_request_path() );
}

/* Mirrors the public roster share route regex in iarf-network.php. */
function iarf_network_is_public_roster_share_route() {
    return (bool) preg_match( '#^/network/roster/share/[^/]+/?$#', iarf_network_request_path() );
}

/* Whole-segment route matching with an optional language prefix, as
 * iarf_network_path_is_route() documents. */
function iarf_network_path_is_route( string $path, string $segment ): bool {
    return 1 === preg_match( '#^/(?:(?:' . implode( '|', $GLOBALS['iarf_chrome']['languages'] ) . ')/)?' . preg_quote( $segment, '#' ) . '(?:/|$)#', $path );
}

function iarf_network_is_prefixed_not_found() {
    return (bool) $GLOBALS['iarf_chrome']['prefixed_not_found'];
}

function iarf_network_bare_request_path( string $path ): string {
    if ( 1 === preg_match( '#^/([a-z]{2,3})(/.*)$#D', $path, $parts ) && in_array( $parts[1], $GLOBALS['iarf_chrome']['languages'], true ) ) {
        return $parts[2];
    }
    return $path;
}

/* Mirrors the register shell check in course-equivalents.php. */
function iarf_network_request_is_register_shell(): bool {
    if ( iarf_network_is_prefixed_not_found() ) {
        return false;
    }
    return iarf_network_path_is_route( iarf_network_request_path(), 'register' );
}

function iarf_lms_is_public_catalogue_route() {
    return (bool) $GLOBALS['iarf_chrome']['catalogue'];
}

function iarf_get_current_public_course_for_seo() {
    return $GLOBALS['iarf_chrome']['course'];
}

function iarf_lms_is_course_overview_route( $course ) {
    return null !== $course && (bool) $GLOBALS['iarf_chrome']['overview'];
}

final class IARF_Identity_Presentation {
    public static function is_onboarding(): bool {
        return (bool) $GLOBALS['iarf_chrome']['onboarding'];
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/app-chrome.php';

function app_chrome_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "App chrome template test failed: {$message}\n" );
        exit( 1 );
    }
}

function app_chrome_scenario( array $overrides ): void {
    $GLOBALS['iarf_chrome'] = array_merge( $GLOBALS['iarf_chrome'], array(
        'logged_in'          => false,
        'query_vars'         => array(),
        'theme_files'        => array( 'app-shell.php', 'page.php', 'index.php' ),
        'catalogue'          => false,
        'overview'           => false,
        'course'             => null,
        'onboarding'         => false,
        'prefixed_not_found' => false,
    ), $overrides );
}

function app_chrome_template_for( string $uri, array $overrides ): string {
    app_chrome_scenario( $overrides );
    $_SERVER['REQUEST_URI'] = $uri;
    return (string) iarf_network_app_chrome_template( '/original/template.php' );
}

function app_chrome_classes_for( string $uri, array $overrides ): array {
    app_chrome_scenario( $overrides );
    $_SERVER['REQUEST_URI'] = $uri;
    return iarf_network_app_chrome_body_classes( array( 'existing' ) );
}

/* The body class filter is registered when the plugin loads the file. */
app_chrome_check(
    in_array( 'iarf_network_app_chrome_body_classes', $GLOBALS['iarf_chrome']['filters']['body_class'] ?? array(), true ),
    'loading app-chrome.php must register the body_class filter'
);

/* Signed in on an app route: app-shell.php, with the exact locate order. */
$template = app_chrome_template_for( '/network/activity', array(
    'logged_in'  => true,
    'query_vars' => array( 'iarf_network_app' => '1' ),
) );
app_chrome_check( '/theme/app-shell.php' === $template, 'a signed-in member on an app route must get app-shell.php' );
app_chrome_check(
    array( 'app-shell.php', 'page.php', 'index.php' ) === $GLOBALS['iarf_chrome']['last_locate_args'],
    'the signed-in locate order must be app-shell.php, page.php, index.php'
);
$classes = app_chrome_classes_for( '/network/activity', array(
    'logged_in'  => true,
    'query_vars' => array( 'iarf_network_app' => '1' ),
) );
app_chrome_check( in_array( 'iarf-app-chrome', $classes, true ) && in_array( 'existing', $classes, true ), 'the app template adds iarf-app-chrome and keeps other classes' );

/* A theme without app-shell.php falls back to today's chrome. */
$template = app_chrome_template_for( '/network/activity', array(
    'logged_in'   => true,
    'query_vars'  => array( 'iarf_network_app' => '1' ),
    'theme_files' => array( 'page.php', 'index.php' ),
) );
app_chrome_check( '/theme/page.php' === $template, 'without app-shell.php the choice must fall back to page.php' );
$classes = app_chrome_classes_for( '/network/activity', array(
    'logged_in'   => true,
    'query_vars'  => array( 'iarf_network_app' => '1' ),
    'theme_files' => array( 'page.php', 'index.php' ),
) );
app_chrome_check( ! in_array( 'iarf-app-chrome', $classes, true ), 'no iarf-app-chrome class when the app template is not used' );

/* Signed out on an app route (the sign-in prompt): public chrome. */
$template = app_chrome_template_for( '/network/activity', array(
    'logged_in'  => false,
    'query_vars' => array( 'iarf_network_app' => '1' ),
) );
app_chrome_check( '/theme/page.php' === $template, 'a signed-out visitor must keep page.php' );
app_chrome_check(
    array( 'page.php', 'index.php' ) === $GLOBALS['iarf_chrome']['last_locate_args'],
    'the signed-out locate order must stay page.php, index.php'
);

/* The register shell keeps page.php, signed in or out. */
foreach ( array( true, false ) as $logged_in ) {
    $template = app_chrome_template_for( '/register', array(
        'logged_in'  => $logged_in,
        'query_vars' => array( 'iarf_network_app' => '1' ),
    ) );
    app_chrome_check( '/theme/page.php' === $template, 'the register shell must keep page.php' );
}

/* Onboarding keeps page.php. */
$template = app_chrome_template_for( '/network/google-onboarding', array(
    'logged_in'  => true,
    'query_vars' => array( 'iarf_network_app' => '1' ),
    'onboarding' => true,
) );
app_chrome_check( '/theme/page.php' === $template, 'onboarding must keep page.php' );

/* A public poll keeps page.php, bare and language-prefixed. */
foreach ( array( '/network/poll/spring/vote', '/pl/network/poll/spring/vote' ) as $uri ) {
    $template = app_chrome_template_for( $uri, array(
        'logged_in'  => true,
        'query_vars' => array( 'iarf_network_app' => '1' ),
    ) );
    app_chrome_check( '/theme/page.php' === $template, "a public poll ({$uri}) must keep page.php" );
}

/* The public catalogue and a public course overview keep page.php. */
$template = app_chrome_template_for( '/network/courses', array(
    'logged_in'  => true,
    'query_vars' => array( 'iarf_network_app' => '1' ),
    'catalogue'  => true,
) );
app_chrome_check( '/theme/page.php' === $template, 'the public catalogue must keep page.php' );

$template = app_chrome_template_for( '/network/courses/intro', array(
    'logged_in'  => true,
    'query_vars' => array( 'iarf_network_app' => '1' ),
    'course'     => (object) array( 'id' => 3 ),
    'overview'   => true,
) );
app_chrome_check( '/theme/page.php' === $template, 'a public course overview must keep page.php' );

/* A signed-in member inside that course is on an app page again. */
$template = app_chrome_template_for( '/network/courses/intro/content/session-1', array(
    'logged_in'  => true,
    'query_vars' => array( 'iarf_network_app' => '1' ),
    'course'     => (object) array( 'id' => 3 ),
    'overview'   => false,
) );
app_chrome_check( '/theme/app-shell.php' === $template, 'a course sub-route for a member must get app-shell.php' );

/* Translations keep page.php. */
$template = app_chrome_template_for( '/network/translations', array(
    'logged_in'  => true,
    'query_vars' => array( 'iarf_network_app' => '1' ),
) );
app_chrome_check( '/theme/page.php' === $template, 'translations must keep page.php' );

/* Ordinary pages are not app requests. */
foreach ( array( '/online-worship/', '/events/spring-workshop/' ) as $uri ) {
    $template = app_chrome_template_for( $uri, array(
        'logged_in'  => true,
        'query_vars' => array(),
    ) );
    app_chrome_check( '/theme/page.php' === $template, "an ordinary page ({$uri}) must keep page.php" );
}

/* A language-prefixed app route still gets the app template. */
$template = app_chrome_template_for( '/pl/network/activity', array(
    'logged_in'  => true,
    'query_vars' => array(),
) );
app_chrome_check( '/theme/app-shell.php' === $template, 'a prefixed app route must get app-shell.php' );

/* A theme with neither template leaves WordPress's choice alone. */
$template = app_chrome_template_for( '/network/activity', array(
    'logged_in'   => true,
    'query_vars'  => array( 'iarf_network_app' => '1' ),
    'theme_files' => array(),
) );
app_chrome_check( '/original/template.php' === $template, 'with no locatable template the original must stand' );

/* Wiring in the plugin entry file. */
$plugin = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/iarf-network.php' );
app_chrome_check(
    1 === preg_match( "/require_once plugin_dir_path\\( __FILE__ \\) \\. 'inc\\/app-chrome\\.php';/", $plugin ),
    'the plugin must load inc/app-chrome.php'
);
app_chrome_check(
    false !== strpos( $plugin, 'return iarf_network_app_chrome_template( $template );' ),
    'template_include must delegate to the app chrome choice'
);
app_chrome_check(
    false === strpos( $plugin, "locate_template( array( 'page.php', 'index.php' ) )" ),
    'the old forced locate list must be gone from the entry file'
);

echo "App chrome template passed.\n";
