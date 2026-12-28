<?php
/**
 * App chrome for signed-in Network app routes (N-02, decision D9).
 *
 * The theme's app-shell.php gives signed-in members a slim header and no
 * public footer on Network app routes. Signed-out visitors keep the public
 * site chrome everywhere, and every route listed as public keeps it too:
 * the register shell, Google onboarding, the public course catalogue and
 * a public course overview, a public poll and the translations page.
 * Ordinary pages (calendar shadow posts, /online-worship/) are not app
 * requests and never take the app template.
 *
 * Shared shape with the theme: the template file is app-shell.php, the
 * body class added when it is used is iarf-app-chrome, and the theme
 * publishes the slim header height as --iarf-header-offset (56px, 52px
 * on phones) from assets/src/scss/layout/_app-shell.scss. The header
 * carries the search trigger (data-iarf-search-trigger with
 * data-iarf-search-scope="global"), the theme language control and the
 * account menu, and no #sidebar-toggle: the app supplies its own toggle
 * through StandaloneNavigationToggle when the host header has none.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The request path with any accepted language prefix removed, so the
 * public-route checks below match bare and prefixed addresses alike.
 *
 * @return string
 */
function iarf_network_app_chrome_bare_path() {
    $path = iarf_network_request_path();
    if ( function_exists( 'iarf_network_bare_request_path' ) ) {
        $path = iarf_network_bare_request_path( $path );
    }
    return (string) $path;
}

/**
 * Whether the request is the translations page, which signed-out visitors
 * read as a public page and signed-in reviewers reach within the public
 * chrome (listed as public in N-02).
 *
 * @return bool
 */
function iarf_network_is_translations_route() {
    // The request path is taken from the site's root, so the Network's root is always /network.
    $root = '/network';
    $path = iarf_network_app_chrome_bare_path();
    return '' !== $path && untrailingslashit( $path ) === $root . '/translations';
}

/**
 * Whether this request draws the Network app chrome instead of the public
 * site chrome: a signed-in member on a Network app route that is not one
 * of the public routes listed above.
 *
 * @return bool
 */
function iarf_network_request_uses_app_chrome() {
    if ( ! is_user_logged_in() ) {
        return false;
    }
    if ( iarf_network_request_is_register_shell() ) {
        return false;
    }
    if ( class_exists( 'IARF_Identity_Presentation' ) && IARF_Identity_Presentation::is_onboarding() ) {
        return false;
    }

    $path = iarf_network_request_path();
    $bare = iarf_network_app_chrome_bare_path();
    $root = '/network';

    if ( iarf_network_is_public_poll_route() ) {
        return false;
    }
    if ( iarf_network_is_public_roster_share_route() ) {
        return false;
    }
    if ( 1 === preg_match( '#^' . preg_quote( $root, '#' ) . '/poll/[^/]+/[^/]+/?$#', $bare ) ) {
        return false;
    }
    if ( iarf_network_is_translations_route() ) {
        return false;
    }
    if ( function_exists( 'iarf_lms_is_public_catalogue_route' ) && iarf_lms_is_public_catalogue_route() ) {
        return false;
    }
    // Only the overview is the public course page; its learner sub-routes
    // are app pages for a signed-in member.
    if ( false !== strpos( $path, '/courses/' )
        && function_exists( 'iarf_get_current_public_course_for_seo' )
        && function_exists( 'iarf_lms_is_course_overview_route' )
    ) {
        $course = iarf_get_current_public_course_for_seo();
        if ( $course && iarf_lms_is_course_overview_route( $course ) ) {
            return false;
        }
    }

    $is_app_request = (bool) get_query_var( 'iarf_network_app' );
    $is_network_route = function_exists( 'iarf_network_path_is_route' )
        && ! iarf_network_is_prefixed_not_found()
        && iarf_network_path_is_route( $path, 'network' );
    return $is_app_request || $is_network_route;
}

/**
 * Choose the template for an app request. A signed-in member on an app
 * route gets app-shell.php when the theme provides it, falling back to
 * page.php and then index.php so an older theme keeps today's public
 * chrome whichever repository deploys first. Every other app request
 * (signed-out visitors and the public routes) keeps page.php, exactly as
 * the template filter forced it before app chrome existed. This filter
 * is only registered for app and register requests.
 *
 * @param string $template Template WordPress selected.
 * @return string
 */
function iarf_network_app_chrome_template( $template ) {
    $candidates = iarf_network_request_uses_app_chrome()
        ? array( 'app-shell.php', 'page.php', 'index.php' )
        : array( 'page.php', 'index.php' );
    $located = locate_template( $candidates );
    return $located ? $located : $template;
}

/**
 * Add iarf-app-chrome to the body classes when the app template will be
 * used, so the theme can publish the slim header's offset.
 *
 * @param array<int,string> $classes Body classes.
 * @return array<int,string>
 */
function iarf_network_app_chrome_body_classes( $classes ) {
    if ( iarf_network_request_uses_app_chrome() && locate_template( array( 'app-shell.php' ) ) ) {
        $classes[] = 'iarf-app-chrome';
    }
    return $classes;
}
add_filter( 'body_class', 'iarf_network_app_chrome_body_classes' );

/**
 * Whether WordPress's admin bar shows on this request.
 *
 * The bar stays off the Network's own pages, so the app is never drawn under it. Elsewhere WordPress decides,
 * unless the site hides the bar on every page (see inc/site-values.php).
 *
 * @param bool $show Whether WordPress would show the bar.
 * @return bool
 */
function iarf_network_show_admin_bar( $show ) {
    if ( iarf_network_is_full_app_request() ) {
        return false;
    }
    return iarf_network_admin_bar_hidden_everywhere() ? false : (bool) $show;
}
add_filter( 'show_admin_bar', 'iarf_network_show_admin_bar' );
