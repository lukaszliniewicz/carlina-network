<?php
/**
 * Plugin Name: Carlina Network
 * Plugin URI: https://github.com/lukaszliniewicz/carlina-network
 * Description: A members' network for BuddyPress sites: feed, groups, messages, calendar, meetings, courses and a member directory in one app.
 * Version: 1.1.897
 * Requires at least: 6.9
 * Requires PHP: 8.3
 * Requires Plugins: buddypress
 * Author: Lukasz Liniewicz
 * Author URI: https://github.com/lukaszliniewicz
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: iarf-network
 * Update URI: https://github.com/lukaszliniewicz/carlina-network
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// The Network's version, and the number of its extension API: docs/EXTENDING.md lists the names that API stands for.
define( 'IARF_NETWORK_VERSION', '1.1.897' );
define( 'IARF_NETWORK_API', 1 );

require_once plugin_dir_path( __FILE__ ) . 'inc/rewrites.php';
require_once plugin_dir_path( __FILE__ ) . 'inc/buddypress-components.php';
require_once plugin_dir_path( __FILE__ ) . 'inc/lifecycle.php';
require_once plugin_dir_path( __FILE__ ) . 'inc/app-chrome.php';
require_once plugin_dir_path( __FILE__ ) . 'inc/theme-member-navigation.php';
require_once plugin_dir_path( __FILE__ ) . 'inc/appearance.php';
require_once plugin_dir_path( __FILE__ ) . 'inc/localisation.php';

/**
 * Initialize Plugin Loader
 */
require_once plugin_dir_path( __FILE__ ) . 'inc/class-iarf-plugin-loader.php';
if ( class_exists( 'IARF_Plugin_Loader' ) ) {
    IARF_Plugin_Loader::instance();
}

register_activation_hook( __FILE__, 'iarf_network_activate' );
register_deactivation_hook( __FILE__, 'iarf_network_deactivate' );
if ( class_exists( 'IARF_Events_Module' ) ) {
    register_deactivation_hook( __FILE__, array( 'IARF_Events_Module', 'deactivate' ) );
}
// Named as an array callable, so the class is resolved when the hook runs rather than when this file is read.
register_deactivation_hook( __FILE__, array( 'IARF_Media_Derivative_Service', 'deactivate_stalled_sweep' ) );

/**
 * --- REWRITE RULES ---
 */
add_filter( 'query_vars', function( $vars ) {
    $vars[] = 'iarf_network_app';
    $vars[] = 'iarf_pwa_sw';
    $vars[] = 'iarf_pwa_manifest';
    $vars[] = 'iarf_network_content_language';
    $vars[] = 'iarf_network_course_slug';
    return $vars;
});

add_action('init', 'iarf_network_register_rewrite_rules');
add_action('init', 'iarf_network_register_prefixed_network_rule', 15);
add_action('init', 'iarf_network_maybe_flush_rewrite_rules', 20);

add_filter( 'redirect_canonical', function( $redirect_url ) {
    if ( get_query_var('iarf_pwa_sw') || get_query_var('iarf_pwa_manifest') ) {
        return false;
    }
    return $redirect_url;
});

/**
 * --- CORE INTEGRATION HOOKS ---
 */

// Inject Dummy Post for App Pages to ensure single loop iteration
add_filter( 'the_posts', function( $posts, $query ) {
    if ( is_admin() || ! $query->is_main_query() ) return $posts;

    $is_register = iarf_network_request_is_register_shell();
    if ( get_query_var('iarf_network_app') || $is_register ) {
        $post = new stdClass();
        $post->ID = 0;
        $post->post_author = 1;
        $post->post_date = current_time( 'mysql' );
        $post->post_date_gmt = current_time( 'mysql', 1 );
        $post->post_content = '';
        $post->post_title = get_bloginfo('name');
        $post->post_status = 'publish';
        $post->comment_status = 'closed';
        $post->ping_status = 'closed';
        $post->post_name = 'network-app';
        $post->post_type = 'page';
        $post->filter = 'raw';

        $query->is_page = true;
        $query->is_home = false;
        $query->is_404 = false;
        $query->found_posts = 1;
        $query->post_count = 1;
        $query->max_num_pages = 1;

        return array( new WP_Post( $post ) );
    }
    return $posts;
}, 10, 2 );

// Template Redirect for App and PWA endpoints
if ( ! function_exists( 'iarf_network_route_loading_variant' ) ) {
    /**
     * Keep the pre-JavaScript skeleton keyed to the same route families as
     * RouteLoading.tsx. This is intentionally visual parity only: createRoot()
     * replaces the server markup rather than hydrating it.
     */
    function iarf_network_route_loading_variant( $request_path ) {
        $path = function_exists( 'iarf_network_bare_request_path' )
            ? iarf_network_bare_request_path( (string) $request_path )
            : (string) $request_path;
        $path = rtrim( $path, '/' );
        $app_root = rtrim( (string) wp_parse_url( home_url( '/network' ), PHP_URL_PATH ), '/' );
        if ( '' === $app_root ) {
            $app_root = '/network';
        }

        if ( 0 === strpos( $path, $app_root . '/messages' ) ) {
            return array( 'messages', __( 'Loading messages…', 'iarf-network' ) );
        }
        if ( 0 === strpos( $path, $app_root . '/members/' ) ) {
            return array( 'profile', __( 'Loading profile…', 'iarf-network' ) );
        }
        if ( 0 === strpos( $path, $app_root . '/courses/' ) ) {
            $segments = array_values( array_filter( explode( '/', trim( substr( $path, strlen( $app_root . '/courses/' ) ), '/' ) ) ) );
            $tab = $segments[1] ?? '';
            // The Work tab is a course page; an assessment attempt under it (work/{placement})
            // is not. Mirrors isPublicCourseDetailPath() in routeLoadingContract.ts.
            $is_course_detail = ! empty( $segments )
                && 'create' !== $segments[0]
                && ! in_array( $tab, array( 'edit', 'manage' ), true )
                && ! ( 'work' === $tab && isset( $segments[2] ) );
            if ( $is_course_detail ) {
                return array( 'course', __( 'Loading course…', 'iarf-network' ) );
            }
            return array( 'catalog', __( 'Loading courses…', 'iarf-network' ) );
        }
        if ( 0 === strpos( $path, $app_root . '/courses' ) ) {
            return array( 'catalog', __( 'Loading courses…', 'iarf-network' ) );
        }
        return array( 'generic', __( 'Loading application…', 'iarf-network' ) );
    }
}

if ( ! function_exists( 'iarf_network_course_loading_page' ) ) {
    /**
     * Which course page a course skeleton stands for: `about`, another `tab`, a `unit` (the
     * Course Content tab opens one) or a text's `reading` page. Mirrors courseSkeletonPage()
     * in routeLoadingContract.ts.
     */
    function iarf_network_course_loading_page( $request_path ) {
        $path = function_exists( 'iarf_network_bare_request_path' )
            ? iarf_network_bare_request_path( (string) $request_path )
            : (string) $request_path;
        $app_root = rtrim( (string) wp_parse_url( home_url( '/network' ), PHP_URL_PATH ), '/' );
        if ( '' === $app_root ) {
            $app_root = '/network';
        }
        $prefix = $app_root . '/courses/';
        if ( 0 !== strpos( $path, $prefix ) ) {
            return 'about';
        }
        $segments = array_values( array_filter( explode( '/', trim( substr( $path, strlen( $prefix ) ), '/' ) ), 'strlen' ) );
        $tab = $segments[1] ?? '';
        if ( 'content' === $tab ) {
            return ( isset( $segments[3] ) && 'text' === $segments[3] ) ? 'reading' : 'unit';
        }
        return '' === $tab ? 'about' : 'tab';
    }
}

if ( ! function_exists( 'iarf_network_is_member_section' ) ) {
    /**
     * Whether an address opens one of a member's sections, which stand below a single row,
     * rather than their profile or activity, under the cover. Mirrors isMemberSection() in
     * routeLoadingContract.ts.
     */
    function iarf_network_is_member_section( $request_path ) {
        $path = function_exists( 'iarf_network_bare_request_path' )
            ? iarf_network_bare_request_path( (string) $request_path )
            : (string) $request_path;
        $app_root = rtrim( (string) wp_parse_url( home_url( '/network' ), PHP_URL_PATH ), '/' );
        $prefix = ( '' === $app_root ? '/network' : $app_root ) . '/members/';
        if ( 0 !== strpos( $path, $prefix ) ) {
            return false;
        }
        $segments = array_values( array_filter( explode( '/', substr( $path, strlen( $prefix ) ) ), 'strlen' ) );
        return ! in_array( $segments[1] ?? '', array( '', 'activity' ), true );
    }
}

if ( ! function_exists( 'iarf_network_route_loading_markup' ) ) {
    /** Render the same named loading surface React uses after createRoot(). */
    function iarf_network_route_loading_markup( $variant, $label, $is_catalogue = false ) {
        $variant = in_array( $variant, array( 'generic', 'profile', 'course', 'catalog', 'messages' ), true ) ? $variant : 'generic';
        $label = esc_html( $label );
        $block = "<i class='iarf-app-loading__block'></i>";

        switch ( $variant ) {
            case 'profile':
                $section = iarf_network_is_member_section( wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) )
                    ? ' iarf-app-loading__shell--member-section'
                    : '';
                $surface = "
                    <div class='iarf-app-loading__shell iarf-app-loading__shell--profile{$section}'>
                        <i class='iarf-app-loading__block iarf-app-loading__profile-cover'></i>
                        <div class='iarf-app-loading__profile-column iarf-app-loading__profile-header'>
                            <i class='iarf-app-loading__block iarf-app-loading__avatar'></i>
                            <div class='iarf-app-loading__profile-summary'><i class='iarf-app-loading__block iarf-app-loading__title'></i><i class='iarf-app-loading__block iarf-app-loading__subtitle'></i></div>
                        </div>
                        <div class='iarf-app-loading__profile-column iarf-app-loading__profile-bio'>
                            <i class='iarf-app-loading__block iarf-app-loading__section-title'></i>
                            <i class='iarf-app-loading__block iarf-app-loading__line'></i>
                            <i class='iarf-app-loading__block iarf-app-loading__line iarf-app-loading__line--short'></i>
                            <i class='iarf-app-loading__block iarf-app-loading__line iarf-app-loading__line--shorter'></i>
                        </div>
                    </div>";
                break;
            case 'course':
                // One skeleton per course page type (lessons plan 8.2): the toolbar, the
                // banner (tall on About), the tabs, then the columns the page has.
                $course_page = iarf_network_course_loading_page( wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) );
                $banner = 'reading' === $course_page ? '' : "
                        <div class='iarf-app-loading__course-banner'><div class='iarf-app-loading__course-inner'><i class='iarf-app-loading__block iarf-app-loading__course-banner-title'></i><i class='iarf-app-loading__block iarf-app-loading__course-banner-line'></i></div></div>
                        <div class='iarf-app-loading__course-tabs'><div class='iarf-app-loading__course-inner'><i class='iarf-app-loading__block iarf-app-loading__course-tabs-line'></i></div></div>";
                $nav = 'unit' === $course_page
                    ? "<aside class='iarf-app-loading__course-nav'><i class='iarf-app-loading__block iarf-app-loading__section-title'></i>" . str_repeat( "<i class='iarf-app-loading__block iarf-app-loading__course-nav-item'></i>", 6 ) . '</aside>'
                    : '';
                $side = 'about' === $course_page
                    ? "<aside class='iarf-app-loading__course-side'><i class='iarf-app-loading__block iarf-app-loading__section-title'></i><i class='iarf-app-loading__block iarf-app-loading__course-person'></i><i class='iarf-app-loading__block iarf-app-loading__course-person'></i></aside>"
                    : '';
                $surface = "
                    <div class='iarf-app-loading__shell iarf-app-loading__shell--course iarf-app-loading__shell--course-{$course_page}'>
                        <div class='iarf-app-loading__course-toolbar'><div class='iarf-app-loading__course-inner'><i class='iarf-app-loading__block iarf-app-loading__course-back'></i><i class='iarf-app-loading__block iarf-app-loading__course-utilities'></i></div></div>{$banner}
                        <div class='iarf-app-loading__course-body'>{$nav}<div class='iarf-app-loading__course-content'><i class='iarf-app-loading__block iarf-app-loading__section-title'></i><i class='iarf-app-loading__block iarf-app-loading__line'></i><i class='iarf-app-loading__block iarf-app-loading__line iarf-app-loading__line--short'></i><i class='iarf-app-loading__block iarf-app-loading__line iarf-app-loading__line--shorter'></i><i class='iarf-app-loading__block iarf-app-loading__course-panel'></i></div>{$side}</div>
                    </div>";
                break;
            case 'catalog':
                // The catalogue's boxes (lessons plan 8.2): the full-width banner, then the
                // page's centred column: "Coming up", the tabs, the toolbar, filters and cards.
                $card = "<span class='iarf-app-loading__catalog-card'><i class='iarf-app-loading__block iarf-app-loading__catalog-card-cover'></i></span>";
                $surface = "
                    <div class='iarf-app-loading__shell iarf-app-loading__shell--catalog'>
                        <div class='iarf-app-loading__catalog-banner'><div class='iarf-app-loading__course-inner'><i class='iarf-app-loading__block iarf-app-loading__catalog-banner-title'></i><i class='iarf-app-loading__block iarf-app-loading__catalog-banner-line'></i></div></div>
                        <div class='iarf-app-loading__catalog-page'>
                            <div class='iarf-app-loading__catalog-ribbon'><i class='iarf-app-loading__block iarf-app-loading__catalog-ribbon-label'></i><i class='iarf-app-loading__block iarf-app-loading__catalog-ribbon-bar'></i></div>
                            <div class='iarf-app-loading__catalog-tabstrip'><i class='iarf-app-loading__block iarf-app-loading__catalog-tabs'></i><i class='iarf-app-loading__block iarf-app-loading__catalog-filters'></i></div>
                            <div class='iarf-app-loading__catalog-body'><i class='iarf-app-loading__block iarf-app-loading__catalog-filter'></i><div class='iarf-app-loading__catalog-results'><i class='iarf-app-loading__block iarf-app-loading__catalog-heading'></i><div class='iarf-app-loading__catalog-cards'>" . str_repeat( $card, 6 ) . "</div></div></div>
                        </div>
                    </div>";
                break;
            case 'messages':
                $surface = "
                    <div class='iarf-app-loading__shell iarf-app-loading__shell--messages'>
                        <div class='iarf-app-loading__message-row'><i class='iarf-app-loading__block iarf-app-loading__message-avatar'></i><div class='iarf-app-loading__message-summary'><i class='iarf-app-loading__block iarf-app-loading__message-title'></i><i class='iarf-app-loading__block iarf-app-loading__message-line'></i><i class='iarf-app-loading__block iarf-app-loading__message-line iarf-app-loading__message-line--short'></i></div></div>
                        <div class='iarf-app-loading__message-row'><i class='iarf-app-loading__block iarf-app-loading__message-avatar'></i><div class='iarf-app-loading__message-summary'><i class='iarf-app-loading__block iarf-app-loading__message-title'></i><i class='iarf-app-loading__block iarf-app-loading__message-line'></i><i class='iarf-app-loading__block iarf-app-loading__message-line iarf-app-loading__message-line--short'></i></div></div>
                        <div class='iarf-app-loading__message-row'><i class='iarf-app-loading__block iarf-app-loading__message-avatar'></i><div class='iarf-app-loading__message-summary'><i class='iarf-app-loading__block iarf-app-loading__message-title'></i><i class='iarf-app-loading__block iarf-app-loading__message-line'></i><i class='iarf-app-loading__block iarf-app-loading__message-line iarf-app-loading__message-line--short'></i></div></div>
                        <div class='iarf-app-loading__message-row'><i class='iarf-app-loading__block iarf-app-loading__message-avatar'></i><div class='iarf-app-loading__message-summary'><i class='iarf-app-loading__block iarf-app-loading__message-title'></i><i class='iarf-app-loading__block iarf-app-loading__message-line'></i><i class='iarf-app-loading__block iarf-app-loading__message-line iarf-app-loading__message-line--short'></i></div></div>
                        <div class='iarf-app-loading__message-row'><i class='iarf-app-loading__block iarf-app-loading__message-avatar'></i><div class='iarf-app-loading__message-summary'><i class='iarf-app-loading__block iarf-app-loading__message-title'></i><i class='iarf-app-loading__block iarf-app-loading__message-line'></i><i class='iarf-app-loading__block iarf-app-loading__message-line iarf-app-loading__message-line--short'></i></div></div>
                        <div class='iarf-app-loading__message-row'><i class='iarf-app-loading__block iarf-app-loading__message-avatar'></i><div class='iarf-app-loading__message-summary'><i class='iarf-app-loading__block iarf-app-loading__message-title'></i><i class='iarf-app-loading__block iarf-app-loading__message-line'></i><i class='iarf-app-loading__block iarf-app-loading__message-line iarf-app-loading__message-line--short'></i></div></div>
                    </div>";
                break;
            default:
                $surface = "
                    <div class='iarf-app-loading__shell iarf-app-loading__shell--generic'>
                        <aside class='iarf-app-loading__sidebar'><i class='iarf-app-loading__block iarf-app-loading__block--short'></i>{$block}{$block}{$block}{$block}{$block}</aside>
                        <div class='iarf-app-loading__content'><i class='iarf-app-loading__block iarf-app-loading__title'></i><i class='iarf-app-loading__block iarf-app-loading__subtitle'></i><div class='iarf-app-loading__cards'><i class='iarf-app-loading__block iarf-app-loading__card'></i><i class='iarf-app-loading__block iarf-app-loading__card'></i><i class='iarf-app-loading__block iarf-app-loading__card'></i><i class='iarf-app-loading__block iarf-app-loading__card'></i></div></div>
                    </div>";
                break;
        }

        $loader = "<div class='iarf-app-loading iarf-route-loading iarf-route-loading--{$variant} is-visible' role='status' aria-live='polite' aria-busy='true' data-iarf-loading-source='server' data-iarf-loading-stage='server' data-iarf-loading-variant='{$variant}'><span class='screen-reader-text'>{$label}</span><div aria-hidden='true'>{$surface}</div></div>";
        if ( 'messages' !== $variant ) {
            // The exact catalogue route, a course's pages and a member's own the full-width canvas.
            if ( 'course' === $variant ) {
                return "<div class='iarf-app-frame iarf-course-item-frame'><div class='iarf-course-view-shell iarf-route-loading__course-shell'>{$loader}</div></div>";
            }
            $frame_class = 'iarf-app-frame' . ( $is_catalogue ? ' iarf-catalogue-frame' : ( 'profile' === $variant ? ' iarf-member-frame' : '' ) );
            return "<div class='{$frame_class}'>{$loader}</div>";
        }

        return "
            <div class='iarf-message-loading-shell'>
                <div class='iarf-message-loading-shell__sidebar'>
                    <div class='iarf-message-loading-shell__header' aria-hidden='true'><i class='iarf-app-loading__block iarf-message-loading-shell__back'></i><i class='iarf-app-loading__block iarf-message-loading-shell__title'></i><i class='iarf-app-loading__block iarf-message-loading-shell__action'></i><i class='iarf-app-loading__block iarf-message-loading-shell__action'></i></div>
                    <i class='iarf-app-loading__block iarf-message-loading-shell__search'></i>
                    <div class='iarf-message-loading-shell__list'>{$loader}</div>
                </div>
                <div class='iarf-message-loading-shell__chat' aria-hidden='true'></div>
            </div>";
    }
}

add_action('template_redirect', function() {
    if ( get_query_var('iarf_pwa_manifest') ) {
        $if_none_match = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) : '';
        $response      = iarf_network_web_app_manifest_response( (string) file_get_contents( plugin_dir_path(__FILE__) . 'frontend/dist/manifest.webmanifest' ), $if_none_match, iarf_network_site_path_prefix(), iarf_network_web_app_dist_path() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A packaged file.
        status_header( $response['status'] );
        foreach ( $response['headers'] as $name => $value ) {
            header( $name . ': ' . $value );
        }
        echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON from a packaged file, or empty.
        exit;
    }
    if ( get_query_var('iarf_pwa_sw') ) {
        header('Content-Type: application/javascript');
        header('Service-Worker-Allowed: ' . iarf_network_site_path_prefix());
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        echo iarf_network_worker_config_script( iarf_network_site_path_prefix(), iarf_network_web_app_dist_path() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A JavaScript statement built from paths and JSON.
        readfile( plugin_dir_path(__FILE__) . 'frontend/dist/sw.js' );
        exit;
    }

    $is_register = iarf_network_request_is_register_shell();

    if ( get_query_var('iarf_network_app') || $is_register ) {
        global $wp_query;
        $wp_query->is_404 = false;
        status_header( iarf_network_course_address_is_missing() ? 404 : 200 );

        if ( function_exists('bp_replace_the_content') ) {
            remove_filter( 'the_content', 'bp_replace_the_content' );
        }

        add_filter( 'the_content', function($content) {
            $public_course = function_exists('iarf_get_current_public_course_for_seo')
                ? iarf_get_current_public_course_for_seo()
                : null;

            $is_register = iarf_network_request_is_register_shell();
            $is_course   = ( strpos($_SERVER['REQUEST_URI'], '/courses') !== false );
            if ( iarf_network_course_address_is_missing() ) {
                return iarf_lms_course_not_found_html(
                    function_exists( 'iarf_network_catalogue_url' ) ? iarf_network_catalogue_url() : home_url( '/network/courses/' ),
                    wp_login_url( iarf_network_return_url() )
                );
            }
            $is_public_page = iarf_network_is_public_poll_route() || iarf_network_is_public_roster_share_route();
            $is_course_catalogue = function_exists( 'iarf_lms_is_public_catalogue_route' ) && iarf_lms_is_public_catalogue_route();

            if ( ! is_user_logged_in() && ! $is_register && ! IARF_Identity_Presentation::is_onboarding() && ! $public_course && ! $is_course_catalogue && ! $is_public_page ) {
                return iarf_get_login_prompt_html();
            }

            $inner_html = '';
            if ( $public_course ) {
                $c = $public_course;
                $preview_html = iarf_lms_course_article_html( $c );
                // Keep the crawlable/no-JavaScript overview without flashing
                // real content before React's course query can render it. The
                // scripting path starts with the same course-shaped surface
                // used by both Suspense and the cold query.
                list( $loading_variant, $loading_label ) = iarf_network_route_loading_variant( wp_parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
                $inner_html = iarf_network_route_loading_markup( $loading_variant, $loading_label )
                    // The course's first paint sits in a full-height frame: hide the frame too.
                    . '<noscript><style>#iarf-network-app-root .iarf-app-loading,#iarf-network-app-root .iarf-course-item-frame{display:none!important}</style>'
                    . $preview_html
                    . '</noscript>';
            } elseif ( $is_course_catalogue && ! is_user_logged_in() && function_exists( 'iarf_lms_render_public_catalogue_ssr' ) ) {
                // The JavaScript path gets the same catalogue shape React
                // paints immediately. Without JavaScript, hide that shell and
                // retain the fully crawlable catalogue output. A signed-in
                // member gets the app's own shell alone: the list is for
                // visitors and crawlers.
                list( $loading_variant, $loading_label ) = iarf_network_route_loading_variant( wp_parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
                $inner_html = '<noscript>' . iarf_lms_render_public_catalogue_ssr() . '</noscript>';
                $inner_html = iarf_network_route_loading_markup( $loading_variant, $loading_label, $is_course_catalogue )
                    . '<noscript><style>#iarf-network-app-root .iarf-app-loading{display:none!important}</style></noscript>'
                    . $inner_html;
            } else {
                list( $loading_variant, $loading_label ) = iarf_network_route_loading_variant( wp_parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
                $inner_html = iarf_network_route_loading_markup( $loading_variant, $loading_label, $is_course_catalogue );
            }

            return '<div ' . iarf_network_root_attributes(
                'iarf-network-app-root',
                array(
                    'id'              => 'iarf-network-app-root',
                    'data-iarf-mount' => 'app',
                )
            ) . '>' . $inner_html . '</div>';
        }, 1000);

        // Signed-in members on app routes get the theme's slim app template
        // (app-shell.php, falling back to page.php on an older theme); every
        // public route and signed-out visitor keeps page.php. N-02, D9.
        add_filter( 'template_include', function( $template ) {
            return iarf_network_app_chrome_template( $template );
        } );
    }
}, 100);

// Body Class Injection
add_filter('body_class', function($classes) {
    $is_register = iarf_network_request_is_register_shell();
    $is_network  = ! iarf_network_is_prefixed_not_found() && iarf_network_path_is_route( iarf_network_request_path(), 'network' );
    $is_app_page = get_query_var('iarf_network_app');
    $is_course   = ( strpos($_SERVER['REQUEST_URI'], '/courses') !== false );
    $is_public_page = iarf_network_is_public_poll_route() || iarf_network_is_public_roster_share_route();

    if ( iarf_network_should_have_sidebar_body_class() ) {
        $classes[] = 'has-app-sidebar';
        if ( function_exists('bp_is_group') && bp_is_group() ) {
             $classes[] = 'iarf-app-page';
        }
    }

    if ( $is_network || $is_register || $is_app_page ) {
        if ( ! in_array( 'iarf-app-page', $classes ) ) {
            $classes[] = 'iarf-app-page';
        }

        if ( ! is_user_logged_in() && ! $is_register && ! IARF_Identity_Presentation::is_onboarding() && ! $is_course && ! $is_public_page ) {
            $classes[] = 'iarf-login-required';
        }
    }
    return $classes;
});

/**
 * URL of a static PWA script, versioned by its content: static files are served
 * as immutable for years, so a changed file needs a new address.
 *
 * @param string $file File name under assets/pwa/.
 * @return string
 */
function iarf_network_pwa_script_url( $file ) {
    $path = plugin_dir_path( __FILE__ ) . 'assets/pwa/' . $file;
    $hash = is_readable( $path ) ? substr( (string) md5_file( $path ), 0, 12 ) : '0';
    return add_query_arg( 'ver', $hash, plugins_url( 'assets/pwa/' . $file, __FILE__ ) );
}

/**
 * Global PWA Manifest Injection
 *
 * The bridge (window.IARF_PWA) is a cached file that runs, deferred, before the
 * app's modules. Until it has run, the inline catcher keeps an install prompt in
 * window.pwaDeferredPrompt, which the bridge reads when it starts.
 */
function iarf_network_print_pwa_install_bridge() {
    wp_print_inline_script_tag(
        "window.addEventListener('beforeinstallprompt',function(e){if(window.IARF_PWA&&window.IARF_PWA.__bridgeVersion)return;e.preventDefault();window.pwaDeferredPrompt=e;});",
        array( 'id' => 'iarf-network-pwa-early-prompt' )
    );
    wp_print_script_tag(
        array(
            'id'            => 'iarf-network-pwa-install-bridge',
            'src'           => iarf_network_pwa_script_url( 'install-bridge.js' ),
            'defer'         => true,
            'data-app-name' => iarf_network_short_name(),
        )
    );
}

add_action('wp_head', function() {
    $uri = $_SERVER['REQUEST_URI'];
    $tour_base = get_option('ct_tour_base_slug', 'tour');

    // BULLETPROOF CHECK: Do not output Network manifest on Tour pages
    // Prevents "Double Manifest" conflicts in the browser
    if ( strpos($uri, '/' . $tour_base . '/') !== false || get_query_var('ct_tour_slug') ) {
        return;
    }

    // Inject the Network Manifest globally
    echo '<link rel="manifest" href="' . esc_url( home_url( '/manifest.webmanifest' ) ) . '">' . "\n";
    echo '<meta name="theme-color" content="' . esc_attr( iarf_network_app_identity()['theme_color'] ) . '">' . "\n";
    iarf_network_print_pwa_install_bridge();
});

// Utilities and Helpers (Procedural)
function iarf_is_user_online($user_id) {
    if (!function_exists('iarf_get_redis')) return false;
    $redis = iarf_get_redis();
    if (!$redis) return false;
    try {
        $status_hash = defined( 'IARF_SOCKET_STATUS_HASH' ) ? (string) IARF_SOCKET_STATUS_HASH : 'iarf:user_statuses';
        if ( ! preg_match( '/\A[A-Za-z0-9:_-]{1,128}\z/', $status_hash ) ) $status_hash = 'iarf:user_statuses';
        return 'online' === $redis->hget($status_hash, (string) absint($user_id));
    } catch (Exception $e) {
        return false;
    }
}

function iarf_network_root_attributes( $extra_classes = '', $extra_attrs = array() ) {
    $classes = array( 'iarf-app', 'iarf-app--network', 'iarf-network' );

    if ( $extra_classes ) {
        $classes = array_merge( $classes, preg_split( '/\s+/', trim( $extra_classes ) ) );
    }

    $attrs = array_merge(
        array(
            'class'                  => implode( ' ', array_unique( array_filter( $classes ) ) ),
            'data-iarf-product'      => 'network',
            'data-iarf-app'          => 'network',
            'data-iarf-product-kind' => 'react',
            // Owned v1 boundary from the first byte: the React provider
            // binding keeps this marker (never downgrades a marked owner),
            // and the no-JS/media fallback paints dark skeletons in OS dark.
            'data-iarf-appearance'   => 'v1',
        ),
        $extra_attrs
    );

    $output = array();
    foreach ( $attrs as $name => $value ) {
        if ( null === $value || false === $value ) {
            continue;
        }

        $output[] = esc_attr( $name ) . '="' . esc_attr( (string) $value ) . '"';
    }

    return implode( ' ', $output );
}

function iarf_network_is_register_page() {
    if ( iarf_network_is_prefixed_not_found() ) {
        // A prefixed 404 never owns the register shell.
        return false;
    }
    return iarf_network_path_is_route( iarf_network_request_path(), 'register' );
}

function iarf_network_is_course_route() {
    return false !== strpos( iarf_network_request_path(), '/courses' );
}

function iarf_network_is_public_poll_route() {
    return (bool) preg_match( '#^/network/poll/[^/]+/[^/]+/?$#', iarf_network_request_path() );
}

/** A roster's share page: a guest may see it and propose, without signing in. */
function iarf_network_is_public_roster_share_route() {
    return (bool) preg_match( '#^/network/roster/share/[^/]+/?$#', iarf_network_request_path() );
}

function iarf_network_is_pandatask_route() {
    return (bool) preg_match( '#/(?:network/)?(groups|members)/[^/]+/(tasks|bug-tracker|work-logs)(/|$)#', iarf_network_request_path() );
}

function iarf_network_get_free_library_activity_css_url() {
    if ( ! class_exists( 'Free_Library' ) ) {
        return '';
    }

    $url = defined( 'FREE_LIBRARY_PLUGIN_URL' )
        ? FREE_LIBRARY_PLUGIN_URL . 'assets/css/free-library-activity.css'
        : plugins_url( 'free-library/assets/css/free-library-activity.css' );

    $version = defined( 'FREE_LIBRARY_VERSION' ) ? FREE_LIBRARY_VERSION : '1';

    return add_query_arg( 'ver', $version, set_url_scheme( $url ) );
}

function iarf_network_current_post_has_embed_shortcode() {
    global $post;

    if ( ! is_a( $post, 'WP_Post' ) ) {
        return false;
    }

    return has_shortcode( $post->post_content, 'feed' )
        || has_shortcode( $post->post_content, 'iarf_group' )
        || has_shortcode( $post->post_content, 'iarf_theme' );
}

function iarf_network_should_enqueue_app_assets() {
    return get_query_var( 'iarf_network_app' )
        || iarf_network_is_register_page()
        || iarf_network_current_post_has_embed_shortcode();
}

function iarf_network_is_full_app_request() {
    return get_query_var( 'iarf_network_app' ) || iarf_network_is_register_page();
}

/**
 * Whether this page prints the service worker client, which registers the app's worker.
 *
 * The app's own pages register for every visitor. Any other page registers for a signed-in member only, so a
 * visitor to a public page downloads none of the app. The answer comes from the login state of the request
 * being printed. A worker already registered in a browser keeps working; nothing here removes it.
 *
 * @return bool
 */
function iarf_network_registers_service_worker() {
    return (bool) ( iarf_network_is_full_app_request() || is_user_logged_in() );
}

/**
 * Whether a page's output depends on the login state, so a shared cache must keep visitors' and members' copies apart.
 *
 * @return bool
 */
function iarf_network_page_varies_by_login() {
    return ! iarf_network_is_full_app_request();
}

add_action(
    'send_headers',
    static function () {
        if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! iarf_network_page_varies_by_login() ) {
            return;
        }
        header( 'Vary: Cookie', false );
    }
);

/**
 * Network app pages print a signed-in member's interface in their account language,
 * whatever the URL, so the theme's language control switches the account language there.
 *
 * @param bool $follows Earlier answer.
 * @return bool
 */
function iarf_network_language_follows_interface( $follows ) {
    return (bool) $follows || (bool) get_query_var( 'iarf_network_app' );
}
add_filter( 'iarf_theme_language_follows_interface', 'iarf_network_language_follows_interface' );

function iarf_network_should_load_hosted_activity_card_assets( $should_enqueue ) {
    if ( $should_enqueue ) {
        return true;
    }

    return get_query_var( 'iarf_network_app' ) && is_user_logged_in();
}

add_filter( 'community_tour_should_enqueue_buddypress_styles', 'iarf_network_should_load_hosted_activity_card_assets' );

function iarf_network_is_shell_opt_out_request() {
    $path = iarf_network_request_path();
    $tour_base = trim( (string) get_option( 'ct_tour_base_slug', 'tour' ), '/' );

    return ( $tour_base && false !== strpos( $path, '/' . $tour_base . '/' ) )
        || ( function_exists( 'get_query_var' ) && get_query_var( 'ct_tour_slug' ) );
}

function iarf_network_should_enqueue_shell_assets() {
    return is_user_logged_in()
        && ! is_admin()
        && ! iarf_network_is_full_app_request()
        && ! iarf_network_is_shell_opt_out_request();
}

function iarf_network_should_have_sidebar_body_class() {
    return is_user_logged_in() && ! iarf_network_is_shell_opt_out_request();
}

/**
 * Whether an anonymous visitor asks for a course address that answers nothing (see iarf_lms_course_address_is_missing()).
 *
 * @return bool
 */
function iarf_network_course_address_is_missing(): bool {
    return ! is_user_logged_in()
        && function_exists( 'iarf_lms_course_address_is_missing' )
        && iarf_lms_course_address_is_missing( iarf_get_current_public_course_for_seo(), iarf_network_request_path() );
}

function iarf_get_login_prompt_html() {
    $login_url = wp_login_url( home_url( $_SERVER['REQUEST_URI'] ) );
    $register_url = function_exists( 'iarf_network_register_url' ) ? iarf_network_register_url() : home_url( '/register' );
    $guide_url = function_exists( 'iarf_network_guide_url' ) ? iarf_network_guide_url() : '';
    $link_class = 'font-bold text-primary hover:underline';
    ob_start();
    ?>
    <div <?php echo iarf_network_root_attributes( '', array( 'data-iarf-product-kind' => 'php-fallback' ) ); ?>>
        <div class="flex flex-col items-center py-12 sm:px-6 lg:px-8 font-sans">
            <div class="sm:mx-auto sm:w-full sm:max-w-md">
                <h2 class="text-center text-3xl font-extrabold text-gray-900"><?php esc_html_e( 'Welcome to our community', 'iarf-network' ); ?></h2>
                <p class="mt-2 text-center text-sm text-gray-600"><?php esc_html_e( 'Please sign in to access the network.', 'iarf-network' ); ?></p>
            </div>
            <div class="mt-8 sm:mx-auto sm:w-full sm:max-w-md">
                <div class="bg-white py-8 px-4 shadow sm:rounded-lg sm:px-10">
                    <div class="space-y-6">
                        <div><a href="<?php echo esc_url($login_url); ?>" class="w-full flex justify-center py-3 px-4 border border-transparent rounded-md shadow-sm text-sm font-medium text-white focus:outline-none focus:ring-2 focus:ring-offset-2 transition-colors" style="background-color: #246FBD; color: #fff;"><?php esc_html_e( 'Sign in', 'iarf-network' ); ?></a></div>
                        <p class="text-center text-sm text-gray-600"><?php
                            printf(
                                /* translators: 1: opening link tag to the sign-up form, 2: closing link tag. */
                                esc_html__( 'If you don\'t have an account yet, %1$screate one here%2$s.', 'iarf-network' ),
                                '<a href="' . esc_url( $register_url ) . '" class="' . esc_attr( $link_class ) . '">',
                                '</a>'
                            );
                        ?></p>
                        <?php if ( '' !== $guide_url ) : ?>
                        <p class="text-center text-sm text-gray-600"><?php
                            /* translators: %s: name of the network. */
                            echo esc_html( sprintf( __( 'New to the %s?', 'iarf-network' ), iarf_network_name() ) );
                        ?> <a href="<?php echo esc_url( $guide_url ); ?>" class="<?php echo esc_attr( $link_class ); ?>"><?php esc_html_e( 'See how it works', 'iarf-network' ); ?></a></p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * --- ASSET LOADING ---
 */

/**
 * The Library keeps the books a member opens in Cache Storage
 * (`free-library-books-*`), indexed in localStorage (`freeLibraryBookCache:*`).
 * Nobody is signed in on this page, so only the signed-out copies may stay:
 * this covers sign-outs that bypass the sidebar (session expiry, wp-admin,
 * logging out everywhere). The prefixes are pinned on both sides.
 */
function iarf_network_print_library_book_cleanup() {
    if ( is_user_logged_in() ) {
        return;
    }
    ?>
    <script>
    (function () {
        try {
            var storage = window.localStorage, stale = [];
            for (var i = 0; i < storage.length; i++) {
                var key = storage.key(i);
                if (key && key.indexOf('freeLibraryBookCache:') === 0 && !/:public$/.test(key)) stale.push(key);
            }
            stale.forEach(function (key) { storage.removeItem(key); });
        } catch (e) {}
        try {
            if (!window.caches) return;
            caches.keys().then(function (names) {
                names.forEach(function (name) {
                    if (name.indexOf('free-library-books-') === 0 && !/-public$/.test(name)) caches.delete(name);
                });
            }).catch(function () {});
        } catch (e) {}
    })();
    </script>
    <?php
}
add_action( 'wp_footer', 'iarf_network_print_library_book_cleanup', 5 );
add_action( 'login_footer', 'iarf_network_print_library_book_cleanup', 5 );

// Reverse Bridge Script (PHP -> React)
add_action('wp_footer', function() {
    // Service worker registration and the update prompt outside the app, as a cached file.
    if ( iarf_network_registers_service_worker() ) {
        $sw_url = home_url( '/service-worker.js' );
        $should_show_fallback_prompt = iarf_network_is_full_app_request() || iarf_network_current_post_has_embed_shortcode();
        wp_print_script_tag(
            array(
                'id'                      => 'iarf-network-pwa-service-worker',
                'src'                     => iarf_network_pwa_script_url( 'service-worker-client.js' ),
                'defer'                   => true,
                'data-service-worker-url' => $sw_url,
                'data-fallback-prompt'    => $should_show_fallback_prompt ? 'true' : 'false',
                'data-prompt-strings'     => wp_json_encode( iarf_network_pwa_prompt_strings() ),
            )
        );
    }
    if ( ! function_exists('bp_is_group') || ! bp_is_group() || iarf_network_path_is_route( iarf_network_request_path(), 'network' ) ) return;
    $group = groups_get_current_group();
    $app_base = home_url('/network/groups/' . $group->slug);
    ?>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const nav = document.querySelector('#object-nav') || document.querySelector('.item-list-tabs');
        if (!nav) return;
        const appTabs = { 'home': '<?php echo $app_base; ?>', 'members': '<?php echo $app_base; ?>/members', 'manage': '<?php echo $app_base; ?>/manage' };
        Object.keys(appTabs).forEach(slug => {
            const linkItem = nav.querySelector(`li#${slug}-groups-li a`) || nav.querySelector(`li.${slug} a`);
            if (linkItem) linkItem.href = appTabs[slug];
        });
    });
    </script>
    <?php
}, 100);

function iarf_network_get_frontend_settings() {
    $current_user = wp_get_current_user();
    $completion = ( new IARF_Profile_Completion_Gate() )->required( (int) $current_user->ID );
    $completion_required = true === $completion || is_wp_error( $completion );
    $user_groups = []; $bookmarks = []; $approval_status = 'approved';
    $current_page_edit_link = '';
    $device_timezone = '';
    $interface_locale = iarf_network_frontend_interface_locale( $current_user );
    $timezone = wp_timezone_string();

    $can_show_edit_link = current_user_can('manage_options')
        || current_user_can('edit_others_posts')
        || current_user_can('edit_others_pages');

    if ( $can_show_edit_link && is_singular(['post', 'page']) ) {
        $queried_object_id = get_queried_object_id();
        if ( $queried_object_id > 0 ) {
            $current_page_edit_link = get_edit_post_link( $queried_object_id, 'raw' ) ?: '';
        }
    }

    if ( is_user_logged_in() ) {
        // Use the server's own decision: an account created after the approval
        // cutoff without a status is pending, and administrators are approved.
        if ( function_exists( 'iarf_user_is_approved' ) && function_exists( 'iarf_user_approval_status' ) ) {
            $approval_status = iarf_user_is_approved( $current_user->ID )
                ? 'approved'
                : iarf_user_approval_status( $current_user->ID );
        } else {
            $status_meta = get_user_meta( $current_user->ID, 'iarf_approval_status', true );
            if ( $status_meta ) $approval_status = $status_meta;
        }
        if ( function_exists( 'groups_get_user_groups' ) ) {
            $group_ids_data = groups_get_user_groups( $current_user->ID );
            $group_ids = !empty($group_ids_data['groups']) ? $group_ids_data['groups'] : array();
            $custom_order = get_user_meta( $current_user->ID, 'iarf_user_group_order', true );
            if ( ! empty( $custom_order ) && is_array( $custom_order ) ) {
                $ordered = array_intersect( $custom_order, $group_ids );
                $new = array_diff( $group_ids, $ordered );
                $group_ids = array_merge( $ordered, $new );
            }
            if ( class_exists( 'IARF_Group_Avatar_Derivative_Service' ) ) {
                IARF_Group_Avatar_Derivative_Service::prime_group_avatars( $group_ids, [ 'thumb' ] );
            }
            foreach ( $group_ids as $gid ) {
                $g = groups_get_group( ['group_id' => $gid] );
                if ( $g ) $user_groups[] = [ 'id' => $gid, 'name' => $g->name, 'link' => '/network/groups/' . $g->slug, 'avatar' => class_exists( 'IARF_Group_Avatar_Derivative_Service' ) ? IARF_Group_Avatar_Derivative_Service::get_group_avatar_url( $gid, 'thumb' ) : bp_core_fetch_avatar( ['item_id' => $gid, 'object' => 'group', 'type' => 'thumb', 'html' => false] ) ];
            }
        }
        $bookmarks = get_user_meta( $current_user->ID, 'iarf_bookmarks', true ) ?: [];
        // The zone the browser last reported; the app sends it again only when it differs.
        $stored_device_timezone = get_user_meta( $current_user->ID, 'iarf_network_device_timezone', true );
        $device_timezone = is_string( $stored_device_timezone ) ? iarf_canonical_iana_timezone( $stored_device_timezone ) : '';
    }

    // Link personal Library navigation to the configured catalogue application.
    // Never call get_permalink(0): WordPress would resolve the current page.
    $library_page_id = class_exists( 'Free_Library' ) ? absint( get_option( 'free_library_page_id', 0 ) ) : 0;
    $library_page_url = $library_page_id ? get_permalink( $library_page_id ) : '';
    $library_page_url = is_string( $library_page_url ) ? esc_url_raw( $library_page_url ) : '';
    // A site without a Library page of its own may name its Library's address in `iarf_library_page_url`.
    $library_page_url = iarf_network_site_link( 'iarf_library_page_url', $library_page_url );
    $site_links       = iarf_network_site_links();

    // The support contact the app offers to members awaiting approval or suspended; the same source as the sign-in messages.
    $support = iarf_account_support_contact();

    return [
        'root' => esc_url_raw( rest_url() ),
        'nonce' => wp_create_nonce( 'wp_rest' ),
        'nonce_url' => esc_url_raw( admin_url( 'admin-ajax.php?action=rest-nonce' ) ),
        'user_id' => $current_user->ID,
        'user_name' => $current_user->display_name,
        'user_slug' => $current_user->user_nicename,
        'user_avatar' => (function_exists('bp_get_user_has_avatar') && bp_get_user_has_avatar($current_user->ID)) ? get_avatar_url( $current_user->ID, ['size' => 80] ) : '',
        'base_path' => iarf_network_router_base_path(),
        'app_root' => '/network',
        // The largest file the server accepts, so the documents screen can refuse a bigger one before it is sent.
        'upload_max_bytes' => (int) wp_max_upload_size(),
        'identity' => iarf_network_identity(),
        'vapid_public_key' => function_exists( 'iarf_vapid_public_key' ) ? iarf_vapid_public_key() : '',
        'initial_groups' => $user_groups,
        'initial_bookmarks' => $bookmarks,
        'login_url' => wp_login_url( iarf_network_return_url() ),
        'home_url' => home_url( '/' ),
        'register_url' => function_exists( 'iarf_network_register_url' ) ? iarf_network_register_url() : home_url( '/register' ),
        // A new site with no published form offers no sign-up; an absent flag keeps the link, as it was before.
        'sign_up_offered' => ! class_exists( 'IARF_Registration_Access_Policy' ) || IARF_Registration_Access_Policy::sign_up_offered(),
        'guide_url' => function_exists( 'iarf_network_guide_url' ) ? iarf_network_guide_url() : '',
        'logout_url' => wp_logout_url( home_url() ),
        'search_fallback_url' => add_query_arg( 's', '', home_url( '/' ) ),
        'has_free_library' => class_exists( 'Free_Library' ),
        'library_page_url' => $library_page_url,
        'events_page_url'  => $site_links['events_page_url'],
        'donation_url'     => $site_links['donation_url'],
        'free_library_activity_css_url' => iarf_network_get_free_library_activity_css_url(),
        'has_pandatask' => class_exists( 'Pandat69_BuddyPress' ),
        'has_community_tours' => class_exists( 'Community_Tour_Plugin' ),
        'is_site_admin' => current_user_can( 'manage_options' ),
        'approval_status' => $approval_status,
        'first_steps' => is_user_logged_in() && class_exists( 'IARF_New_Member_Groups' ) && IARF_New_Member_Groups::offered( get_current_user_id() ),
        'address_confirmation' => is_user_logged_in() ? IARF_Address_Confirmation::screen_for( get_current_user_id() ) : null,
        'profile_completion_required' => $completion_required,
        // The hosts course texts may embed, the same list the server accepts; the browser allows exactly these.
        'page_embed_hosts' => class_exists( 'IARF_LMS_Page_Normalizer' ) ? IARF_LMS_Page_Normalizer::embed_hosts() : array(),
        'google_identity' => IARF_Identity_Presentation::frontend_settings(),
        'support_contact' => $support,
        'feed_image_style' => get_option('iarf_feed_image_style', 'full'),
        'current_page_edit_link' => $current_page_edit_link,
        // Only where the calendar is loaded and the category screen is open to this user.
        'calendar_categories_url' => class_exists( 'IARF_Cal_Database' ) && current_user_can( IARF_Cal_Database::moderation_capability() ) ? admin_url( 'admin.php?page=iarf-calendar-taxonomies&tab=categories' ) : '',
        'has_scheduler' => function_exists( 'iarf_polls_available' ) ? iarf_polls_available() : class_exists( 'IARF_Polls_Service' ),
        'socket_url' => (
            is_user_logged_in()
            && function_exists( 'iarf_user_is_approved' )
            && iarf_user_is_approved( $current_user->ID )
            && function_exists( 'iarf_socket_url' )
        ) ? iarf_socket_url() : '',
        'is_lms_instructor' => function_exists('iarf_user_can_manage_lms_courses')
            ? iarf_user_can_manage_lms_courses($current_user->ID)
            : ( current_user_can('manage_options') || get_user_meta($current_user->ID, 'iarf_lms_instructor', true) === '1' ),
        'activity_upload_accept' => function_exists( 'iarf_activity_upload_accept' ) ? iarf_activity_upload_accept() : '',
        'activity_upload_max_mb' => function_exists( 'iarf_activity_upload_max_bytes' )
            ? (int) floor( iarf_activity_upload_max_bytes() / MB_IN_BYTES )
            : 100,
        'locale' => $interface_locale,
        'localeContext' => function_exists( 'iarf_locale_context_v1' ) ? iarf_locale_context_v1() : null,
        // The site's language: REST requests from a page in another language add `_iarf_locale` (TR-69).
        'site_locale' => get_locale(),
        'interface_language' => $interface_locale,
        'content_language' => function_exists( 'iarf_network_content_language' ) ? iarf_network_content_language() : null,
        'prefixed_catalogue' => function_exists( 'iarf_network_prefixed_catalogue_for_request' ) && iarf_network_prefixed_catalogue_for_request(),
        'content_language_control' => iarf_network_content_language_control(),
        'functional_storage_consent' => iarf_network_functional_storage_consent_cookie(),
        'worship_available' => class_exists( 'IARF_Cal_Worship_Catalogue' ) ? IARF_Cal_Worship_Catalogue::frontend_flag() : '',
        'public_content_languages' => function_exists( 'iarf_network_public_content_languages' ) ? iarf_network_public_content_languages() : array(),
        // The sign-up choice and the language of the site's content (inc/site-languages.php).
        'interface_languages' => iarf_network_interface_language_options(),
        'source_language' => iarf_network_source_language(),
        'activity_translation_enabled' => iarf_network_activity_translation_enabled(),
        'event_languages' => function_exists( 'iarf_cal_event_language_choices' ) ? iarf_cal_event_language_choices() : null,
        'translations' => [ 'workbench_url' => iarf_network_translation_workbench_url( $interface_locale ), 'reviewer' => iarf_network_translation_reviewer() ],
        'text_direction' => is_rtl() ? 'rtl' : 'ltr',
        'timezone' => $timezone,
        'device_timezone' => $device_timezone,
        'capabilities' => class_exists( 'IARF_Frontend_Capability_Projection' )
            ? IARF_Frontend_Capability_Projection::for_current_user()
            : [
                'account_state' => is_user_logged_in() ? $approval_status : 'anonymous',
                'policy_version' => '',
                'actions' => [],
            ],
    ];
}

/**
 * Paint the stable app frame before hashed route stylesheets arrive. React can
 * mount a lazy route while its split CSS is still resolving, so server output,
 * route loaders, and hydrated content must share the same outer geometry.
 */
function iarf_network_print_critical_fieldset_reset() {
    if ( ! iarf_network_should_enqueue_app_assets() && ! iarf_network_should_enqueue_shell_assets() ) {
        return;
    }
    $critical_css = <<<'CSS'
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) fieldset:not(.border){border:0!important;margin:0;min-inline-size:0;padding:0}
:where(#iarf-network-app-root){display:block;min-height:1px;opacity:1!important;visibility:visible!important}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) fieldset.border{border:1px solid #e5e7eb!important;margin:0;min-inline-size:0}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) legend{padding:0}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-frame{box-sizing:border-box;width:100%;max-width:1400px;margin-inline:auto;padding:12px 10px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-course-view-shell{box-sizing:border-box;display:flex;flex-direction:column;width:100%;min-height:calc(100vh - 100px);padding:0!important;overflow:clip;border:0!important;border-radius:0;background:#fff;box-shadow:none}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) #course-catalog-filters{box-sizing:border-box;border-width:1px;border-style:solid}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading{font-family:var(--iarf-font-body,var(--wp--preset--font-family--primary,system-ui,sans-serif));color:#374151}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell{display:grid;grid-template-columns:minmax(0,1fr);gap:16px;min-height:calc(100vh - 160px);padding:12px 0}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__sidebar{display:none;padding:20px;border:1px solid #e5e7eb;border-radius:12px;background:#fff}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__content{min-width:0;padding:24px;border:1px solid #e5e7eb;border-radius:12px;background:#fff}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) :is(.iarf-app-loading__block,.iarf-app-loading__title,.iarf-app-loading__subtitle,.iarf-app-loading__card){display:block;border-radius:8px;background:#e5e7eb}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__block{height:16px;margin:0 0 16px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__block--short{width:64%;height:24px;margin-bottom:32px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__title{width:min(65%,460px);height:32px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__subtitle{width:min(42%,280px);height:16px;margin-top:16px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__cards{display:grid;grid-template-columns:1fr;gap:16px;margin-top:32px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__card{min-height:180px}
@keyframes iarf-network-skeleton-pulse{50%{opacity:.52}}
@media (prefers-reduced-motion:no-preference){:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) :is(.iarf-app-loading__block,.iarf-app-loading__title,.iarf-app-loading__subtitle,.iarf-app-loading__card){animation:iarf-network-skeleton-pulse 1.5s ease-in-out infinite;animation-delay:var(--iarf-route-loading-animation-delay,0ms)}}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-ssr-preview{font-family:var(--iarf-font-body,var(--wp--preset--font-family--primary,system-ui,sans-serif));color:#374151}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-ssr-preview__header{box-sizing:border-box;flex:none;padding:32px 24px 20px;border-bottom:1px solid #e5e7eb;background:#f9fafb}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-ssr-preview__back{display:inline-block;color:#4b5563;font-size:14px;font-weight:600;text-decoration:none}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-ssr-preview__header h1{margin:20px 0 0;color:#111827;font-family:var(--iarf-font-heading,var(--wp--preset--font-family--heading,system-ui,sans-serif));font-size:30px;font-weight:700;line-height:1.25}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-ssr-preview__body{box-sizing:border-box;width:100%;max-width:1024px;margin-inline:auto;padding:24px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-ssr-preview__cover{display:block;width:100%;aspect-ratio:8/3;margin:0 0 32px;border-radius:12px;object-fit:cover}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-ssr-preview__body h2{margin:0 0 24px;color:#111827;font-size:24px;line-height:1.3}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-ssr-preview__body p{margin:0;color:#4b5563;font-size:18px;line-height:1.625}
@media (min-width:640px){:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-frame{padding:32px 24px}}
@media (min-width:768px){:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-ssr-preview__header{padding-right:40px;padding-left:40px}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-ssr-preview__body{padding:40px}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__cards{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (min-width:1024px){:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-frame{padding-right:32px;padding-left:32px}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell{grid-template-columns:244px minmax(0,1fr);gap:24px}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__sidebar{display:block}}
/* The catalogue canvas must be full width before its lazy route CSS arrives. */
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-catalogue-frame{max-width:none;padding:0}
/* So must a course's, after the frame padding above, as in the loaded page. */
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-course-item-frame{max-width:none;padding:0}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-member-frame{max-width:none;padding:0}
/* RouteLoading.tsx and the server shell share these named structures. */
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading{width:100%;min-height:180px;opacity:1;visibility:visible}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading--compact{min-height:96px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading .iarf-app-loading__shell{min-height:0;padding:0}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading .iarf-app-loading__content{box-sizing:border-box}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading .iarf-app-loading__block{margin:0}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading--generic .iarf-app-loading__shell{min-height:calc(100vh - 160px);padding:12px 0}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading--generic .iarf-app-loading__sidebar{padding:20px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading--generic .iarf-app-loading__sidebar .iarf-app-loading__block{margin-bottom:16px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading--generic .iarf-app-loading__content{padding:24px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading--generic .iarf-app-loading__cards{margin-top:32px}
/* The measures of a member's page (profilePage.css), so nothing moves when it arrives. */
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--profile{display:block;min-height:calc(100vh - 100px);padding:0}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__profile-column{box-sizing:border-box;padding-inline:max(1.5rem,calc((100% - 1100px) / 2))}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__profile-cover{height:clamp(9.375rem,17vw,18.125rem);border-radius:0}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__profile-header{display:flex;gap:28px;align-items:flex-start;padding-bottom:76px;border-bottom:1px solid #d4dae1;background:var(--iarf-brand-light-surface,#fff)}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading .iarf-app-loading__avatar{position:relative;box-sizing:border-box;width:168px;height:168px;flex:none;margin-top:-76px;border:5px solid var(--iarf-brand-light-surface,#fff);border-radius:50%}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__profile-summary{display:grid;flex:1;gap:12px;padding-top:24px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__profile-bio{display:grid;gap:12px;padding-block:24px}
@media (max-width:767px){:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__profile-header{display:block;padding-bottom:140px}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading .iarf-app-loading__avatar{width:112px;height:112px;margin-top:-58px}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__profile-summary{padding-top:12px}}
@media (max-width:639px){:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__profile-column{padding-inline:1rem}}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--member-section .iarf-app-loading__profile-cover{display:none}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--member-section .iarf-app-loading__profile-header{display:flex;gap:12px;align-items:center;padding-block:8px 56px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--member-section .iarf-app-loading__avatar{width:32px;height:32px;margin:0;border:0}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--member-section .iarf-app-loading__profile-summary{padding-top:0}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--member-section .iarf-app-loading__profile-summary .iarf-app-loading__subtitle{display:none}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__section-title{width:160px;height:24px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__line{width:100%;height:16px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__line--short{width:91.666667%}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__line--shorter{width:80%}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading__course-shell{min-height:calc(100vh - 100px)}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-route-loading__course-shell>.iarf-route-loading{flex:1}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--course,:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--catalog{display:block;min-height:calc(100vh - 100px);padding:0;background:transparent;--iarf-skeleton-gutter:clamp(1.25rem,3.5vw,3rem)}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-inner{box-sizing:border-box;width:100%;max-width:1520px;margin-inline:auto;padding-inline:var(--iarf-skeleton-gutter)}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-toolbar{display:flex;align-items:center;min-height:calc(4rem + 1px);border-bottom:1px solid #e5e7eb}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-toolbar>.iarf-app-loading__course-inner{display:flex;align-items:center;justify-content:space-between;gap:16px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-back{width:140px;height:16px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-utilities{width:min(45%,340px);height:24px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-banner,:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-banner{display:flex;flex-direction:column;justify-content:flex-end;min-height:16rem;background:#1f2a35}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) :is(.iarf-app-loading__course-banner,.iarf-app-loading__catalog-banner)>.iarf-app-loading__course-inner{display:grid;gap:16px;padding-block:2rem 1.5rem}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) :is(.iarf-app-loading__course-banner,.iarf-app-loading__catalog-banner) .iarf-app-loading__block{background:rgba(255,255,255,.16)}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-banner-title{width:min(75%,640px);height:48px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-banner-line,:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-banner-line{width:min(50%,420px);height:20px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-tabs{border-bottom:1px solid #e5e7eb}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-tabs>.iarf-app-loading__course-inner{display:flex;align-items:center;height:59px;padding-top:12px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-tabs-line{width:min(100%,720px);height:20px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-body{box-sizing:border-box;display:grid;grid-template-columns:minmax(0,1fr);gap:2.5rem;width:100%;max-width:1520px;margin-inline:auto;padding:2.75rem var(--iarf-skeleton-gutter) 3rem}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-nav,:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-side{display:none;gap:12px;align-content:start}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-nav-item{width:100%;height:52px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-content{display:grid;gap:14px;align-content:start;min-width:0}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-panel{width:100%;height:120px;margin-top:18px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-person{width:100%;height:56px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--course-reading .iarf-app-loading__course-body{max-width:calc(46rem + 2 * var(--iarf-skeleton-gutter))}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-banner{min-height:22rem;background:#151b21}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-banner>.iarf-app-loading__course-inner{gap:16px;padding-block:4.5rem 1.75rem}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-banner-title{width:min(80%,640px);height:56px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-page{box-sizing:border-box;width:100%;max-width:1400px;margin-inline:auto;padding:1.75rem var(--iarf-skeleton-gutter) 4rem}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-ribbon{display:grid;gap:9px;margin-bottom:28px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-ribbon-label{width:160px;height:17px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-ribbon-bar{width:100%;height:87px;border-radius:16px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-tabstrip{display:flex;align-items:center;justify-content:space-between;gap:12px;height:52px;margin-bottom:32px;border-bottom:1px solid #e5e7eb}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-tabs{width:min(100%,420px);height:22px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-filters{flex:none;width:44px;height:40px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-body{display:grid;grid-template-columns:minmax(0,1fr);gap:24px;align-items:start}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-filter{display:none;height:527px;border-radius:16px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-heading{width:220px;height:32px;margin-bottom:44px!important}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-cards{display:grid;grid-template-columns:minmax(0,1fr);gap:24px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-card{display:block;min-height:543px;overflow:hidden;border:1px solid #e5e7eb;border-radius:12px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-card-cover{display:block;width:100%;aspect-ratio:16/9;border-radius:0!important}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--messages{display:block;padding:0;background:#f9fafb}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__message-row{display:flex;gap:12px;padding:16px;border-bottom:1px solid #f3f4f6;background:#fff}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__message-avatar{width:40px;height:40px;flex:0 0 auto;border-radius:999px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__message-summary{display:grid;flex:1;gap:8px;padding-top:2px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__message-title{width:60%;height:16px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__message-line{width:100%;height:12px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__message-line--short{width:80%}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell{box-sizing:border-box;display:flex;width:100%;height:100dvh;overflow:hidden;background:#fff;padding-top:env(safe-area-inset-top)}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell__sidebar{display:flex;width:100%;height:100%;flex-direction:column;border-right:1px solid #f3f4f6;background:#fff}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell__header{display:flex;min-height:56px;gap:10px;align-items:center;padding:12px 16px;border-bottom:1px solid #f3f4f6}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell__back{width:24px;height:24px;border-radius:999px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell__title{width:72px;height:20px;margin-right:auto}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell__action{width:30px;height:30px;border-radius:999px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell__search{height:38px;margin:12px 16px;border-radius:8px}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell__list{min-height:0;flex:1;overflow:hidden}
:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell__chat{display:none;flex:1;background:#fff}
@media (min-width:640px){:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-filters{width:118px}}
@media (max-width:767px){:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-body{padding-top:1.75rem}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-toolbar{min-height:calc(3.5rem + 1px)}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-tabs>.iarf-app-loading__course-inner{height:56px}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-banner{min-height:28rem}}
@media (min-width:768px) and (max-width:1023px){:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-body{padding-top:1.75rem}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-toolbar{min-height:calc(6.75rem + 1px)}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-banner{min-height:24rem}}
@media (min-width:768px){:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-banner{min-height:19rem}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-banner>.iarf-app-loading__course-inner{padding-block:3.25rem 2.25rem}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-page{padding-top:2.75rem}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-cards{grid-template-columns:repeat(2,minmax(0,1fr))}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell{position:relative;max-width:1400px;height:calc(100vh - 120px);margin:32px auto;padding:0;border:1px solid #e5e7eb;border-radius:12px;box-shadow:0 1px 3px rgba(0,0,0,.1)}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell__sidebar{width:320px;flex:0 0 320px}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell__back{display:none}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-message-loading-shell__chat{display:block}}
@media (min-width:1024px){:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-banner{min-height:min(23.5rem + 5vw,29.5rem)}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__course-banner>.iarf-app-loading__course-inner{padding-block:3.5rem 3rem}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--course-unit .iarf-app-loading__course-body{grid-template-columns:19rem minmax(0,1fr)}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--course-about .iarf-app-loading__course-body{grid-template-columns:minmax(0,2fr) minmax(16rem,1fr)}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--course-unit .iarf-app-loading__course-nav,:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--course-about .iarf-app-loading__course-side{display:grid}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-body{grid-template-columns:17rem minmax(0,1fr)}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-filter{display:block}:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__shell--profile{gap:24px}}
@media (min-width:1280px){:where(html.iarf-network-app-page-root,body.iarf-app-page,#iarf-network-app-root,#iarf-app,[data-iarf-mount="app"],.iarf-network,.iarf-app--network,[data-iarf-app="network"]) .iarf-app-loading__catalog-cards{grid-template-columns:repeat(3,minmax(0,1fr))}}
/* First-paint dark surfaces for owned v1 roots. Literals mirror tokens.css
   (canvas #111820, surface #18222e, elevated #223041, sunken #0d141c, text
   #edf2f7, muted #b6c2cf, border #3d4d60); identical HTML in both modes, no
   preference in the markup. Explicit bound mode wins; the OS fallback only
   fires while no bound mode exists, so explicit Light always wins. */
html[data-iarf-mode='dark'] #iarf-network-app-root,html[data-iarf-mode='dark'] .iarf-network[data-iarf-appearance='v1'],html[data-iarf-mode='dark'] .iarf-network [data-iarf-appearance='v1']{color-scheme:dark}
html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) :is(.iarf-app-loading,.iarf-ssr-preview){color:#edf2f7}
/* The shell's critical border shorthand is important; dark color must match it before split CSS loads. */
html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) .iarf-course-view-shell{border-color:var(--iarf-appearance-border,#3d4d60)!important}
@media (prefers-color-scheme:dark){html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) .iarf-course-view-shell{border-color:var(--iarf-appearance-border,#3d4d60)!important}}
html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) :is(.iarf-app-loading__sidebar,.iarf-app-loading__content,.iarf-app-loading__profile-header,.iarf-app-loading__shell--course,.iarf-app-loading__shell--catalog,.iarf-app-loading__message-row,.iarf-message-loading-shell,.iarf-message-loading-shell__sidebar,.iarf-course-view-shell){background:#18222e;border-color:#3d4d60}
html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) :is(.iarf-app-loading__block,.iarf-app-loading__title,.iarf-app-loading__subtitle,.iarf-app-loading__card,.iarf-app-loading__course-nav-item,.iarf-app-loading__catalog-tabs,.iarf-app-loading__catalog-note,.iarf-app-loading__catalog-control,.iarf-app-loading__message-avatar,.iarf-app-loading__message-title,.iarf-app-loading__message-line,.iarf-message-loading-shell__back,.iarf-message-loading-shell__title,.iarf-message-loading-shell__action,.iarf-message-loading-shell__search){background:#223041}
html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) :is(.iarf-app-loading__shell--messages,.iarf-message-loading-shell__chat){background:#0d141c}html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) :is(.iarf-app-loading__course-toolbar,.iarf-app-loading__course-tabs,.iarf-app-loading__catalog-tabstrip,.iarf-app-loading__catalog-card){border-color:#3d4d60}html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) :is(.iarf-app-loading__course-banner){background:#111922}html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) :is(.iarf-app-loading__course-banner,.iarf-app-loading__catalog-banner) .iarf-app-loading__block{background:rgba(255,255,255,.12)}
html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) :is(.iarf-app-loading__message-row,.iarf-message-loading-shell__sidebar,.iarf-message-loading-shell__header){border-color:#3d4d60}html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) .iarf-app-loading__avatar{border-color:#18222e}
html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) :is(.iarf-ssr-preview__header){background:#0d141c;border-color:#3d4d60}
html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) :is(.iarf-ssr-preview__header h1,.iarf-ssr-preview__body h2){color:#edf2f7}
html[data-iarf-mode='dark'] :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']) :is(.iarf-ssr-preview__back,.iarf-ssr-preview__body p){color:#b6c2cf}
@media (prefers-color-scheme:dark){html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) :is(.iarf-app-loading,.iarf-ssr-preview){color:#edf2f7}html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) :is(.iarf-app-loading__sidebar,.iarf-app-loading__content,.iarf-app-loading__profile-header,.iarf-app-loading__shell--course,.iarf-app-loading__shell--catalog,.iarf-app-loading__message-row,.iarf-message-loading-shell,.iarf-message-loading-shell__sidebar,.iarf-course-view-shell){background:#18222e;border-color:#3d4d60}html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) :is(.iarf-app-loading__block,.iarf-app-loading__title,.iarf-app-loading__subtitle,.iarf-app-loading__card,.iarf-app-loading__course-nav-item,.iarf-app-loading__catalog-tabs,.iarf-app-loading__catalog-note,.iarf-app-loading__catalog-control,.iarf-app-loading__message-avatar,.iarf-app-loading__message-title,.iarf-app-loading__message-line,.iarf-message-loading-shell__back,.iarf-message-loading-shell__title,.iarf-message-loading-shell__action,.iarf-message-loading-shell__search){background:#223041}html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) :is(.iarf-app-loading__shell--messages,.iarf-message-loading-shell__chat){background:#0d141c}html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) :is(.iarf-app-loading__course-toolbar,.iarf-app-loading__course-tabs,.iarf-app-loading__catalog-tabstrip,.iarf-app-loading__catalog-card){border-color:#3d4d60}html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) :is(.iarf-app-loading__course-banner){background:#111922}html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) :is(.iarf-app-loading__course-banner,.iarf-app-loading__catalog-banner) .iarf-app-loading__block{background:rgba(255,255,255,.12)}html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) :is(.iarf-app-loading__message-row,.iarf-message-loading-shell__sidebar,.iarf-message-loading-shell__header){border-color:#3d4d60}html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) .iarf-app-loading__avatar{border-color:#18222e}html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) :is(.iarf-ssr-preview__header){background:#0d141c;border-color:#3d4d60}html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) :is(.iarf-ssr-preview__header h1,.iarf-ssr-preview__body h2){color:#edf2f7}html:not([data-iarf-mode]) :is(#iarf-network-app-root,.iarf-network[data-iarf-appearance='v1']:not([data-iarf-mode])) :is(.iarf-ssr-preview__back,.iarf-ssr-preview__body p){color:#b6c2cf}}
CSS;
    echo '<style id="iarf-network-critical-fieldset-reset">' . $critical_css . '</style>';
}
add_action( 'wp_head', 'iarf_network_print_critical_fieldset_reset', 1 );

/**
 * Keep the globally available search bridge cheap. Full frontend settings
 * hydrate group avatars, bookmarks, capability projections, and other app-only
 * data, none of which is needed to open or query search.
 */
function iarf_network_get_search_settings() {
    return [
        'localeContext'       => function_exists( 'iarf_locale_context_v1' ) ? iarf_locale_context_v1() : null,
        'site_locale'         => get_locale(),
        'root'                => esc_url_raw( rest_url() ),
        'nonce'               => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
        'nonce_url'           => esc_url_raw( admin_url( 'admin-ajax.php?action=rest-nonce' ) ),
        'user_id'             => get_current_user_id(),
        'app_root'            => '/network',
        'identity'            => iarf_network_identity(),
        'search_fallback_url' => add_query_arg( 's', '', home_url( '/' ) ),
        // The dialog loads this sheet only where its colours are not already on the page.
        'appearance_tokens_url' => plugins_url( 'inc/appearance-v1/tokens.css', __FILE__ ),
    ];
}

function iarf_network_manifest_css_files( $manifest, $entry_key, &$seen = array() ) {
    if ( isset( $seen[ $entry_key ] ) || ! isset( $manifest[ $entry_key ] ) || ! is_array( $manifest[ $entry_key ] ) ) {
        return array();
    }

    $seen[ $entry_key ] = true;
    $entry = $manifest[ $entry_key ];
    $css_files = isset( $entry['css'] ) && is_array( $entry['css'] ) ? $entry['css'] : array();

    if ( isset( $entry['imports'] ) && is_array( $entry['imports'] ) ) {
        foreach ( $entry['imports'] as $import_key ) {
            $css_files = array_merge( $css_files, iarf_network_manifest_css_files( $manifest, $import_key, $seen ) );
        }
    }

    return array_values( array_unique( $css_files ) );
}

/**
 * A script and every script it imports, as built: what a browser would otherwise find out about
 * one level at a time.
 *
 * @param array  $manifest  Vite manifest.
 * @param string $entry_key Manifest key.
 * @param array  $seen      Keys already visited.
 * @return string[] File names below `dist/`.
 */
function iarf_network_manifest_script_files( $manifest, $entry_key, &$seen = array() ) {
    if ( isset( $seen[ $entry_key ] ) || empty( $manifest[ $entry_key ]['file'] ) ) {
        return array();
    }
    $seen[ $entry_key ] = true;
    $files = array( (string) $manifest[ $entry_key ]['file'] );
    foreach ( (array) ( $manifest[ $entry_key ]['imports'] ?? array() ) as $import_key ) {
        $files = array_merge( $files, iarf_network_manifest_script_files( $manifest, $import_key, $seen ) );
    }
    return array_values( array_unique( $files ) );
}

/**
 * The page the app opens at this address, when it is one that is worth a head start.
 *
 * @return string Manifest key, or ''.
 */
function iarf_network_early_route_key() {
    if ( ! preg_match( '#/courses(?:/([^/]+)(?:/([^/]+))?.*)?$#', untrailingslashit( iarf_network_request_path() ), $match ) ) {
        return '';
    }
    if ( empty( $match[1] ) ) {
        return 'src/features/lms/pages/CourseCatalog/index.tsx';
    }
    return 'create' === $match[1] || in_array( $match[2] ?? '', array( 'manage', 'edit' ), true )
        ? ''
        : 'src/features/lms/pages/CourseView/index.tsx';
}

/**
 * Print hints for everything a course page or the catalogue is about to load, so that it loads at
 * once instead of one import after another.
 *
 * @param array  $manifest  Vite manifest.
 * @param string $route_key Manifest key of the page.
 */
function iarf_network_print_route_hints( $manifest, $route_key ) {
    $dist_url = plugin_dir_url( __FILE__ ) . 'frontend/dist/';
    $seen     = array();
    $printed  = array();
    foreach ( array( 'early.html', 'index.html', $route_key ) as $key ) {
        // Only the early script, which asks for the data and the picture, may compete with the
        // stylesheets: on a slow phone the whole app in front of them held the first paint for 1.7 s.
        $priority = 'early.html' === $key ? '' : ' fetchpriority="low"';
        foreach ( array_diff( iarf_network_manifest_script_files( $manifest, $key, $seen ), $printed ) as $file ) {
            $printed[] = $file;
            printf( '<link rel="modulepreload"%s href="%s">' . "\n", $priority, esc_url( $dist_url . $file ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- One of the two literals above.
        }
    }
    $app_seen = array();
    $app_css  = iarf_network_manifest_css_files( $manifest, 'index.html', $app_seen );
    $css_seen = array();
    foreach ( array_diff( iarf_network_manifest_css_files( $manifest, $route_key, $css_seen ), $app_css ) as $file ) {
        printf( '<link rel="preload" as="style" crossorigin href="%s">' . "\n", esc_url( $dist_url . $file ) );
    }
}

function iarf_network_enqueue_manifest_entry( $manifest, $entry_key, $script_handle, $deps = array(), $enqueue_script = true ) {
    if ( ! isset( $manifest[ $entry_key ] ) || ! is_array( $manifest[ $entry_key ] ) ) {
        return false;
    }

    $entry = $manifest[ $entry_key ];
    $dist_url = plugin_dir_url(__FILE__) . 'frontend/dist/';
    $script_enqueued = false;

    if ( $enqueue_script && isset( $entry['file'] ) ) {
        // Vite filenames are already content-hashed. A WordPress `?ver=` on
        // the entry makes it a different ES module from the queryless URL
        // imported by lazy chunks, duplicating module-scoped React contexts.
        wp_enqueue_script( $script_handle, $dist_url . $entry['file'], $deps, null, true );
        $script_enqueued = true;
    }

    $seen = array();
    $css_files = iarf_network_manifest_css_files( $manifest, $entry_key, $seen );
    foreach ( $css_files as $css_file ) {
        $style_handle = 'iarf-network-style-' . substr( md5( $css_file ), 0, 12 );
        if ( wp_style_is( $style_handle, 'enqueued' ) ) {
            continue;
        }

        // Vite injects imported chunk CSS by its content-hashed path. Keep the
        // WordPress URL identical so Vite can detect the existing stylesheet.
        wp_enqueue_style( $style_handle, $dist_url . $css_file, array(), null );
    }

    return $script_enqueued;
}

add_action('wp_footer', function() {
    if ( ! iarf_network_should_enqueue_shell_assets() ) {
        return;
    }

    echo '<div ' . iarf_network_root_attributes(
        'iarf-network-shell-root',
        array(
            'id'                     => 'iarf-network-shell-root',
            'data-iarf-product-kind' => 'react-shell',
        )
    ) . '></div>';
}, 5);

// Enqueue the full app, logged-in shell, and tiny global search bridge independently.
add_action('wp_enqueue_scripts', function() {
    $is_app_page = get_query_var('iarf_network_app');
    $is_register_page = iarf_network_is_register_page();
    $should_enqueue_app_assets = iarf_network_should_enqueue_app_assets();
    $should_enqueue_shell_assets = iarf_network_should_enqueue_shell_assets();
    $should_enqueue_search_assets = ! is_admin();

    if ( ! $should_enqueue_app_assets && ! $should_enqueue_shell_assets && ! $should_enqueue_search_assets ) {
        return;
    }

    $is_full_app = iarf_network_is_full_app_request();
    $is_course = iarf_network_is_course_route();
    $is_public_page = iarf_network_is_public_poll_route() || iarf_network_is_public_roster_share_route();
    $is_protected_block = ( ! is_user_logged_in() && $is_app_page && ! $is_register_page && ! IARF_Identity_Presentation::is_onboarding() && ! $is_course && ! $is_public_page );

    $dist_path = plugin_dir_path(__FILE__) . 'frontend/dist';
    $manifest_path = $dist_path . '/.vite/manifest.json';
    $app_script_enqueued = false;
    $shell_script_enqueued = false;
    $search_script_enqueued = false;

    if ( file_exists( $manifest_path ) ) {
        $manifest = json_decode( file_get_contents( $manifest_path ), true );
        if ( ! is_array( $manifest ) ) {
            return;
        }

        if ( $should_enqueue_app_assets ) {
            $deps      = array( 'wp-i18n' );
            $route_key = $is_protected_block ? '' : iarf_network_early_route_key();
            if ( '' !== $route_key && iarf_network_enqueue_manifest_entry( $manifest, 'early.html', 'iarf-network-early' ) ) {
                $deps[] = 'iarf-network-early';
                add_action(
                    'wp_head',
                    static function () use ( $manifest, $route_key ) {
                        iarf_network_print_route_hints( $manifest, $route_key );
                    },
                    2
                );
            }
            if ( iarf_network_is_pandatask_route() && wp_script_is( 'pandat69-bundle', 'registered' ) ) {
                $deps[] = 'pandat69-bundle';
            }

            $app_script_enqueued = iarf_network_enqueue_manifest_entry(
                $manifest,
                'index.html',
                'iarf-react',
                $deps,
                ! $is_protected_block
            );
        }

        if ( $should_enqueue_shell_assets ) {
            $shell_script_enqueued = iarf_network_enqueue_manifest_entry(
                $manifest,
                'shell.html',
                'iarf-network-shell',
                array( 'wp-i18n' ),
                true
            );
        }

        if ( $should_enqueue_search_assets ) {
            $search_script_enqueued = iarf_network_enqueue_manifest_entry(
                $manifest,
                'search.html',
                'iarf-network-search',
                array( 'wp-i18n' ),
                true
            );
        }
    }

    if ( ! $app_script_enqueued && ! $shell_script_enqueued && ! $search_script_enqueued ) {
        return;
    }

    $translation_handles = array();
    if ( $app_script_enqueued ) {
        $translation_handles[] = 'iarf-react';
    }
    if ( $shell_script_enqueued ) {
        $translation_handles[] = 'iarf-network-shell';
    }
    if ( $search_script_enqueued ) {
        $translation_handles[] = 'iarf-network-search';
    }
    iarf_network_register_locale_scripts_v1( $translation_handles );

    if ( $app_script_enqueued || $shell_script_enqueued ) {
        $settings = iarf_network_get_frontend_settings();
        if ( $app_script_enqueued ) {
            $app_settings = $settings + array(
                'translation_parts' => iarf_network_translation_parts_v1(
                    __DIR__ . '/languages',
                    function_exists( 'iarf_locale_selected_v1' ) ? iarf_locale_selected_v1() : 'en_US',
                    plugins_url( 'languages', __FILE__ )
                ),
            );
            wp_localize_script( 'iarf-react', 'IARF_Settings', $app_settings );
        }
        if ( $shell_script_enqueued ) {
            wp_localize_script( 'iarf-network-shell', 'IARF_Settings', $settings );
        }
    }
    if ( $search_script_enqueued ) {
        wp_localize_script(
            'iarf-network-search',
            'IARF_Search_Settings',
            iarf_network_get_search_settings()
        );
    }
}, 999);

// Add type="module" to Network Vite entry scripts.
add_filter('script_loader_tag', function($tag, $handle, $src) {
    $module_handles = array( 'iarf-react', 'iarf-network-shell', 'iarf-network-search', 'iarf-network-early' );
    // A module runs after parsing; its catalogue file (inc/localisation.php) is
    // printed just before it and only it reads it, so it need not block the
    // parser. Deferred classic scripts and modules run in document order.
    $catalogue_handles = array_map( static fn( $module ) => $module . '-i18n', $module_handles );
    $is_module         = in_array( $handle, $module_handles, true );
    if ( ! $is_module && ! in_array( $handle, $catalogue_handles, true ) ) {
        return $tag;
    }

    $processor = new WP_HTML_Tag_Processor( $tag );
    while ( $processor->next_tag( 'SCRIPT' ) ) {
        if ( $processor->get_attribute( 'id' ) === $handle . '-js'
            && null !== $processor->get_attribute( 'src' ) ) {
            if ( $is_module ) {
                $processor->set_attribute( 'type', 'module' );
            } else {
                $processor->set_attribute( 'defer', true );
            }
            return $processor->get_updated_html();
        }
    }

    return $tag;
}, 10, 3);

/**
 * Reusable progressively enhanced trigger. Without JavaScript it falls back
 * to WordPress's native public search.
 */
function iarf_network_search_trigger( $atts = [] ) {
    $atts = shortcode_atts( [
        'label'      => __( 'Search', 'iarf-network' ),
        'class'      => 'iarf-search-trigger',
        'scope'      => 'global',
        'group_id'   => 0,
        'group_name' => '',
        'group_slug' => '',
    ], (array) $atts, 'iarf_network_search' );
    $scope = $atts['scope'] === 'group' && (int) $atts['group_id'] > 0 ? 'group' : 'global';
    return sprintf(
        '<a href="%1$s" class="%2$s" data-iarf-search-trigger data-iarf-search-scope="%3$s"%4$s%5$s%6$s>%7$s</a>',
        esc_url( add_query_arg( 's', '', home_url( '/' ) ) ),
        esc_attr( $atts['class'] ),
        esc_attr( $scope ),
        $scope === 'group' ? ' data-iarf-search-group-id="' . esc_attr( (int) $atts['group_id'] ) . '"' : '',
        $scope === 'group' && $atts['group_name'] !== '' ? ' data-iarf-search-group-name="' . esc_attr( $atts['group_name'] ) . '"' : '',
        $scope === 'group' && $atts['group_slug'] !== '' ? ' data-iarf-search-group-slug="' . esc_attr( $atts['group_slug'] ) . '"' : '',
        esc_html( $atts['label'] )
    );
}
add_shortcode( 'iarf_network_search', 'iarf_network_search_trigger' );
// Retain the concise alias used by early adopters of the Network-owned bridge.
add_shortcode( 'iarf_search_trigger', 'iarf_network_search_trigger' );

/**
 * --- PERMALINK & REDIRECT LOGIC ---
 */

require_once plugin_dir_path( __FILE__ ) . 'inc/services/class-network-url-filters.php';
IARF_Network_Url_Filters::register();

add_filter( 'bp_get_groups_directory_permalink', function() { return home_url( '/network/groups/' ); } );
add_filter( 'bp_get_members_directory_permalink', function() { return home_url( '/network/members/' ); } );
add_filter( 'bp_get_activity_directory_permalink', function() { return home_url( '/network/activity/' ); } );
add_filter( 'bp_activity_get_permalink', function( $link, $activity_obj ) { return isset( $activity_obj->id ) ? home_url( '/network/activity/' . $activity_obj->id . '/' ) : $link; }, 10, 2 );

add_action( 'template_redirect', function() {
    if ( get_query_var('iarf_network_app') ) return;
    $uri = $_SERVER['REQUEST_URI'];
    if ( strpos( $uri, '/messages/view/' ) !== false && preg_match( '/\/messages\/view\/(\d+)/', $uri, $matches ) ) { wp_safe_redirect( home_url( '/network/messages/?thread_id=' . $matches[1] ), 301 ); exit; }
    $app_url = IARF_BuddyPress_Front_Door::app_url();
    if ( '' !== $app_url ) { wp_safe_redirect( $app_url, 301 ); exit; }
}, 1 );

/**
 * --- SHORTCODES ---
 */
add_shortcode('feed', function($atts) {
    return is_user_logged_in()
        ? '<div ' . iarf_network_root_attributes( 'iarf-feed-container', array(
            'data-tag' => $atts['tag'],
            'style'    => 'display:block; width:100%; min-height:200px;',
        ) ) . '></div>'
        : iarf_network_embed_login_prompt();
});
add_shortcode('iarf_group', function($atts) {
    return is_user_logged_in()
        ? '<div ' . iarf_network_root_attributes( 'iarf-group-embed', array(
            'data-slug' => $atts['slug'],
            'style'     => 'display:block; width:100%; min-height:400px;',
        ) ) . '></div>'
        : iarf_network_embed_login_prompt();
});
add_shortcode('iarf_theme', function($atts) {
    return is_user_logged_in()
        ? '<div ' . iarf_network_root_attributes( 'iarf-theme-embed', array(
            'data-slug' => $atts['slug'],
            'style'     => 'display:block; width:100%; min-height:400px;',
        ) ) . '></div>'
        : iarf_network_embed_login_prompt();
});

/**
 * --- ADMIN ---
 */
function iarf_admin_maintenance_commands() {
    return [
        'topics.index.rebuild' => [
            'label'   => __( 'Rebuild topic index', 'iarf-network' ),
            'payload' => [],
        ],
        'integration.vapid.legacy-options.purge' => [
            'label'   => __( 'Remove legacy VAPID options', 'iarf-network' ),
            'payload' => [],
        ],
    ];
}

function iarf_admin_command_transient_key( $kind, $user_id, $id ) {
    return 'iarf_admin_' . sanitize_key( $kind ) . '_' . (int) $user_id . '_' . substr(
        hash( 'sha256', (string) $id ),
        0,
        32
    );
}

function iarf_admin_command_redirect( array $query = [] ) {
    wp_safe_redirect( add_query_arg(
        $query,
        admin_url( 'options-general.php?page=iarf-pwa' )
    ) );
    exit;
}

add_action( 'admin_post_iarf_preview_admin_command', function() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You are not allowed to run this maintenance action.', 'iarf-network' ), '', [ 'response' => 403 ] );
    }
    $nonce_verified = check_admin_referer( 'iarf_preview_admin_command' ) !== false;
    $command = sanitize_text_field( wp_unslash( $_POST['command_name'] ?? '' ) );
    $commands = iarf_admin_maintenance_commands();
    if ( ! isset( $commands[ $command ] ) ) {
        wp_die( esc_html__( 'Unknown maintenance command.', 'iarf-network' ), '', [ 'response' => 400 ] );
    }
    $bus = $GLOBALS['iarf_admin_command_bus'] ?? null;
    if ( ! $bus instanceof IARF_Admin_Command_Bus ) {
        wp_die( esc_html__( 'The administrative command service is unavailable.', 'iarf-network' ), '', [ 'response' => 503 ] );
    }
    $context = iarf_admin_command_context_from_admin_post( $nonce_verified, '' );
    $preview = $bus->preview( $command, $commands[ $command ]['payload'], $context );
    if ( is_wp_error( $preview ) ) {
        wp_die( esc_html( $preview->get_error_message() ), '', [ 'response' => 500 ] );
    }
    $preview_id = bin2hex( random_bytes( 16 ) );
    set_transient(
        iarf_admin_command_transient_key( 'preview', get_current_user_id(), $preview_id ),
        [
            'command'         => $command,
            'payload'         => $commands[ $command ]['payload'],
            'preview'         => $preview,
            'idempotency_key' => 'admin-' . bin2hex( random_bytes( 16 ) ),
        ],
        10 * MINUTE_IN_SECONDS
    );
    iarf_admin_command_redirect( [ 'iarf_command_preview' => $preview_id ] );
} );

add_action( 'admin_post_iarf_execute_admin_command', function() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You are not allowed to run this maintenance action.', 'iarf-network' ), '', [ 'response' => 403 ] );
    }
    $preview_id = sanitize_text_field( wp_unslash( $_POST['preview_id'] ?? '' ) );
    if ( ! preg_match( '/^[a-f0-9]{32}$/', $preview_id ) ) {
        wp_die( esc_html__( 'The maintenance preview is invalid.', 'iarf-network' ), '', [ 'response' => 400 ] );
    }
    $nonce_verified = check_admin_referer( 'iarf_execute_admin_command_' . $preview_id ) !== false;
    $key = iarf_admin_command_transient_key( 'preview', get_current_user_id(), $preview_id );
    $stored = get_transient( $key );
    if ( ! is_array( $stored ) ) {
        wp_die( esc_html__( 'The maintenance preview has expired. Preview the command again.', 'iarf-network' ), '', [ 'response' => 409 ] );
    }
    delete_transient( $key );
    $commands = iarf_admin_maintenance_commands();
    $command = (string) ( $stored['command'] ?? '' );
    if ( ! isset( $commands[ $command ] ) || ! hash_equals(
        hash( 'sha256', wp_json_encode( $commands[ $command ]['payload'] ) ),
        hash( 'sha256', wp_json_encode( $stored['payload'] ?? null ) )
    ) ) {
        wp_die( esc_html__( 'The maintenance preview no longer matches this command.', 'iarf-network' ), '', [ 'response' => 409 ] );
    }
    $payload = $stored['payload'];
    $payload['_confirmation_token'] = (string) ( $stored['preview']['confirmation_token'] ?? '' );
    $context = iarf_admin_command_context_from_admin_post(
        $nonce_verified,
        (string) ( $stored['idempotency_key'] ?? '' )
    );
    $bus = $GLOBALS['iarf_admin_command_bus'] ?? null;
    $result = $bus instanceof IARF_Admin_Command_Bus
        ? $bus->execute( $command, $payload, $context )
        : new WP_Error( 'admin_command_unavailable', 'The administrative command service is unavailable.' );
    $notice_id = bin2hex( random_bytes( 16 ) );
    set_transient(
        iarf_admin_command_transient_key( 'notice', get_current_user_id(), $notice_id ),
        is_wp_error( $result )
            ? [ 'success' => false, 'message' => $result->get_error_message() ]
            : [ 'success' => true, 'message' => $commands[ $command ]['label'] . ': ' . __( 'completed.', 'iarf-network' ), 'result' => $result ],
        5 * MINUTE_IN_SECONDS
    );
    iarf_admin_command_redirect( [ 'iarf_command_notice' => $notice_id ] );
} );

add_action('admin_menu', function() {
    $short_name = esc_html( iarf_network_short_name() );
    add_options_page( $short_name . ' PWA Settings', esc_html( $short_name . ' PWA' ), 'manage_options', 'iarf-pwa', 'iarf_pwa_settings_page' );
});
function iarf_pwa_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You are not allowed to manage these settings.', 'iarf-network' ) );
    }

    $public_key = function_exists( 'iarf_vapid_public_key' ) ? iarf_vapid_public_key() : '';
    $private_configured = function_exists( 'iarf_vapid_private_key' ) && iarf_vapid_private_key() !== '';
    $preview = null;
    $preview_id = sanitize_text_field( wp_unslash( $_GET['iarf_command_preview'] ?? '' ) );
    if ( preg_match( '/^[a-f0-9]{32}$/', $preview_id ) ) {
        $preview = get_transient( iarf_admin_command_transient_key( 'preview', get_current_user_id(), $preview_id ) );
    }
    $notice = null;
    $notice_id = sanitize_text_field( wp_unslash( $_GET['iarf_command_notice'] ?? '' ) );
    if ( preg_match( '/^[a-f0-9]{32}$/', $notice_id ) ) {
        $notice_key = iarf_admin_command_transient_key( 'notice', get_current_user_id(), $notice_id );
        $notice = get_transient( $notice_key );
        delete_transient( $notice_key );
    }
    $commands = iarf_admin_maintenance_commands();
    ?>
    <div class="wrap">
        <h1><?php
            /* translators: %s: short name of the organisation. */
            echo esc_html( sprintf( __( '%s PWA Configuration', 'iarf-network' ), iarf_network_short_name() ) );
        ?></h1>
        <?php if ( is_array( $notice ) ) : ?>
            <div class="notice <?php echo ! empty( $notice['success'] ) ? 'notice-success' : 'notice-error'; ?> is-dismissible"><p>
                <?php echo esc_html( (string) ( $notice['message'] ?? '' ) ); ?>
            </p></div>
        <?php endif; ?>
        <h2><?php esc_html_e( 'Push credentials', 'iarf-network' ); ?></h2>
        <p><?php esc_html_e( 'VAPID credentials are managed only in protected host configuration and cannot be read or changed through WordPress.', 'iarf-network' ); ?></p>
        <table class="widefat striped" style="max-width:720px">
            <tbody>
                <tr>
                    <th><?php esc_html_e( 'Public key', 'iarf-network' ); ?></th>
                    <td><?php echo $public_key !== '' ? esc_html__( 'Configured', 'iarf-network' ) : esc_html__( 'Not configured', 'iarf-network' ); ?></td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Private key', 'iarf-network' ); ?></th>
                    <td><?php echo $private_configured ? esc_html__( 'Configured', 'iarf-network' ) : esc_html__( 'Not configured', 'iarf-network' ); ?></td>
                </tr>
            </tbody>
        </table>

        <?php if ( is_array( $preview ) && isset( $commands[ $preview['command'] ?? '' ] ) ) : ?>
            <div class="notice notice-warning" style="padding:12px 16px; margin-top:20px; max-width:900px">
                <h2><?php esc_html_e( 'Review destructive command', 'iarf-network' ); ?></h2>
                <p><strong><?php echo esc_html( $commands[ $preview['command'] ]['label'] ); ?></strong></p>
                <pre style="max-height:360px; overflow:auto; background:#fff; padding:12px"><?php
                    echo esc_html( wp_json_encode( $preview['preview']['preview'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
                ?></pre>
                <p><?php esc_html_e( 'Confirm only after reviewing the impact and taking any required backup.', 'iarf-network' ); ?></p>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="iarf_execute_admin_command">
                    <input type="hidden" name="preview_id" value="<?php echo esc_attr( $preview_id ); ?>">
                    <?php wp_nonce_field( 'iarf_execute_admin_command_' . $preview_id ); ?>
                    <?php submit_button( __( 'Confirm and apply', 'iarf-network' ), 'primary', 'submit', false ); ?>
                </form>
            </div>
        <?php endif; ?>

        <hr>
        <h2><?php esc_html_e( 'Topic index', 'iarf-network' ); ?></h2>
        <p><?php esc_html_e( 'Recalculate the topic listing projection from canonical BuddyPress activity records.', 'iarf-network' ); ?></p>
        <?php iarf_render_admin_command_preview_form( 'topics.index.rebuild', $commands ); ?>
    </div>
    <?php
}

function iarf_render_admin_command_preview_form( $command, array $commands ) {
    if ( ! isset( $commands[ $command ] ) ) return;
    ?>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <input type="hidden" name="action" value="iarf_preview_admin_command">
        <input type="hidden" name="command_name" value="<?php echo esc_attr( $command ); ?>">
        <?php wp_nonce_field( 'iarf_preview_admin_command' ); ?>
        <?php submit_button( __( 'Preview impact', 'iarf-network' ), 'secondary', 'submit', false ); ?>
    </form>
    <?php
}
