<?php
/**
 * The places a member goes to most, for the theme's phone menu.
 *
 * On a phone the theme's own menu button is the obvious one to open, and it used to hold the
 * website's pages only. The theme asks for these links through a filter and prints them first.
 * Shape: a heading, and links of key, label and URL. The theme has an icon for each key used here.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * @param mixed $navigation What another plugin offered: a heading and a list of links.
 * @return mixed
 */
function iarf_network_theme_member_navigation( $navigation ) {
    $user = wp_get_current_user();
    if ( ! $user->exists() || ! iarf_user_is_approved( $user->ID ) ) {
        return $navigation;
    }
    return [
        'heading' => iarf_network_name(),
        'links'   => [
            [
                'key'   => 'activity',
                'label' => __( 'All Activity', 'iarf-network' ),
                'url'   => home_url( '/network/activity' ),
            ],
            [
                'key'   => 'groups',
                'label' => __( 'Groups', 'iarf-network' ),
                'url'   => home_url( '/network/groups' ),
            ],
            [
                'key'   => 'messages',
                'label' => __( 'Messages', 'iarf-network' ),
                'url'   => home_url( '/network/messages' ),
            ],
            [
                'key'   => 'notifications',
                'label' => __( 'Notifications', 'iarf-network' ),
                'url'   => home_url( '/network/members/' . rawurlencode( $user->user_nicename ) . '/notifications' ),
            ],
        ],
    ];
}
add_filter( 'iarf_theme_member_navigation', 'iarf_network_theme_member_navigation' );
