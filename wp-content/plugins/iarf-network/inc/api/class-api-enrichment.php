<?php
/**
 * API Enrichment Service
 * Consolidates BuddyPress REST API "prepare_value" filters to ensure feature parity
 * and provide the React frontend with all necessary metadata.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/profiles/class-profile-visibility.php';
require_once dirname( __DIR__ ) . '/services/class-member-query-privacy-service.php';
require_once __DIR__ . '/class-bp-rest-date-offsets.php';

class IARF_API_Enrichment {

    private static $instance = null;
    private array $activity_meta_cache = [];
    private array $activity_attachment_cache = [];
    private array $avatar_cache = [];
    private array $group_cache = [];
    private array $group_meta_cache = [];
    private array $meeting_card_cache = [];
    private array $post_meta_cache = [];
    private array $user_cache = [];
    private array $user_favorites_cache = [];

    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Activity
        add_filter( 'bp_rest_activity_prepare_value', [ $this, 'enrich_activity' ], 10, 3 );
        
        // Groups
        add_filter( 'bp_rest_groups_prepare_value', [ $this, 'enrich_group' ], 10, 3 );
        add_filter( 'bp_rest_group_membership_requests_prepare_value', [ $this, 'enrich_group_membership_request' ], 10, 3 );
        add_filter( 'bp_rest_group_members_prepare_value', [ $this, 'enrich_group_member' ], 10, 3 );

        // Members
        add_filter( 'bp_rest_members_prepare_value', [ $this, 'enrich_member' ], 10, 3 );

        // Notifications
        add_filter( 'bp_rest_notifications_prepare_value', [ $this, 'enrich_notification' ], 10, 3 );

        // Messages
    }

    private function user( $user_id ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) return false;

        if ( ! array_key_exists( $user_id, $this->user_cache ) ) {
            $this->user_cache[ $user_id ] = get_userdata( $user_id );
        }

        return $this->user_cache[ $user_id ];
    }

    private function user_avatar_url( $user_id, $size = 48 ) {
        $user_id = (int) $user_id;
        $size = (int) $size;
        if ( $user_id <= 0 ) return '';

        $cache_key = $user_id . ':' . $size;
        if ( ! array_key_exists( $cache_key, $this->avatar_cache ) ) {
            $this->avatar_cache[ $cache_key ] = get_avatar_url( $user_id, [ 'size' => $size ] );
        }

        return $this->avatar_cache[ $cache_key ];
    }

    private function bp_avatar_url( $item_id, $type = 'thumb', $object = 'user' ) {
        $item_id = (int) $item_id;
        if ( $item_id <= 0 ) return '';

        $cache_key = $object . ':' . $type . ':' . $item_id;
        if ( ! array_key_exists( $cache_key, $this->avatar_cache ) ) {
            if ( $object === 'group' && class_exists( 'IARF_Group_Avatar_Derivative_Service' ) ) {
                $this->avatar_cache[ $cache_key ] = IARF_Group_Avatar_Derivative_Service::get_group_avatar_url( $item_id, $type );
            } else {
                $args = [ 'item_id' => $item_id, 'type' => $type, 'html' => false ];
                if ( $object !== 'user' ) {
                    $args['object'] = $object;
                }
                $this->avatar_cache[ $cache_key ] = bp_core_fetch_avatar( $args );
            }
        }

        return $this->avatar_cache[ $cache_key ];
    }

    private function group( $group_id ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 ) return false;

        if ( ! array_key_exists( $group_id, $this->group_cache ) ) {
            $this->group_cache[ $group_id ] = groups_get_group( [ 'group_id' => $group_id ] );
        }

        return $this->group_cache[ $group_id ];
    }

    private function group_meta( $group_id, $key, $single = true ) {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 || $key === '' ) return $single ? '' : [];

        $cache_key = $group_id . ':' . $key . ':' . ( $single ? '1' : '0' );
        if ( ! array_key_exists( $cache_key, $this->group_meta_cache ) ) {
            $this->group_meta_cache[ $cache_key ] = groups_get_groupmeta( $group_id, $key, $single );
        }

        return $this->group_meta_cache[ $cache_key ];
    }

    private function activity_meta( $activity_id, $key, $single = true ) {
        $activity_id = (int) $activity_id;
        if ( $activity_id <= 0 || $key === '' ) return $single ? '' : [];

        $cache_key = $activity_id . ':' . $key . ':' . ( $single ? '1' : '0' );
        if ( ! array_key_exists( $cache_key, $this->activity_meta_cache ) ) {
            $this->activity_meta_cache[ $cache_key ] = bp_activity_get_meta( $activity_id, $key, $single );
        }

        return $this->activity_meta_cache[ $cache_key ];
    }

    private function post_meta( $post_id, $key, $single = true ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 || $key === '' ) return $single ? '' : [];

        $cache_key = $post_id . ':' . $key . ':' . ( $single ? '1' : '0' );
        if ( ! array_key_exists( $cache_key, $this->post_meta_cache ) ) {
            $this->post_meta_cache[ $cache_key ] = get_post_meta( $post_id, $key, $single );
        }

        return $this->post_meta_cache[ $cache_key ];
    }

    /**
     * Return the permalink slug assigned by WordPress for a custom group page.
     *
     * WordPress assigns post_name, but hierarchical values are only sibling
     * unique. The shared resolver makes it safe for this flat group namespace.
     * Legacy pages can have an empty post_name, so retain an ID fallback
     * without deriving a new route from the display title.
     */
    private function group_page_slug( $page, $group_pages = [] ) {
        if ( function_exists( 'iarf_group_page_navigation_slug' ) ) {
            return iarf_group_page_navigation_slug( $page, $group_pages );
        }

        $slug = trim( (string) ( $page->post_name ?? '' ) );
        return $slug !== '' ? $slug : 'page-' . (int) ( $page->ID ?? 0 );
    }

    /**
     * Revalidate stored link destinations so legacy metadata cannot turn a
     * navigation item into an unsafe URL.
     */
    private function group_page_custom_link( $post_id ) {
        $link = trim( (string) $this->post_meta( $post_id, '_iarf_custom_link', true ) );
        if ( function_exists( 'iarf_group_page_normalize_custom_link' ) ) {
            return iarf_group_page_normalize_custom_link( $link );
        }
        if ( $link === '' ) return '';
        if ( str_starts_with( $link, '/' ) && ! str_starts_with( $link, '//' ) ) {
            return esc_url_raw( $link );
        }

        $link = esc_url_raw( $link, [ 'http', 'https' ] );
        return in_array( strtolower( (string) wp_parse_url( $link, PHP_URL_SCHEME ) ), [ 'http', 'https' ], true )
            ? $link
            : '';
    }

    private function current_user_favorites( $user_id ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) return [];

        if ( ! array_key_exists( $user_id, $this->user_favorites_cache ) ) {
            $this->user_favorites_cache[ $user_id ] = array_map( 'intval', (array) bp_activity_get_user_favorites( $user_id ) );
        }

        return $this->user_favorites_cache[ $user_id ];
    }

    private function activity_attachments( $activity_id ) {
        $activity_id = (int) $activity_id;
        if ( $activity_id <= 0 || ! function_exists( 'iarf_get_activity_attachments' ) ) return [];

        if ( ! array_key_exists( $activity_id, $this->activity_attachment_cache ) ) {
            $this->activity_attachment_cache[ $activity_id ] = iarf_get_activity_attachments( $activity_id );
        }

        return $this->activity_attachment_cache[ $activity_id ];
    }

    private function meeting_activity_card( $meeting_id ) {
        $meeting_id = (int) $meeting_id;
        if ( $meeting_id <= 0 || ! function_exists( 'iarf_meetings_get_activity_card_data' ) ) return null;

        if ( ! array_key_exists( $meeting_id, $this->meeting_card_cache ) ) {
            $this->meeting_card_cache[ $meeting_id ] = iarf_meetings_get_activity_card_data( $meeting_id );
        }

        return $this->meeting_card_cache[ $meeting_id ];
    }

    /**
     * One viewer-scoped shared-post projection for BuddyPress and course feeds.
     * A share references the original; it never grants access to that original.
     */
    public function shared_activity_for_response( $activity ) {
        if ( 'activity_share' !== (string) ( $activity->type ?? '' ) ) return null;
        $original_id = (int) ( $activity->secondary_item_id ?? 0 );
        if ( $original_id <= 0 ) return null;

        $original = new BP_Activity_Activity( $original_id );
        if ( empty( $original->id ) || ! iarf_user_can_view_activity( $original, get_current_user_id() ) ) {
            return null;
        }

        $content = apply_filters( 'bp_get_activity_content_body', $original->content, $original );
        if ( function_exists( 'iarf_authorize_activity_inline_media_html' ) ) {
            $content = iarf_authorize_activity_inline_media_html( $content );
        }
        $author = $this->user( $original->user_id );
        return [
            'id' => (int) $original->id,
            'type' => $original->type,
            'component' => $original->component,
            'user_id' => (int) $original->user_id,
            'user_name' => $author ? $author->display_name : bp_core_get_user_displayname( $original->user_id ),
            'user_nicename' => $author ? (string) $author->user_nicename : '',
            'user_avatar' => [ 'thumb' => $this->bp_avatar_url( $original->user_id, 'thumb' ) ],
            'date' => IARF_BP_REST_Date_Offsets::utc_iso( $original->date_recorded ) ?? $original->date_recorded,
            'content' => [ 'rendered' => $content ],
            'iarf_attachments' => $this->activity_attachments( $original->id ),
        ];
    }

    /**
     * Enrich Activity Response
     */
    public function enrich_activity( $response, $request, $activity ) {
        $data = $response->get_data();

        if ( ! empty( $data['content']['rendered'] ) && function_exists( 'iarf_authorize_activity_inline_media_html' ) ) {
            $data['content']['rendered'] = iarf_authorize_activity_inline_media_html( $data['content']['rendered'] );
        }

        // 1. User Details
        if ( ! empty( $activity->user_id ) ) {
            $user = $this->user( $activity->user_id );
            if ( $user ) {
                $data['user_nicename'] = $user->user_nicename;
                $data['user_name']     = $user->display_name;
            }
        }

        // 2. Custom Meta
        $data['iarf_topic_title'] = $this->activity_meta( $activity->id, 'iarf_topic_title', true ) ?: null;
        
        $created_at = $this->activity_meta( $activity->id, 'iarf_created_at', true );
        $data['iarf_created_at'] = $created_at ? gmdate( 'c', strtotime( $created_at ) ) : ( IARF_BP_REST_Date_Offsets::utc_iso( $data['date_gmt'] ?? null ) ?? $data['date'] );

        $tags = $this->activity_meta( $activity->id, 'iarf_activity_tags', true );
        $data['iarf_activity_tags'] = $tags ? explode(',', $tags) : [];

        $data['iarf_theme'] = $this->activity_meta( $activity->id, 'iarf_theme_slug', true ) ?: null;

        // The Move action is offered to the same people the move route accepts.
        $data['iarf_can_move'] = IARF_Activity_Controller::may_manage_context( $activity );

        // 3. Likes & Favoriters
        $data['favorite_count'] = (int) $this->activity_meta( $activity->id, 'favorite_count', true );
        
        $user_id = get_current_user_id();
        if ( $user_id ) {
            $my_favs = $this->current_user_favorites( $user_id );
            $data['favorited'] = in_array( $activity->id, (array)$my_favs );
        }

        $favoriters = $this->activity_meta( $activity->id, 'iarf_favoriters', true );
        $preview = [];
        if ( is_array( $favoriters ) && iarf_activity_liker_identities_visible( $activity, get_current_user_id() ) ) {
            foreach( $favoriters as $uid ) {
                if ( count($preview) >= 3 ) break;
                $u = $this->user($uid);
                if ($u) {
                    $preview[] = [
                        'id' => $uid,
                        'name' => $u->display_name,
                        'avatar' => $this->user_avatar_url($uid, 48)
                    ];
                }
            }
        }
        $data['favoriters_preview'] = $preview;

        // 4. Component Contexts
        if ( $activity->component === 'groups' ) {
            $group = $this->group( $activity->item_id );
            if ( $group ) {
                $data['group_slug'] = $group->slug;
                $data['group_name'] = wp_specialchars_decode( stripslashes( (string) $group->name ), ENT_QUOTES );
            }
        }

        $poll_id = $this->activity_meta( $activity->id, 'iarf_poll_id', true );
        if ( $poll_id ) $data['iarf_poll_id'] = (int) $poll_id;

        $meeting_id = $this->activity_meta( $activity->id, 'iarf_meeting_id', true );
        if ( $meeting_id ) {
            $data['iarf_meeting_id'] = (int) $meeting_id;
            $meeting = $this->meeting_activity_card( (int) $meeting_id );
            if ( $meeting ) $data['meeting'] = $meeting;
        }

        if ( $user_id ) {
            $subscribers = $this->activity_meta( $activity->id, 'iarf_activity_subscribers', true );
            $data['is_subscribed'] = is_array($subscribers) && in_array($user_id, $subscribers);
        }

        $data['iarf_attachments'] = $this->activity_attachments( $activity->id );

        $is_notify_all = (bool) $this->activity_meta( $activity->id, '_iarf_notify_all', true );
        if ( !$is_notify_all && $activity->component === 'groups' && !empty($data['iarf_topic_title']) ) {
            $notifies = $this->group_meta($activity->item_id, 'iarf_notify_all_topics', true) ?: [];
            $is_notify_all = in_array($data['iarf_topic_title'], $notifies);
        }
        $data['is_notify_all'] = $is_notify_all;

        if ( !empty($activity->secondary_item_id) ) {
            $data['secondary_item_id'] = $activity->secondary_item_id;
        }

        if ( $activity->type === 'activity_share' ) {
            $data['shared_activity'] = $this->shared_activity_for_response( $activity );
            if ( iarf_activity_share_course_id( $activity ) ) {
                $data['title'] = iarf_activity_share_action( $activity );
                $data['action'] = $data['title'];
            }
        }

        $response->set_data( $data );
        return $response;
    }

    /**
     * Enrich Group Response
     */
    public function enrich_group( $response, $request, $group ) {
        $data = $response->get_data();
        $user_id = get_current_user_id();
        $group_id = isset( $data['id'] ) ? $data['id'] : ( isset( $group->id ) ? $group->id : 0 );
        
        $group_obj = $this->group( $group_id );
        $group_link = bp_get_group_url( $group_obj );
        // The Library and custom-page tabs, their links and the forum themes follow the group's access rule.
        $may_read_group = iarf_viewer_can_access_group( $group_obj );
        // A directory listing (paged, with neither id nor slug) carries each group's summary. Its navigation, custom pages
        // and forum themes are read when a group is opened, so the listing leaves them out.
        $is_listing = is_numeric( $request->get_param( 'per_page' ) ) && empty( $request->get_param( 'id' ) ) && empty( $request->get_param( 'slug' ) );

        // 1. Navigation Items
        $nav_items = [];
        $nav_items[] = ['name' => IARF_Group_Service::native_tab_name( 'home' ), 'slug' => 'home', 'link' => $group_link, 'position' => 10, 'is_native' => true];
        $nav_items[] = ['name' => IARF_Group_Service::native_tab_name( 'members' ), 'slug' => 'members', 'link' => $group_link . 'members/', 'position' => 20, 'is_native' => true];

        if ( defined('IARF_CAL_VERSION') && $this->group_meta($group_id, 'iarf_cal_enabled', true) ) {
            $nav_items[] = ['name' => IARF_Group_Service::native_tab_name( 'events' ), 'slug' => 'events', 'link' => $group_link . 'events/', 'position' => 30, 'is_native' => true];
        }
        if ( defined('IARF_CAL_VERSION') && $this->group_meta($group_id, 'iarf_cal_roster_enabled', true) ) {
            $nav_items[] = ['name' => IARF_Group_Service::native_tab_name( 'roster' ), 'slug' => 'roster', 'link' => $group_link . 'roster/', 'position' => 31, 'is_native' => true];
        }

        $meetings_enabled = $this->group_meta($group_id, 'iarf_meetings_enabled', true);
        if ( $meetings_enabled === '1' && function_exists( 'iarf_meetings_user_can_view_group' ) && iarf_meetings_user_can_view_group( $user_id, $group_id ) ) {
            $nav_items[] = ['name' => IARF_Group_Service::native_tab_name( 'meetings' ), 'slug' => 'meetings', 'link' => $group_link . 'meetings/', 'position' => 32, 'is_native' => true];
        }

        $docs_enabled = $this->group_meta($group_id, 'iarf_docs_enabled', true);
        $has_docs = $this->group_meta($group_id, 'iarf_gdrive_folder_id', true) || $this->group_meta($group_id, 'iarf_gdrive_folders', true);
        // Group documents live in Google Drive through the Library. A group keeps its tab while it has a folder, even if
        // the Drive authorisation has lapsed: the page then says what is missing.
        $documents_offered = $has_docs && class_exists( 'IARF_LMS_Connections' ) && IARF_LMS_Connections::library();
        if ( IARF_Group_Service::documents_switched_on( $docs_enabled ) && $documents_offered ) {
            $nav_items[] = ['name' => IARF_Group_Service::native_tab_name( 'documents' ), 'slug' => 'documents', 'link' => $group_link . 'documents/', 'position' => 35, 'is_native' => true];
        }

		$library_url = function_exists( 'iarf_get_group_library_url' ) ? iarf_get_group_library_url( (int) $group_id ) : null;
        if ( null !== $library_url && $may_read_group ) {
            $nav_items[] = ['name' => IARF_Group_Service::native_tab_name( 'library' ), 'slug' => 'library', 'link' => $library_url, 'position' => 45, 'is_native' => true];
        }

        if ( function_exists( 'iarf_polls_available' ) && iarf_polls_available() ) {
            $nav_items[] = ['name' => IARF_Group_Service::native_tab_name( 'polls' ), 'slug' => 'polls', 'link' => $group_link . 'polls/', 'position' => 40, 'is_native' => true];
        }

        if ( class_exists('Pandat69_Group_Extension') ) {
            $tasks_enabled = $this->group_meta($group_id, 'pandat69_tasks_enabled', true);
            if ( $tasks_enabled === '1' || $tasks_enabled === '' ) {
                $nav_items[] = ['name' => IARF_Group_Service::native_tab_name( 'tasks' ), 'slug' => 'tasks', 'link' => $group_link . 'tasks/', 'position' => 80, 'is_native' => true];
            }
        }

        if ( class_exists( 'Pandatask\\Integration\\BuddyPress\\GroupWorkLogsExtension' )
            && '1' === (string) $this->group_meta( $group_id, 'pandat69_work_logs_enabled', true )
            && $user_id && groups_is_user_member( $user_id, $group_id ) ) {
            $nav_items[] = ['name' => IARF_Group_Service::native_tab_name( 'work-logs' ), 'slug' => 'work-logs', 'link' => $group_link . 'work-logs/', 'position' => 81, 'is_native' => true];
        }

        // Shown only to people the group's contacts settings let in, and to
        // those the statement alone keeps out, so they can read and accept it;
        // the tab itself would otherwise tell other members the directory exists.
        $contacts_policy = $user_id && ! $is_listing && class_exists( 'IARF_Group_Contacts_Settings' ) && IARF_Group_Contacts_Settings::available( (int) $group_id )
            ? IARF_Group_Contacts_Policy::for_user( (int) $group_id, (int) $user_id )
            : null;
        if ( null !== $contacts_policy && ( $contacts_policy->can_view() || $contacts_policy->blocked_by_statement() ) ) {
            $nav_items[] = ['name' => __( 'Contacts', 'iarf-network' ), 'slug' => IARF_Group_Contacts_Settings::TAB_SLUG, 'link' => $group_link . IARF_Group_Contacts_Settings::TAB_SLUG . '/', 'position' => 82, 'is_native' => true];
        }

        // Add Notifications and Manage tabs based on user permissions. The Notifications tab keeps the slug 'email': stored tab order, custom names and old links use it.
        if ( $user_id ) {
            if ( groups_is_user_member( $user_id, $group_id ) || groups_is_user_admin( $user_id, $group_id ) || is_super_admin() ) {
                $nav_items[] = ['name' => IARF_Group_Service::native_tab_name( 'email' ), 'slug' => 'email', 'link' => $group_link . 'email/', 'position' => 85, 'is_native' => true];
            }
            if ( groups_is_user_admin( $user_id, $group_id ) || is_super_admin() ) {
                $nav_items[] = ['name' => IARF_Group_Service::native_tab_name( 'manage' ), 'slug' => 'manage', 'link' => $group_link . 'manage/', 'position' => 90, 'is_native' => true];
            }
        }

        // Custom Pages
        $pages = $may_read_group && ! $is_listing ? get_posts([
            'post_type' => 'bp_group_page', 'meta_key' => '_bp_group_id', 'meta_value' => $group_id,
            'posts_per_page' => -1, 'orderby' => 'menu_order', 'order' => 'ASC', 'suppress_filters' => true
        ]) : [];
        foreach ( $pages as $p ) {
            $p_slug = $this->group_page_slug( $p, $pages );
            $p_type = $this->post_meta($p->ID, '_iarf_page_type', true) ?: 'standard';
            $nav_items[] = [
                'id' => $p->ID, 'parent_id' => (int) $p->post_parent, 'name' => $p->post_title, 'slug' => $p_slug,
                'link' => $p_type === 'heading'
                    ? ''
                    : ( $p_type === 'link'
                        ? $this->group_page_custom_link( $p->ID )
                        : home_url( "/network/groups/{$group_obj->slug}/{$p_slug}/" ) ),
                'position' => 50 + $p->menu_order, 'is_native' => ($p_type === 'standard'), 'page_type' => $p_type
            ];
        }

        // Sorting & Overrides
        $custom_order = $this->group_meta($group_id, 'iarf_group_tab_order', true);
        $custom_names = $this->group_meta($group_id, 'iarf_group_tab_names', true);
        foreach ($nav_items as &$item) {
            if (!empty($custom_order) && is_array($custom_order)) {
                $pos = array_search($item['slug'], $custom_order);
                $item['position'] = ($pos !== false) ? $pos : $item['position'] + 1000;
            }
            // A stored name equal to a native tab's English default was saved without a choice, so it does not pin English.
            $stored_name = $custom_names[$item['slug']] ?? null;
            if (is_string($stored_name) && !empty($stored_name) && !IARF_Group_Service::is_english_tab_default($item['slug'], $stored_name)) {
                $item['name'] = $stored_name;
                $item['renamed'] = true;
            }
        }
        usort($nav_items, function($a, $b) { return $a['position'] <=> $b['position']; });
        $data['nav_items'] = $is_listing ? [] : $nav_items;

        // 2. Extra Context
        $data['iarf_settings'] = [ 'forum_themes' => $may_read_group && ! $is_listing ? ( $this->group_meta($group_id, 'iarf_forum_themes', true) ?: [] ) : [] ];

        $hierarchy = IARF_Group_Hierarchy_Service::instance()->get_hierarchy_data( $group_id, false, false, false, $user_id );
        $data['is_subgroup'] = $hierarchy['is_subgroup'];
        $data['parent_group'] = $hierarchy['parent_group'];
        $data['parent_groups'] = $hierarchy['parent_groups'];
        $data['parent_count'] = $hierarchy['parent_count'];
        $data['subgroup_count'] = $hierarchy['subgroup_count'];

        if ( ! empty( $request->get_param( 'slug' ) ) ) {
            $visible_subgroups = IARF_Group_Hierarchy_Service::instance()->get_visible_children( $group_id, $user_id );
            $data['subgroups'] = $visible_subgroups;
            $data['subgroup_count'] = count( $visible_subgroups );
        }
        
        if ( $user_id ) {
            $membership_source = IARF_Group_Hierarchy_Service::instance()->get_member_source( $group_id, $user_id );
            $data['user_status'] = [
                'is_member'  => groups_is_user_member( $user_id, $group_id ),
                'is_admin'   => groups_is_user_admin( $user_id, $group_id ),
                'is_mod'     => groups_is_user_mod( $user_id, $group_id ),
                'is_banned'  => groups_is_user_banned( $user_id, $group_id ),
                'is_pending' => groups_check_for_membership_request( $user_id, $group_id ),
                'is_invited' => groups_check_user_has_invite( $user_id, $group_id ),
                'is_inherited_member' => $membership_source['inherited_only'],
            ];
        }

        $response->set_data( $data );
        return $response;
    }

    /**
     * Enrich Member Response
     */
    public function enrich_member( $response, $request, $user ) {
        $data = $response->get_data();
        $user_id = isset($data['id']) ? $data['id'] : 0;
        if ( ! $user_id ) return $response;

        $viewer_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $data = $this->without_hidden_last_activity( $data, (int) $user_id );
        $hidden_field_ids = null;
        IARF_Member_Query_Privacy_Service::instance()->redact_member_xprofile_projection( $data, $user_id, $viewer_id, $hidden_field_ids );

        if ( function_exists('iarf_get_extended_member_data') ) {
            $data['iarf_extended'] = iarf_get_extended_member_data( $user_id, $viewer_id, $hidden_field_ids );
        }

        if ( function_exists('bp_get_user_has_avatar') && !bp_get_user_has_avatar($user_id) ) {
             $data['avatar_urls'] = [];
        }

        $response->set_data($data);
        return $response;
    }

    /**
     * Enrich Notification Response
     */
    public function enrich_notification( $response, $request, $object ) {
        $data = $response->get_data();
        $component = !empty($object->component_name) ? $object->component_name : ($object->component ?? '');
        $action    = !empty($object->component_action) ? $object->component_action : ($object->action ?? '');
        $item_id   = !empty($object->item_id) ? (int) $object->item_id : 0;
        $sec_id    = !empty($object->secondary_item_id) ? (int) $object->secondary_item_id : 0;

        // Network owns its app-specific destinations. For other events, defer
        // to the producer's BuddyPress formatter instead of duplicating it here.
        if ( empty( $data['bp_formatted']['text'] ) && function_exists( 'iarf_format_notification_for_reader' ) ) {
            $manual = iarf_format_notification_for_reader( $component, $action, $item_id, $sec_id, ! empty( $object->id ) ? (int) $object->id : 0 );
            if ( $manual ) $data['bp_formatted'] = $manual;
        }

        if ( empty( $data['bp_formatted']['text'] ) ) {
            $notification_id = ! empty( $object->id ) ? (int) $object->id : 0;
            $bp = function_exists( 'buddypress' ) ? buddypress() : null;
            $callback_component = 'xprofile' === $component ? 'profile' : $component;
            $callback = $bp->{$callback_component}->notification_callback ?? null;

            if ( is_callable( $callback ) ) {
                $formatted = call_user_func( $callback, $action, $item_id, $sec_id, 1, 'array', $notification_id );
            } else {
                $formatted = apply_filters(
                    'bp_notifications_get_notifications_for_user',
                    $action,
                    $item_id,
                    $sec_id,
                    1,
                    'array',
                    $action,
                    $component,
                    $notification_id
                );
            }

            // Unhandled filters return the action identifier unchanged. Never
            // mistake that internal identifier for a human-readable message.
            if ( is_string( $formatted ) && '' !== trim( $formatted ) && $formatted !== $action ) {
                $formatted = [ 'text' => $formatted, 'link' => '' ];
            }
            if ( is_array( $formatted ) && is_string( $formatted['text'] ?? null ) && '' !== trim( $formatted['text'] ) ) {
                $data['bp_formatted'] = [
                    'text' => $formatted['text'],
                    'link' => is_string( $formatted['link'] ?? null ) ? $formatted['link'] : '',
                ];
            }
        }

        $response->set_data( $data );
        return $response;
    }

    public function enrich_group_membership_request( $response, $request, $invite ) {
        $data = $response->get_data();
        $uid = $data['user_id'] ?? 0;
        if ( $uid ) {
            $u = $this->user( $uid );
            $data['user_name'] = $u ? $u->display_name : bp_core_get_user_displayname( $uid );
            $data['user_avatar'] = [
                'full' => $this->bp_avatar_url( $uid, 'full' ),
                'thumb' => $this->bp_avatar_url( $uid, 'thumb' )
            ];
        }
        $response->set_data($data);
        return $response;
    }

    /** Blanks a member's last activity to BuddyPress's own empty shape unless the reader may see it. */
    private function without_hidden_last_activity( array $data, int $user_id ): array {
        if ( ! isset( $data['last_activity'] ) ) return $data;
        $viewer_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        if ( ! function_exists( 'iarf_member_shows_last_activity' ) || ! iarf_member_shows_last_activity( $user_id, $viewer_id ) ) {
            $data['last_activity'] = [ 'timediff' => null, 'date' => null, 'date_gmt' => null ];
        }
        return $data;
    }

    public function enrich_group_member( $response, $request, $item ) {
        $data = $response->get_data();
        if ( ! empty( $data['id'] ) ) $data = $this->without_hidden_last_activity( $data, (int) $data['id'] );
        if ( !empty($data['id']) && function_exists('iarf_get_extended_member_data') ) {
            $data['iarf_extended'] = iarf_get_extended_member_data( $data['id'], (int) get_current_user_id() );
            $data['iarf_card'] = IARF_Member_Card_Lines::for_chapter( $data['iarf_extended']['chapter'] ?? false );
        }
        $group_id = (int) $request->get_param( 'group_id' );
        if ( ! $group_id && preg_match( '#/groups/(\d+)/members#', $request->get_route(), $matches ) ) {
            $group_id = (int) $matches[1];
        }
        if ( $group_id && ! empty( $data['id'] ) ) {
            $data['membership_source'] = IARF_Group_Hierarchy_Service::instance()->get_member_source( $group_id, (int) $data['id'] );
        }
        $response->set_data($data);
        return $response;
    }

}
