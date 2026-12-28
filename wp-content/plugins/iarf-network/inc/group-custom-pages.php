<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Group-page routes share BuddyPress' tab namespace. Keep custom pages out of
 * native routes while otherwise preserving WordPress' stable post_name.
 */
if ( ! function_exists( 'iarf_group_page_reserved_navigation_slugs' ) ) {
    function iarf_group_page_reserved_navigation_slugs() {
        return [
            'home', 'members', 'events', 'roster', 'meetings', 'documents',
            'library', 'polls', 'tasks', 'work-logs', 'address-book', 'email', 'manage', 'create',
            // BuddyPress core and common group extensions can register these
            // virtual tabs even when they are not emitted by our React nav.
            'activity', 'forum', 'forums', 'media', 'photos', 'calendar',
            'settings', 'invite', 'invites', 'send-invites', 'admin',
            'delete', 'details', 'avatar', 'cover-image', 'requests',
            'membership-requests', 'group-invites',
        ];
    }
}

if ( ! function_exists( 'iarf_group_page_navigation_slug' ) ) {
    function iarf_group_page_navigation_slug( $page, $group_pages = [] ) {
        $page_id = (int) ( is_object( $page ) ? ( $page->ID ?? 0 ) : $page );
        $stored_slug = $page_id > 0 && function_exists( 'get_post_meta' )
            ? trim( (string) get_post_meta( $page_id, '_iarf_navigation_slug', true ) )
            : '';
        $post_name = is_object( $page ) ? ( $page->post_name ?? '' ) : '';
        $slug = trim( (string) $post_name );
        $reserved_slugs = iarf_group_page_reserved_navigation_slugs();
        $stored_slug_is_valid = $stored_slug !== ''
            && function_exists( 'sanitize_key' )
            && $stored_slug === sanitize_key( $stored_slug )
            && ! in_array( strtolower( $stored_slug ), $reserved_slugs, true );
        $other_slugs = [];
        $other_stored_slugs = [];
        $has_post_name_collision = false;

        foreach ( (array) $group_pages as $candidate ) {
            $candidate_id = (int) ( is_object( $candidate ) ? ( $candidate->ID ?? 0 ) : 0 );
            if ( ! is_object( $candidate ) || $candidate_id === $page_id ) continue;

            $candidate_stored = function_exists( 'get_post_meta' )
                ? trim( (string) get_post_meta( $candidate_id, '_iarf_navigation_slug', true ) )
                : '';
            if ( $candidate_stored !== '' && function_exists( 'sanitize_key' )
                && $candidate_stored === sanitize_key( $candidate_stored )
                && ! in_array( strtolower( $candidate_stored ), $reserved_slugs, true ) ) {
                $other_slugs[] = strtolower( $candidate_stored );
                $other_stored_slugs[] = strtolower( $candidate_stored );
            }

            $candidate_slug = trim( (string) ( $candidate->post_name ?? '' ) );
            if ( $candidate_slug !== '' && ! in_array( strtolower( $candidate_slug ), $reserved_slugs, true ) ) {
                $other_slugs[] = strtolower( $candidate_slug );
                if ( $slug !== '' && strtolower( $candidate_slug ) === strtolower( $slug ) ) {
                    $has_post_name_collision = true;
                }
                continue;
            }

            $other_slugs[] = 'page-' . $candidate_id;
        }

        // A previously pinned route wins over later raw post_name collisions.
        // Only a malformed/reserved value or a duplicate pinned value is
        // discarded and deterministically resolved below.
        if ( $stored_slug_is_valid && ! in_array( strtolower( $stored_slug ), $other_stored_slugs, true ) ) {
            return $stored_slug;
        }

        // Hierarchical post_name values need only be unique among siblings,
        // whereas group navigation is flat. ID fallbacks keep old blank slugs,
        // native tab collisions, and cross-tree duplicates all deterministic.
        if ( $slug !== '' && ! in_array( strtolower( $slug ), $reserved_slugs, true )
            && ! $has_post_name_collision && ! in_array( strtolower( $slug ), $other_slugs, true ) ) {
            return $slug;
        }

        $fallback = 'page-' . $page_id;
        $suffix = 2;
        while ( in_array( strtolower( $fallback ), $other_slugs, true ) ) {
            $fallback = 'page-' . $page_id . '-' . $suffix;
            $suffix++;
        }
        return $fallback;
    }
}

if ( ! function_exists( 'iarf_group_page_normalize_custom_link' ) ) {
    function iarf_group_page_normalize_custom_link( $value ) {
        $value = trim( (string) $value );
        if ( $value === '' ) return '';
        if ( str_starts_with( $value, '/' ) && ! str_starts_with( $value, '//' ) ) {
            return esc_url_raw( $value );
        }

        $url = esc_url_raw( $value, [ 'http', 'https' ] );
        return in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), [ 'http', 'https' ], true )
            ? $url
            : '';
    }
}

// 1. CPT for Group Pages
add_action( 'init', function() {
    register_post_type( 'bp_group_page', [
        'public' => false,
        'show_ui' => false,
        'supports' => ['title', 'editor', 'revisions', 'page-attributes', 'author'],
        'label' => 'Group Pages'
    ]);
});

/**
 * Revisions do not copy custom post meta by default. Preserve the page
 * rendering contract so a restore cannot silently switch trust modes.
 */
add_action( '_wp_put_post_revision', function( $revision_id ) {
    $revision = get_post( $revision_id );
    if ( ! $revision || $revision->post_type !== 'revision' ) return;
    $parent = get_post( $revision->post_parent );
    if ( ! $parent || $parent->post_type !== 'bp_group_page' ) return;

    foreach ( [ '_iarf_code_mode', '_iarf_page_type', '_iarf_custom_link' ] as $key ) {
        $value = get_post_meta( $parent->ID, $key, true );
        if ( $value === '' ) delete_metadata( 'post', $revision_id, $key );
        else update_metadata( 'post', $revision_id, $key, $value );
    }
} );

add_action( 'wp_restore_post_revision', function( $post_id, $revision_id ) {
    $post = get_post( $post_id );
    if ( ! $post || $post->post_type !== 'bp_group_page' ) return;
    $revision_page_type = (string) get_metadata( 'post', $revision_id, '_iarf_page_type', true );
    $revision_page_type = in_array( $revision_page_type, [ 'standard', 'heading', 'link' ], true ) ? $revision_page_type : 'standard';
    if ( $revision_page_type === 'standard' && ( $post->post_status ?? '' ) === 'publish' ) {
        // Service restores preflight this before Core touches the post. This
        // defensive path covers direct/non-service Core calls: it cannot undo
        // Core's already-restored body, but it must never copy metadata that
        // turns a link/heading into a conflicting live canonical route.
        if ( ! class_exists( 'IARF_Group_Page_Redirects' ) ) return;
        if ( ! IARF_Group_Page_Redirects::revision_meta_restore_is_authorized( $post_id, $revision_id ) ) {
            $group_id = (int) get_post_meta( $post_id, '_bp_group_id', true );
            $group = $group_id > 0 && function_exists( 'groups_get_group' ) ? groups_get_group( [ 'group_id' => $group_id ] ) : null;
            $slug = IARF_Group_Page_Redirects::current_navigation_slug( $post, $group_id );
            if ( ! $group || is_wp_error( $slug ) ) return;
            $route_check = IARF_Group_Page_Redirects::validate_live_canonical_restore( $post, $group, $slug );
            if ( is_wp_error( $route_check ) ) {
                // Core has already restored post fields by this action. A
                // link/heading remains non-canonical when its metadata is
                // left alone. If the current page was already standard,
                // draft it so a direct Core restore cannot leave a published
                // canonical path owned by a manual redirect.
                $current_page_type = (string) get_post_meta( $post_id, '_iarf_page_type', true );
                $current_page_type = in_array( $current_page_type, [ 'standard', 'heading', 'link' ], true ) ? $current_page_type : 'standard';
                if ( $current_page_type === 'standard' && function_exists( 'wp_update_post' ) ) {
                    wp_update_post( [ 'ID' => (int) $post_id, 'post_status' => 'draft' ], true );
                }
                return;
            }
        }
    }
    foreach ( [ '_iarf_code_mode', '_iarf_page_type', '_iarf_custom_link' ] as $key ) {
        $value = get_metadata( 'post', $revision_id, $key, true );
        if ( $value === '' ) delete_post_meta( $post_id, $key );
        else update_post_meta( $post_id, $key, $value );
    }
}, 10, 2 );

// Redirects and historic aliases live in group-page-redirects.php. Keeping
// them out of this navigation registration avoids a best-effort page scan
// racing BuddyPress canonicalization or silently changing routes on reads.

// 2. Register Tabs in BuddyPress
add_action( 'bp_groups_setup_nav', function() {
    // Attempt to find current group ID safely
    $group_id = bp_get_current_group_id();
    
    // Fallback 1: BP Context if ID is missing but object exists
    if ( ! $group_id && function_exists('bp_get_current_group_slug') ) {
        $slug = bp_get_current_group_slug();
        if ( $slug ) {
            $group_id = BP_Groups_Group::get_id_from_slug( $slug );
        }
    }

    // Fallback 2: URL Parsing (Crucial for deep links where BP hasn't fully set context yet)
    if ( ! $group_id && isset($_SERVER['REQUEST_URI']) ) {
        $root_slug = function_exists('bp_get_groups_root_slug') ? bp_get_groups_root_slug() : 'groups';
        // Matches /groups/SLUG/
        if ( preg_match( '#/' . preg_quote($root_slug) . '/([^/]+)/#', $_SERVER['REQUEST_URI'], $matches ) ) {
            $possible_slug = $matches[1];
            // Ensure we don't pick up reserved words as slugs
            if ( $possible_slug && ! in_array( $possible_slug, ['create', 'members', 'invites', 'send-invites', 'admin'] ) ) {
                $group_id = BP_Groups_Group::get_id_from_slug( $possible_slug );
            }
        }
    }

    if ( ! $group_id ) return;

    // Use current group object if available, otherwise fetch it manually for URL construction
    $group = groups_get_current_group();
    if ( ! $group || $group->id !== $group_id ) {
        $group = groups_get_group( ['group_id' => $group_id] );
    }
    
    if ( ! $group ) return;
    // The tabs follow the group's access rule, as the REST navigation does.
    if ( ! iarf_viewer_can_access_group( $group ) ) return;

    $parent_url  = bp_get_group_url( $group );
    $parent_slug = $group->slug;

	$library_url = function_exists( 'iarf_get_group_library_url' ) ? iarf_get_group_library_url( (int) $group_id ) : null;
    if ( null !== $library_url ) {
        bp_core_new_subnav_item( [
            'name'            => __( 'Library', 'iarf-network' ),
            'slug'            => 'library',
            'parent_url'      => $parent_url,
            'parent_slug'     => $parent_slug,
            'screen_function' => function() use ( $library_url ) {
                wp_safe_redirect( $library_url );
                exit;
            },
            'position'        => 45,
            'user_has_access' => true,
            'item_css_id'     => 'nav-library'
        ] );
    }

    $pages = get_posts([
        'post_type'      => 'bp_group_page',
        'meta_key'       => '_bp_group_id',
        'meta_value'     => $group_id,
        'posts_per_page' => -1,
        'orderby'        => 'menu_order',
        'order'          => 'ASC',
        'suppress_filters' => true,
        'post_status'      => 'publish',
    ]);

    foreach ( $pages as $page ) {
        $slug = iarf_group_page_navigation_slug( $page, $pages );

        $page_type = get_post_meta($page->ID, '_iarf_page_type', true) ?: 'standard';
        if ($page_type !== 'standard') continue;

        bp_core_new_subnav_item( [
            'name'            => $page->post_title,
            'slug'            => $slug,
            'parent_url'      => $parent_url,
            'parent_slug'     => $parent_slug,
            'screen_function' => function() use ( $group, $slug ) {
                // The Network route owns both sanitized rendering and the
                // isolated raw-HTML sandbox. Never execute custom-page markup
                // in the legacy theme document.
                wp_safe_redirect( home_url(
                    '/network/groups/'
                    . rawurlencode( $group->slug )
                    . '/'
                    . rawurlencode( $slug )
                    . '/'
                ) );
                exit;
            },
            'position'        => 50 + $page->menu_order,
            'user_has_access' => true,
            'item_css_id'     => 'nav-' . $slug 
        ] );
    }
} );
