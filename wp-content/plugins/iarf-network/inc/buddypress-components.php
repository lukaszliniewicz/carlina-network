<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The BuddyPress parts that the Network needs. BuddyPress switches new parts
 * off, and nothing here switches them on unasked: an administrator does it
 * with one button, which runs BuddyPress's own installer.
 */

/** Whether a BuddyPress component is switched on. Without BuddyPress, none is. */
function iarf_network_buddypress_component_active( string $component ): bool {
    return function_exists( 'bp_is_active' ) && bp_is_active( $component );
}

/** The components the Network needs that are switched off. */
function iarf_network_missing_buddypress_components(): array {
    return array_values( array_filter(
        [ 'groups', 'messages' ],
        static function ( string $component ): bool {
            return ! iarf_network_buddypress_component_active( $component );
        }
    ) );
}

/**
 * Switches on the missing components as BuddyPress's own settings page does:
 * installs their tables, creates their pages, then saves the list. When nothing
 * is missing it changes nothing, so running it twice is harmless.
 *
 * @return string[] The components that were switched on.
 */
function iarf_network_switch_on_buddypress_components(): array {
    $missing = iarf_network_missing_buddypress_components();
    if ( [] === $missing || ! function_exists( 'bp_get_option' ) ) {
        return [];
    }

    $components = (array) bp_get_option( 'bp-active-components', [] );
    foreach ( $missing as $component ) {
        $components[ $component ] = 1;
    }

    if ( ! function_exists( 'bp_core_install' ) ) {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        require_once buddypress()->plugin_dir . '/bp-core/admin/bp-core-admin-schema.php';
    }
    bp_core_install( $components );
    bp_core_add_page_mappings( $components );
    bp_update_option( 'bp-active-components', $components );
    if ( in_array( 'groups', $missing, true ) ) {
        bp_delete_rewrite_rules();
    }

    return $missing;
}

add_action( 'admin_notices', 'iarf_network_buddypress_notice' );

/**
 * One notice for an administrator on the dashboard or the Plugins screen while
 * a part is off. It is not dismissable: the Network does not work without them.
 */
function iarf_network_buddypress_notice(): void {
    if ( ! current_user_can( 'manage_options' ) || ! function_exists( 'bp_is_active' ) ) {
        return;
    }
    if ( [] === iarf_network_missing_buddypress_components() ) {
        return;
    }
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( ! $screen || ! in_array( $screen->id, [ 'dashboard', 'plugins' ], true ) ) {
        return;
    }

    echo '<div class="notice notice-error"><p>'
        . sprintf( /* translators: %s: name of the Network. */ esc_html__( 'The %s needs the Groups and Messages parts of BuddyPress, which are switched off on this site.', 'iarf-network' ), esc_html( iarf_network_name() ) )
        . '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
        . '<input type="hidden" name="action" value="iarf_network_enable_buddypress_components" />'
        . wp_nonce_field( 'iarf_network_enable_buddypress_components', '_wpnonce', true, false )
        . '<p><button type="submit" class="button button-primary">'
        . esc_html__( 'Switch on Groups and Messages', 'iarf-network' )
        . '</button></p></form></div>';
}

add_action( 'admin_post_iarf_network_enable_buddypress_components', 'iarf_network_enable_buddypress_components_action' );

function iarf_network_enable_buddypress_components_action(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You are not allowed to change the BuddyPress parts of this site.', 'iarf-network' ), '', [ 'response' => 403 ] );
    }
    check_admin_referer( 'iarf_network_enable_buddypress_components' );
    iarf_network_switch_on_buddypress_components();
    wp_safe_redirect( wp_get_referer() ?: admin_url() );
    exit;
}

add_filter( 'site_status_tests', 'iarf_network_buddypress_site_health_tests' );

function iarf_network_buddypress_site_health_tests( array $tests ): array {
    $tests['direct']['iarf_network_buddypress_components'] = [
        'label' => /* translators: %s: name of the Network. */ sprintf( __( '%s: BuddyPress parts', 'iarf-network' ), iarf_network_name() ),
        'test'  => 'iarf_network_buddypress_site_health',
    ];
    return $tests;
}

function iarf_network_buddypress_site_health(): array {
    $ready = [] === iarf_network_missing_buddypress_components();
    return [
        'label'       => $ready
            ? __( 'The groups and messages parts of BuddyPress are switched on', 'iarf-network' )
            : __( 'Groups or messages are switched off in BuddyPress', 'iarf-network' ),
        'status'      => $ready ? 'good' : 'critical',
        'badge'       => [ 'label' => iarf_network_name(), 'color' => $ready ? 'blue' : 'red' ],
        'description' => '<p>' . esc_html( $ready
            ? __( 'The group pages and the chat have what they need.', 'iarf-network' )
            : __( 'The Network needs both parts. Switch them on under BuddyPress > Components, or with the button on the dashboard.', 'iarf-network' )
        ) . '</p>',
        'actions'     => $ready ? '' : '<p><a href="' . esc_url( admin_url( 'admin.php?page=bp-components' ) ) . '">' . esc_html__( 'BuddyPress components', 'iarf-network' ) . '</a></p>',
        'test'        => 'iarf_network_buddypress_components',
    ];
}
