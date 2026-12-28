<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/site-languages.php';

if ( ! defined( 'IARF_NETWORK_REWRITE_RULES_VERSION' ) ) {
    // Bump when a route is added or removed so installs flush exactly once.
    define( 'IARF_NETWORK_REWRITE_RULES_VERSION', '6' );
}

function iarf_network_register_rewrite_rules(): void {
    // Whole segments only: `/network-guide/` or `/registered-charities/` stays an
    // ordinary page. iarf_network_path_is_route() matches the same way.
    add_rewrite_rule('^network(?:/(.*))?$', 'index.php?iarf_network_app=1', 'top');
    add_rewrite_rule('^register(?:/(.*))?$', 'index.php?iarf_network_app=1', 'top');
    add_rewrite_rule('^service-worker\.js$', 'index.php?iarf_pwa_sw=1', 'top');
    add_rewrite_rule('^manifest\.webmanifest$', 'index.php?iarf_pwa_manifest=1', 'top');
    if ( function_exists( 'iarf_network_equivalents_helper_ready' ) && iarf_network_equivalents_helper_ready() ) {
        // The launch set is enforced at request time; the rewrites cover every
        // prefix language so a launch-set change never needs a rules flush.
        add_rewrite_rule(
            iarf_network_prefixed_catalogue_rule(),
            'index.php?iarf_network_app=1&iarf_network_content_language=$matches[1]',
            'top'
        );
        add_rewrite_rule(
            iarf_network_prefixed_course_rule(),
            'index.php?iarf_network_app=1&iarf_network_content_language=$matches[1]&iarf_network_course_slug=$matches[2]',
            'top'
        );
        add_rewrite_rule(
            iarf_network_prefixed_course_subroute_rule(),
            'index.php?iarf_network_app=1&iarf_network_content_language=$matches[1]&iarf_network_course_slug=$matches[2]',
            'top'
        );
        // Guests register in their language. Both rules precede the catch-all below, which
        // would send every other prefixed Network path to its bare address.
        add_rewrite_rule(
            iarf_network_prefixed_register_rule(),
            'index.php?iarf_network_app=1&iarf_network_content_language=$matches[1]',
            'top'
        );
        add_rewrite_rule(
            iarf_network_prefixed_onboarding_rule(),
            'index.php?iarf_network_app=1&iarf_network_content_language=$matches[1]',
            'top'
        );
    }
}

/**
 * Register the catch-all for prefixed Network paths without a prefixed page.
 *
 * WordPress tries rules in order, and a `bottom` rule comes after core's page
 * rule, which matches any path, so this is a `top` rule registered after every
 * other one: `init` priority 15 follows the Network and calendar rules
 * (priority 10) and precedes the rules flush (priority 20).
 */
function iarf_network_register_prefixed_network_rule(): void {
    if ( ! function_exists( 'iarf_network_equivalents_helper_ready' ) || ! iarf_network_equivalents_helper_ready() ) {
        return;
    }
    add_rewrite_rule(
        iarf_network_prefixed_network_rule(),
        'index.php?iarf_network_content_language=$matches[1]',
        'top'
    );
}

/**
 * Flush stored rewrite rules once after a route change.
 *
 * Activation already flushes; this covers upgrades where activation does not
 * run.
 */
function iarf_network_maybe_flush_rewrite_rules(): void {
    if ( ! function_exists( 'iarf_network_equivalents_revision_ready' ) || ! iarf_network_equivalents_revision_ready() ) {
        return;
    }
    $signature = iarf_network_rewrite_rules_signature();
    if ( IARF_Schema_Version::is_current( 'iarf_network_rewrite_rules_version', $signature ) ) {
        return;
    }
    flush_rewrite_rules( false );
    update_option( 'iarf_network_rewrite_rules_version', $signature, true );
}

/**
 * The version the stored rewrite rules are checked against: the code's rule version and the prefix languages. A change
 * to the site's prefixes flushes the rules once. So does the first request after an update, which drops any prefixed
 * rules the site no longer serves.
 *
 * @return string
 */
function iarf_network_rewrite_rules_signature(): string {
    return IARF_NETWORK_REWRITE_RULES_VERSION . ':' . implode( ',', iarf_network_prefix_languages() );
}

function iarf_network_activate(): void {
    // A site that never had the tables is new: its administrator is offered the setup page.
    if ( false === get_option( IARF_Schema_Installers::OPTION ) ) {
        add_option( IARF_Setup_Page::OFFERED, '1', '', false );
    }
    IARF_Schema_Installers::run( 'activate' );
    IARF_Recurring_Job_Check::forget_all();
    iarf_network_register_rewrite_rules();
    if ( class_exists( 'IARF_Events_Module' ) ) {
        IARF_Events_Module::activate();
    }
    iarf_network_register_prefixed_network_rule();
    flush_rewrite_rules( false );
}

/**
 * Whether the site serves pretty permalinks. Plain permalinks have no rewrite rules, so the Network's addresses
 * show the blog's front page.
 */
function iarf_network_permalinks_are_pretty(): bool {
    return '' !== (string) get_option( 'permalink_structure', '' );
}

function iarf_network_permalinks_settings_link(): string {
    return '<a href="' . esc_url( admin_url( 'options-permalink.php' ) ) . '">'
        . esc_html__( 'Settings > Permalinks', 'iarf-network' ) . '</a>';
}

/** Site Health: the state of the permalink structure the Network depends on. */
function iarf_network_site_health_permalinks(): array {
    $pretty = iarf_network_permalinks_are_pretty();
    return array(
        'label'       => $pretty
            ? /* translators: %s: name of the Network. */ sprintf( __( 'Pretty permalinks are on for %s', 'iarf-network' ), iarf_network_name() )
            : /* translators: %s: name of the Network. */ sprintf( __( 'The %s needs pretty permalinks', 'iarf-network' ), iarf_network_name() ),
        'status'      => $pretty ? 'good' : 'critical',
        'badge'       => array( 'label' => iarf_network_name(), 'color' => $pretty ? 'blue' : 'red' ),
        'description' => '<p>' . ( $pretty
            ? esc_html__( 'The Network’s addresses are served.', 'iarf-network' )
            : wp_kses_post( sprintf(
                /* translators: %s: link to the Permalinks settings, labelled "Settings > Permalinks". */
                __( 'Plain permalinks serve the blog’s front page at every Network address. Choose a structure other than Plain under %s.', 'iarf-network' ),
                iarf_network_permalinks_settings_link()
            ) ) ) . '</p>',
        'actions'     => $pretty ? '' : '<p>' . iarf_network_permalinks_settings_link() . '</p>',
        'test'        => 'iarf_network_site_health_permalinks',
    );
}

add_filter( 'site_status_tests', static function ( array $tests ): array {
    $tests['direct']['iarf_network_permalinks'] = array(
        'label' => /* translators: %s: name of the Network. */ sprintf( __( '%s addresses', 'iarf-network' ), iarf_network_name() ),
        'test'  => 'iarf_network_site_health_permalinks',
    );
    return $tests;
} );

/**
 * One plain notice for an administrator on the dashboard while the Network cannot be reached. It is not dismissable:
 * the site does not work without the setting, and the notice goes once the setting is changed.
 */
add_action( 'admin_notices', static function (): void {
    if ( ! current_user_can( 'manage_options' ) || iarf_network_permalinks_are_pretty() ) {
        return;
    }
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( ! $screen || 'dashboard' !== $screen->id ) {
        return;
    }
    echo '<div class="notice notice-error"><p>' . wp_kses_post( sprintf(
        /* translators: 1: name of the Network, 2: link to the Permalinks settings, labelled "Settings > Permalinks". */ __( 'The %1$s’s addresses do not work with plain permalinks. Choose a structure other than Plain under %2$s.', 'iarf-network' ), iarf_network_name(),
        iarf_network_permalinks_settings_link()
    ) ) . '</p></div>';
} );
