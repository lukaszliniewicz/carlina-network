<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-group-documents-access.php';
require_once __DIR__ . '/class-group-documents-change.php';

require_once dirname( __DIR__ ) . '/notifications/class-mail-locale.php';
require_once dirname( __DIR__ ) . '/lms/services/class-lms-connections.php';

/**
 * Group Service
 * Handles core business logic for group management, settings, invites, members, types, and documents.
 */
class IARF_Group_Service {

    const ROSTER_DESCRIPTION_OPTION_PREFIX = 'iarf_network_roster_description_';
    const ROSTER_DESCRIPTION_MAX_LENGTH = 20000;

    /**
     * Documents stay on unless an administrator has switched them off. A group that never
     * saved the switch has no stored value, and its folders still count.
     */
    public static function documents_switched_on( $stored ): bool {
        return (string) $stored !== '0';
    }

    /** The features a group can switch on: the label and one line about each, as the settings screen shows them. */
    public static function feature_copy() {
        return [
            'calendar' => [
                'label' => __( 'Events Calendar', 'iarf-network' ),
                'description' => __( 'Adds a calendar of the group’s events.', 'iarf-network' ),
            ],
            'roster' => [
                'label' => __( 'Planning Roster', 'iarf-network' ),
                'description' => __( 'Adds a roster for planning who takes part in the group’s events.', 'iarf-network' ),
            ],
            'tasks' => [
                'label' => __( 'Task Board', 'iarf-network' ),
                'description' => __( 'Adds a board of tasks for the group.', 'iarf-network' ),
            ],
            'allow_member_group_mentions' => [
                'label' => __( 'Allow Members to use @group mention', 'iarf-network' ),
                'description' => __( 'Lets members mention the whole group with @group in a post.', 'iarf-network' ),
            ],
            'work_logs' => [
                'label' => __( 'Shared work logs', 'iarf-network' ),
                'description' => __( 'Adds shared work logs to the group.', 'iarf-network' ),
            ],
            'library' => [
                'label' => __( 'Group Library', 'iarf-network' ),
                'description' => __( 'Adds the group’s library to its menu.', 'iarf-network' ),
            ],
            'meetings' => [
                'label' => __( 'Meetings', 'iarf-network' ),
                'description' => __( 'Adds meetings to the group.', 'iarf-network' ),
            ],
            'contacts' => [
                'label' => __( 'Contacts', 'iarf-network' ),
                'description' => __( 'Adds an address book that the group keeps together.', 'iarf-network' ),
            ],
        ];
    }

    /**
     * The English names of the native tabs. A stored name equal to one of these was saved without a choice: earlier
     * navigation saves stored every tab's name, so it must not hold English on screens in other languages.
     */
    const NATIVE_TAB_ENGLISH = [
        'home'         => 'Home',
        'members'      => 'Members',
        'events'       => 'Events',
        'roster'       => 'Roster',
        'meetings'     => 'Meetings',
        'documents'    => 'Documents',
        'library'      => 'Library',
        'polls'        => 'Polls',
        'tasks'        => 'Tasks',
        'work-logs'    => 'Work logs',
        'address-book' => 'Contacts',
        'email'        => 'Notifications',
        'manage'       => 'Manage',
    ];

    /** The name a native tab shows to the reader of this request when no administrator has renamed it. */
    public static function native_tab_name( string $slug ): ?string {
        return match ( $slug ) {
            'home' => __( 'Home', 'iarf-network' ),
            'members' => __( 'Members', 'iarf-network' ),
            'events' => __( 'Events', 'iarf-network' ),
            'roster' => __( 'Roster', 'iarf-network' ),
            'meetings' => __( 'Meetings', 'iarf-network' ),
            'documents' => __( 'Documents', 'iarf-network' ),
            'library' => __( 'Library', 'iarf-network' ),
            'polls' => __( 'Polls', 'iarf-network' ),
            'tasks' => __( 'Tasks', 'iarf-network' ),
            'work-logs' => __( 'Work logs', 'iarf-network' ),
            'address-book' => __( 'Contacts', 'iarf-network' ),
            'email' => __( 'Notifications', 'iarf-network' ),
            'manage' => __( 'Manage', 'iarf-network' ),
            default => null,
        };
    }

    /** Whether a stored name is the English default of a native tab. */
    public static function is_english_tab_default( string $slug, string $name ): bool {
        return isset( self::NATIVE_TAB_ENGLISH[ $slug ] ) && self::NATIVE_TAB_ENGLISH[ $slug ] === $name;
    }

    /** Whether a name is a native tab's default, in English or in the language of this request. */
    public static function is_default_tab_name( string $slug, string $name ): bool {
        return self::is_english_tab_default( $slug, $name ) || self::native_tab_name( $slug ) === $name;
    }

    /**
     * The scripts a page needs, in the order the app must load them. The app does not run WordPress's queue, so
     * each script brings its dependencies with it, and each script's localised data and inline scripts come
     * before the file, as WordPress prints them.
     *
     * @param object $wp_scripts The WP_Scripts registry.
     * @param array  $handles    The handles the page's content enqueued.
     * @return array<int, array{id: string, src?: string, inline?: string}>
     */
    public static function page_script_assets( $wp_scripts, array $handles ): array {
        $assets = [];
        $seen   = [];
        foreach ( $handles as $handle ) {
            self::add_page_script_assets( $wp_scripts, (string) $handle, $assets, $seen );
        }
        return $assets;
    }

    private static function add_page_script_assets( $wp_scripts, string $handle, array &$assets, array &$seen ): void {
        if ( isset( $seen[ $handle ] ) ) {
            return;
        }
        $seen[ $handle ] = true;

        $obj = $wp_scripts->registered[ $handle ] ?? null;
        if ( ! $obj ) {
            return;
        }

        foreach ( (array) ( $obj->deps ?? [] ) as $dependency ) {
            self::add_page_script_assets( $wp_scripts, (string) $dependency, $assets, $seen );
        }

        $data = $wp_scripts->get_data( $handle, 'data' );
        if ( $data ) {
            $assets[] = [ 'id' => $handle . '-inline', 'inline' => (string) $data ];
        }

        $before = $wp_scripts->get_data( $handle, 'before' );
        if ( $before ) {
            $assets[] = [ 'id' => $handle . '-inline-before', 'inline' => implode( "\n", (array) $before ) ];
        }

        // An alias handle such as jquery has no file of its own; its dependencies carry it.
        if ( ! empty( $obj->src ) ) {
            // WordPress registers its own files by a path inside the site.
            $local    = 1 === preg_match( '#^/(?!/)#', (string) $obj->src );
            $assets[] = [ 'id' => $handle, 'src' => ( $local ? (string) ( $wp_scripts->base_url ?? '' ) : '' ) . $obj->src ];
        }

        $after = $wp_scripts->get_data( $handle, 'after' );
        if ( $after ) {
            $assets[] = [ 'id' => $handle . '-inline-after', 'inline' => implode( "\n", (array) $after ) ];
        }
    }

    // --- Settings ---
    public function get_group_settings( $group_id ) {
        $group = groups_get_group(['group_id' => $group_id]);
        if (!$group) return new WP_Error('not_found', __( 'Group not found', 'iarf-network' ), ['status' => 404]);

        $copy = self::feature_copy();
        $features = [];
        if ( defined('IARF_CAL_VERSION') ) {
            $features[] = [
                'id' => 'calendar',
                'label' => $copy['calendar']['label'],
                'description' => $copy['calendar']['description'],
                'value' => (bool) groups_get_groupmeta($group->id, 'iarf_cal_enabled', true)
            ];
            $features[] = [
                'id' => 'roster',
                'label' => $copy['roster']['label'],
                'description' => $copy['roster']['description'],
                'value' => (bool) groups_get_groupmeta($group->id, 'iarf_cal_roster_enabled', true)
            ];
        }

        $task_settings = null;
        if ( class_exists('Pandat69_Group_Extension') ) {
            $tasks_val = groups_get_groupmeta($group->id, 'pandat69_tasks_enabled', true);
            $features[] = [
                'id' => 'tasks',
                'label' => $copy['tasks']['label'],
                'description' => $copy['tasks']['description'],
                'value' => ($tasks_val === '' || $tasks_val === '1')
            ];

            $preview_count = (int) groups_get_groupmeta($group->id, 'pandat69_task_activity_preview_count', true);
            if ( ! in_array( $preview_count, [ 3, 5, 8 ], true ) ) {
                $preview_count = 3;
            }
            $task_settings = [
                'feed_widget_enabled' => '0' !== (string) groups_get_groupmeta($group->id, 'pandat69_task_activity_enabled', true),
                'preview_count' => $preview_count,
            ];
        }

        $features[] = [
            'id' => 'allow_member_group_mentions',
            'label' => $copy['allow_member_group_mentions']['label'],
            'description' => $copy['allow_member_group_mentions']['description'],
            'value' => (bool) groups_get_groupmeta($group->id, 'allow_member_group_mentions', true)
        ];

        if ( class_exists( 'Pandatask\\Integration\\BuddyPress\\GroupWorkLogsExtension' ) ) {
            $features[] = [
                'id' => 'work_logs',
                'label' => $copy['work_logs']['label'],
                'description' => $copy['work_logs']['description'],
                'value' => '1' === (string) groups_get_groupmeta( $group->id, 'pandat69_work_logs_enabled', true ),
            ];
        }

        // The switch is the Library's menu entry: without the Library there is nothing for it to switch.
        if ( IARF_LMS_Connections::library() ) {
            $features[] = [
                'id' => 'library',
                'label' => $copy['library']['label'],
                'description' => $copy['library']['description'],
                'value' => (bool) groups_get_groupmeta($group->id, 'iarf_library_enabled', true)
            ];
        }

        $meetings_val = groups_get_groupmeta($group->id, 'iarf_meetings_enabled', true);
        $features[] = [
            'id' => 'meetings',
            'label' => $copy['meetings']['label'],
            'description' => $copy['meetings']['description'],
            'value' => ($meetings_val === '1')
        ];

        // Offered only where the site has made contacts available to groups, and
        // shown only to those who may know the group uses them: any member may
        // read these settings. Everything else about a group's contacts is read
        // and written through the contacts settings route, never with these.
        if ( class_exists( 'IARF_Group_Contacts_Settings' ) && IARF_Group_Contacts_Settings::site_available()
            && IARF_Group_Contacts_Policy::may_know_of_feature( (int) $group->id, get_current_user_id() ) ) {
            $features[] = [
                'id' => 'contacts',
                'label' => $copy['contacts']['label'],
                'description' => $copy['contacts']['description'],
                'value' => IARF_Group_Contacts_Settings::group_enabled( (int) $group->id ),
            ];
        }

        $folders = groups_get_groupmeta($group->id, 'iarf_gdrive_folders', true);
        if (empty($folders)) {
            $legacy_id = groups_get_groupmeta($group->id, 'iarf_gdrive_folder_id', true);
            if ($legacy_id) {
                $folders = [[ 'id' => $legacy_id, 'name' => 'Documents' ]];
            } else {
                $folders = [];
            }
        }

        $enabled_meta = groups_get_groupmeta($group->id, 'iarf_docs_enabled', true);

        return [
            'id' => $group->id,
            'name' => $group->name,
            'description' => $group->description,
            'slug' => $group->slug,
            'status' => $group->status,
            'features' => $features,
            'gdrive_folders' => $folders,
            'meeting_gdrive_parent' => [
                'id' => groups_get_groupmeta($group->id, 'iarf_meetings_gdrive_parent_id', true) ?: '',
                'name' => groups_get_groupmeta($group->id, 'iarf_meetings_gdrive_parent_name', true) ?: ''
            ],
            'meetings_intro' => wp_kses_post( (string) groups_get_groupmeta( $group->id, 'iarf_meetings_intro', true ) ),
            'docs_enabled' => $enabled_meta !== '0', // Default true
            'task_settings' => $task_settings,
            'hierarchy' => IARF_Group_Hierarchy_Service::instance()->get_hierarchy_data(
                $group->id,
                true,
                true,
                groups_is_user_admin( get_current_user_id(), $group->id ) || current_user_can( 'manage_options' ) || is_super_admin()
            ),
            'iarf_settings' => [
                'forum_themes' => groups_get_groupmeta($group->id, 'iarf_forum_themes', true) ?: []
            ]
        ];
    }

    public function update_group_settings( $group_id, $params ) {
		$library_actor_id = get_current_user_id();
        $params = is_array( $params ) ? $params : [];
        $group = groups_get_group( [ 'group_id' => $group_id ] );
        if ( ! $group || empty( $group->id ) ) {
            return new WP_Error( 'not_found', __( 'Group not found', 'iarf-network' ), [ 'status' => 404 ] );
        }

        $status = null;
        if ( array_key_exists( 'status', $params ) ) {
            $status = sanitize_key( $params['status'] );
            if ( ! in_array( $status, [ 'public', 'private', 'hidden' ], true ) ) {
                return new WP_Error( 'invalid_status', __( 'Invalid group status.', 'iarf-network' ), [ 'status' => 400 ] );
            }
        }

        // A group that holds official records keeps its boundary: only a site
        // administrator may make it public or give it a parent. Both are
        // checked before anything is saved.
        if ( class_exists( 'IARF_Group_Contacts_Official_Locks' ) ) {
            $locked = null;
            if ( null !== $status ) {
                $locked = IARF_Group_Contacts_Official_Locks::status( (int) $group_id, $status, (string) ( $group->status ?? '' ), (int) $library_actor_id );
            }
            if ( null === $locked && array_key_exists( 'parent_group_id', $params ) && (int) $params['parent_group_id'] > 0 ) {
                $locked = IARF_Group_Contacts_Official_Locks::parent( (int) $group_id, (int) $library_actor_id );
            }
            if ( null !== $locked ) return $locked;
        }

        if ( array_key_exists( 'name', $params ) || array_key_exists( 'description', $params ) ) {
            $name = array_key_exists( 'name', $params )
                ? sanitize_text_field( $params['name'] )
                : $group->name;

            if ( $name === '' ) {
                return new WP_Error( 'missing_name', __( 'Group name cannot be empty.', 'iarf-network' ), [ 'status' => 400 ] );
            }

            // groups_create_group() puts the stored description back when the new one is empty, so the group is saved here.
            $group->name = $name;
            if ( array_key_exists( 'description', $params ) ) {
                $group->description = wp_kses_post( $params['description'] );
            }
            if ( ! $group->save() ) {
                return new WP_Error( 'save_error', __( 'Could not save group details', 'iarf-network' ), [ 'status' => 500 ] );
            }
            do_action( 'groups_update_group', $group->id, $group );
            do_action( 'groups_created_group', $group->id, $group );
        }

        if ( $status !== null ) {
            $group = groups_get_group( [ 'group_id' => $group_id ] );
            $group->status = $status;
            if ( ! $group->save() ) {
                return new WP_Error( 'save_error', __( 'Could not save group status', 'iarf-network' ), [ 'status' => 500 ] );
            }
        }

        if ( array_key_exists( 'parent_group_id', $params ) ) {
            $hierarchy = IARF_Group_Hierarchy_Service::instance()->set_parent(
                $group_id,
                (int) $params['parent_group_id'],
                get_current_user_id()
            );
            if ( is_wp_error( $hierarchy ) ) return $hierarchy;
        }

        $forum_posts_moved = null;
        if ( isset($params['forum_themes']) && is_array($params['forum_themes']) ) {
            $forum_posts_moved = $this->save_forum_themes( (int) $group_id, $params['forum_themes'] );
        }

        if ( isset($params['features']) && is_array($params['features']) ) {
            $meta_map = [
                'calendar' => 'iarf_cal_enabled',
                'roster'   => 'iarf_cal_roster_enabled',
                'tasks'    => 'pandat69_tasks_enabled',
                'work_logs' => 'pandat69_work_logs_enabled',
                'allow_member_group_mentions' => 'allow_member_group_mentions',
                'library'  => 'iarf_library_enabled',
                'meetings' => 'iarf_meetings_enabled'
            ];
            if ( class_exists( 'IARF_Group_Contacts_Settings' ) && IARF_Group_Contacts_Settings::site_available() ) {
                $meta_map['contacts'] = IARF_Group_Contacts_Settings::FEATURE_META;
            }

            $task_feature_updated = false;
            foreach ( $params['features'] as $key => $f ) {
                $feature_id = is_array($f) && isset($f['id']) ? sanitize_key($f['id']) : sanitize_key($key);
                $feature_value = is_array($f) && array_key_exists('value', $f) ? $f['value'] : $f;
                if ( isset($meta_map[$feature_id]) ) {
                    $val = !empty($feature_value) ? '1' : '0';
                    groups_update_groupmeta($group_id, $meta_map[$feature_id], $val);
                    if ( 'tasks' === $feature_id ) {
                        $task_feature_updated = true;
                    }
                }
            }
            if ( $task_feature_updated && class_exists('Pandat69_Group_Extension') && ! isset($params['task_settings']) ) {
                $preview_count = (int) groups_get_groupmeta( $group_id, 'pandat69_task_activity_preview_count', true );
                if ( ! in_array( $preview_count, [ 3, 5, 8 ], true ) ) $preview_count = 3;
                do_action( 'pandatask_group_task_settings_updated', $group_id, [
                    'tasks_enabled' => '0' !== (string) groups_get_groupmeta( $group_id, 'pandat69_tasks_enabled', true ),
                    'feed_widget_enabled' => '0' !== (string) groups_get_groupmeta( $group_id, 'pandat69_task_activity_enabled', true ),
                    'preview_count' => $preview_count,
                ] );
            }
        }

        if ( isset($params['task_settings']) && is_array($params['task_settings']) && class_exists('Pandat69_Group_Extension') ) {
            $feed_widget_enabled = ! empty( $params['task_settings']['feed_widget_enabled'] );
            $preview_count = isset( $params['task_settings']['preview_count'] ) ? (int) $params['task_settings']['preview_count'] : 3;
            if ( ! in_array( $preview_count, [ 3, 5, 8 ], true ) ) {
                return new WP_Error( 'invalid_task_activity_preview_count', __( 'Task activity preview count must be 3, 5, or 8.', 'iarf-network' ), [ 'status' => 400 ] );
            }

            groups_update_groupmeta( $group_id, 'pandat69_task_activity_enabled', $feed_widget_enabled ? '1' : '0' );
            groups_update_groupmeta( $group_id, 'pandat69_task_activity_preview_count', $preview_count );
            do_action( 'pandatask_group_task_settings_updated', $group_id, [
                'tasks_enabled' => '0' !== (string) groups_get_groupmeta( $group_id, 'pandat69_tasks_enabled', true ),
                'feed_widget_enabled' => $feed_widget_enabled,
                'preview_count' => $preview_count,
            ] );
        }

        if ( array_key_exists( 'meetings_intro', $params ) ) {
            $meetings_intro = wp_kses_post( (string) $params['meetings_intro'] );
            groups_update_groupmeta( $group_id, 'iarf_meetings_intro', $meetings_intro );
            IARF_Text_Picture_Service::record( IARF_Text_Picture_Service::IN_GROUP, (int) $group_id, iarf_activity_inline_attachment_ids( $meetings_intro ), 0, 'meetings_intro' );
        }

        if ( isset($params['meeting_gdrive_parent']) && is_array($params['meeting_gdrive_parent']) ) {
            groups_update_groupmeta($group_id, 'iarf_meetings_gdrive_parent_id', sanitize_text_field($params['meeting_gdrive_parent']['id'] ?? ''));
            groups_update_groupmeta($group_id, 'iarf_meetings_gdrive_parent_name', sanitize_text_field($params['meeting_gdrive_parent']['name'] ?? ''));
        }

		if ( '1' === groups_get_groupmeta( $group_id, 'iarf_library_enabled', true ) && IARF_LMS_Connections::library() ) {
			$library = IARF_Group_Library_Enrollment::ensure( (int) $group_id, $library_actor_id );
			if ( is_wp_error( $library ) ) {
				return $library;
			}
		}

        $response = [
            'success' => true,
            'hierarchy' => IARF_Group_Hierarchy_Service::instance()->get_hierarchy_data( $group_id )
        ];
        // A save that carries the discussion themes also says what it moved, and sends the list as saved.
        if ( null !== $forum_posts_moved ) {
            $response['forum_posts_moved'] = $forum_posts_moved;
            $response['forum_themes'] = groups_get_groupmeta( $group_id, 'iarf_forum_themes', true ) ?: [];
        }
        return $response;
    }

    /**
     * Saves the discussion themes in one step. A theme keeps the slug it was given and never changes it;
     * a new theme gets a slug made from its name, or a number when the name has no Latin letters. A theme
     * dropped from the list has its posts moved to General before the list is saved, so a save that fails
     * halfway can be repeated.
     *
     * @return int Posts moved from the themes that were removed.
     */
    public function save_forum_themes( int $group_id, array $themes ): int {
        $stored = groups_get_groupmeta( $group_id, 'iarf_forum_themes', true );
        $stored_slugs = array_values( array_filter( array_map(
            static fn( $theme ) => is_array( $theme ) ? (string) ( $theme['slug'] ?? '' ) : '',
            is_array( $stored ) ? $stored : []
        ) ) );

        $clean = [];
        $taken = [];
        foreach ( $themes as $h ) {
            if ( ! is_array( $h ) ) continue;
            $label = sanitize_text_field( (string) ( $h['label'] ?? '' ) );
            if ( '' === $label ) continue;

            $given = sanitize_key( (string) ( $h['slug'] ?? '' ) );
            $keeps_slug = in_array( $given, $stored_slugs, true ) && ! in_array( $given, $taken, true );
            $slug = $keeps_slug ? $given : $this->new_theme_slug( $label, array_merge( $stored_slugs, $taken ) );

            $taken[] = $slug;
            $clean[] = [
                'slug' => $slug,
                'label' => $label,
                'color' => sanitize_hex_color( (string) ( $h['color'] ?? '' ) ),
                'description' => sanitize_text_field( (string) ( $h['description'] ?? '' ) ),
            ];
        }

        $moved = 0;
        foreach ( array_diff( $stored_slugs, $taken ) as $removed_slug ) {
            $moved += $this->clear_theme_from_posts( $group_id, $removed_slug );
        }

        groups_update_groupmeta( $group_id, 'iarf_forum_themes', $clean );
        return $moved;
    }

    /** A slug from the name's Latin letters, with a number added when it is already taken. */
    private function new_theme_slug( string $label, array $taken ): string {
        $base = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( $label ) ) ), '-' );
        if ( '' === $base ) $base = 'theme';

        $slug = $base;
        for ( $n = 2; in_array( $slug, $taken, true ); $n++ ) {
            $slug = $base . '-' . $n;
        }
        return $slug;
    }

    /** Takes a theme off the posts that were in it, so they show under General. Returns how many. */
    private function clear_theme_from_posts( int $group_id, string $slug ): int {
        global $wpdb;
        $bp = buddypress();

        $sql = $wpdb->prepare("
            SELECT a.id FROM {$bp->activity->table_name} a
            JOIN {$bp->activity->table_name_meta} m ON a.id = m.activity_id
            WHERE a.component = 'groups' AND a.item_id = %d
            AND m.meta_key = 'iarf_theme_slug' AND m.meta_value = %s
        ", $group_id, $slug);

        $ids = $wpdb->get_col($sql);

        $topics = [];
        foreach($ids as $act_id) {
            bp_activity_delete_meta($act_id, 'iarf_theme_slug');
            $topics[ (string) bp_activity_get_meta( (int) $act_id, 'iarf_topic_title', true ) ] = true;
        }
        // The list of topics keeps the theme of each one, so the topics that moved are worked out again.
        foreach ( array_keys( $topics ) as $topic ) iarf_recalculate_topic_index( (string) $topic, $group_id );

        return count($ids);
    }

    public function get_roster_metadata( $group_id, $roster_id ) {
        $roster = $this->get_group_roster_record( $group_id, $roster_id );
        if ( ! $roster ) {
            return new WP_Error( 'roster_not_found', __( 'Roster not found in this group.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        return [
            'roster_id' => (int) $roster->id,
            'group_id' => (int) $roster->group_id,
            'description' => wp_kses_post( (string) get_option( self::ROSTER_DESCRIPTION_OPTION_PREFIX . (int) $roster->id, '' ) ),
            'can_manage' => $this->roster_may_generate( (int) $roster->group_id ),
        ];
    }

    public function update_roster_metadata( $group_id, $roster_id, $description ) {
        $roster = $this->get_group_roster_record( $group_id, $roster_id );
        if ( ! $roster ) {
            return new WP_Error( 'roster_not_found', __( 'Roster not found in this group.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        $description = wp_kses_post( is_string( $description ) ? $description : '' );
        $has_visible_text = trim( wp_strip_all_tags( $description ) ) !== '';
        $has_embedded_content = preg_match( '/<(img|video|audio)\b/i', $description ) === 1;
        if ( ! $has_visible_text && ! $has_embedded_content ) $description = '';

        $description_length = function_exists( 'mb_strlen' ) ? mb_strlen( $description ) : strlen( $description );
        if ( $description_length > self::ROSTER_DESCRIPTION_MAX_LENGTH ) {
            return new WP_Error( 'roster_description_too_long', __( 'Roster descriptions are limited to 20,000 characters.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $option_name = self::ROSTER_DESCRIPTION_OPTION_PREFIX . (int) $roster->id;
        if ( $description === '' ) {
            delete_option( $option_name );
        } elseif ( get_option( $option_name, null ) === null ) {
            add_option( $option_name, $description, '', false );
        } else {
            update_option( $option_name, $description, false );
        }
        IARF_Text_Picture_Service::record( IARF_Text_Picture_Service::IN_GROUP, (int) $group_id, iarf_activity_inline_attachment_ids( $description ), 0, 'roster', (int) $roster->id );

        return [
            'roster_id' => (int) $roster->id,
            'group_id' => (int) $roster->group_id,
            'description' => $description,
            'can_manage' => $this->roster_may_generate( (int) $roster->group_id ),
        ];
    }

    /** Whether the current person may generate periods for the group's roster: the people its generate route admits. */
    private function roster_may_generate( int $group_id ): bool {
        if ( current_user_can( 'manage_options' ) ) return true;
        $user_id = get_current_user_id();
        return function_exists( 'groups_is_user_admin' ) && groups_is_user_admin( $user_id, $group_id )
            || function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $user_id, $group_id );
    }

    private function get_group_roster_record( $group_id, $roster_id ) {
        $group_id = (int) $group_id;
        $roster_id = (int) $roster_id;
        if ( $group_id <= 0 || $roster_id <= 0 ) return null;

        return class_exists( 'IARF_Events_Repository' )
            ? IARF_Events_Repository::group_roster_record( $group_id, $roster_id )
            : null;
    }

    public function get_parent_options( $group_id ) {
        return IARF_Group_Hierarchy_Service::instance()->get_parent_options( $group_id, get_current_user_id() );
    }

    public function request_parent( $group_id, $parent_id ) {
        return IARF_Group_Hierarchy_Service::instance()->request_parent( $group_id, $parent_id, get_current_user_id() );
    }

    public function approve_parent( $group_id, $parent_id ) {
        return IARF_Group_Hierarchy_Service::instance()->approve_parent( $group_id, $parent_id, get_current_user_id() );
    }

    public function remove_parent( $group_id, $parent_id ) {
        return IARF_Group_Hierarchy_Service::instance()->remove_parent( $group_id, $parent_id, get_current_user_id() );
    }

    public function admin_get_groups_drive_settings() {
        $groups = groups_get_groups(['per_page' => -1, 'populate_extras' => false, 'show_hidden' => true]);
        $results = [];
        foreach ($groups['groups'] as $group) {
            $folders = groups_get_groupmeta($group->id, 'iarf_gdrive_folders', true);
            if (empty($folders)) {
                $legacy_id = groups_get_groupmeta($group->id, 'iarf_gdrive_folder_id', true);
                if ($legacy_id) {
                    $folders = [[ 'id' => $legacy_id, 'name' => 'Documents' ]];
                } else {
                    $folders = [];
                }
            }

            $enabled_meta = groups_get_groupmeta($group->id, 'iarf_docs_enabled', true);

            $results[] = [
                'id' => $group->id,
                'name' => $group->name,
                'slug' => $group->slug,
                'status' => $group->status,
                'gdrive_folders' => $folders,
                'docs_enabled' => self::documents_switched_on( $enabled_meta ),
                'docs_open_to' => IARF_Group_Documents_Access::valid( groups_get_groupmeta( (int) $group->id, IARF_Group_Documents_Access::GROUP_META, true ) ) ?? '',
                'site_docs_open_to' => IARF_Group_Documents_Access::site_setting(),
            ];
        }
        return $results;
    }

    public function admin_update_group_drive_settings( $group_id, $params ) {
        if ( isset($params['gdrive_folders']) && is_array($params['gdrive_folders']) ) {
            $folders = array_map(function($f) {
                return [
                    'id' => sanitize_text_field($f['id']),
                    'name' => sanitize_text_field($f['name'])
                ];
            }, $params['gdrive_folders']);

            groups_update_groupmeta($group_id, 'iarf_gdrive_folders', $folders);

            $legacy_id = !empty($folders) ? $folders[0]['id'] : '';
            groups_update_groupmeta($group_id, 'iarf_gdrive_folder_id', $legacy_id);
        }

        if ( isset($params['docs_enabled']) ) {
            groups_update_groupmeta($group_id, 'iarf_docs_enabled', $params['docs_enabled'] ? '1' : '0');
        }

        return ['success' => true];
    }

    // --- Members & Invites ---
    /**
     * Invites several people in one request. Each person is answered on their own, so a refusal for one does not
     * stop the others. A person named twice is handled once, so one invitation is never sent twice.
     */
    public function invite_members( $group_id, array $user_ids, $inviter_id ): array {
        return $this->answer_each(
            $user_ids,
            fn( int $user_id ) => $this->send_invite( $group_id, $user_id, $inviter_id )
        );
    }

    /** Adds several people directly, each answered on their own, as invite_members() answers its people. */
    public function add_members_direct( $group_id, array $user_ids, $inviter_id ): array {
        return $this->answer_each(
            $user_ids,
            fn( int $user_id ) => $this->add_member_direct( $group_id, $user_id, $inviter_id )
        );
    }

    /**
     * One answer per person, in the order they were named. The answer carries the person's name and, when refused,
     * the error code, so a screen can say why without reading a sentence.
     */
    private function answer_each( array $user_ids, callable $action ): array {
        $ids = array_filter( array_map( 'intval', $user_ids ), static fn( int $user_id ): bool => $user_id > 0 );
        $results = [];
        foreach ( array_values( array_unique( $ids ) ) as $user_id ) {
            // BuddyPress would store a membership or an invitation for an account that does not exist. The name of an
            // account that is not an approved member is kept back.
            $answer = get_userdata( $user_id )
                ? $action( $user_id )
                : new WP_Error( 'user_not_found', __( 'User not found', 'iarf-network' ), [ 'status' => 404 ] );
            $refused = is_wp_error( $answer );
            $result = [
                'user_id' => $user_id,
                'name'    => iarf_user_is_approved( $user_id ) ? (string) ( bp_core_get_user_displayname( $user_id ) ?: '' ) : '',
                'ok'      => ! $refused,
            ];
            if ( $refused ) {
                $result['code'] = $answer->get_error_code();
            }
            $results[] = $result;
        }
        return [ 'results' => $results ];
    }

    public function send_invite( $group_id, $user_id, $inviter_id ) {
        if ( ! $user_id || ! $group_id ) return new WP_Error('missing_data', __( 'User ID and Group ID required', 'iarf-network' ), ['status' => 400]);

        try {
            $group = groups_get_group( ['group_id' => $group_id] );
            if ( ! $group || empty( $group->id ) ) {
                 return new WP_Error( 'group_not_found', __( 'Group not found', 'iarf-network' ), [ 'status' => 404 ] );
            }

            if ( groups_is_user_member( $user_id, $group_id ) ) {
                return new WP_Error('already_member', __( 'User is already a member', 'iarf-network' ), ['status' => 400]);
            }

            if ( groups_check_for_membership_request( $user_id, $group_id ) ) {
                 return new WP_Error('pending_request', __( 'User has already requested to join. Please approve their request.', 'iarf-network' ), ['status' => 400]);
            }

            if ( groups_check_user_has_invite( $user_id, $group_id ) ) {
                 return new WP_Error('already_invited', __( 'User is already invited.', 'iarf-network' ), ['status' => 400]);
            }

            // Only the group's admins and site administrators invite to a group
            // that holds official records; BuddyPress would refuse the same
            // invitation without saying why.
            if ( class_exists( 'IARF_Group_Contacts_Official_Locks' ) ) {
                $locked = IARF_Group_Contacts_Official_Locks::invitation( (int) $group_id, (int) $inviter_id );
                if ( null !== $locked ) return $locked;
            }

            if ( function_exists( 'groups_invite_user' ) ) {
                $result = groups_invite_user( array(
                    'user_id'    => $user_id,
                    'group_id'   => $group_id,
                    'inviter_id' => $inviter_id,
                    'send_invite'=> true
                ) );

                if ( $result ) {
                    return ['success' => true];
                } else {
                    return new WP_Error('invite_failed', __( 'Group invite failed. Check permissions.', 'iarf-network' ), ['status' => 500]);
                }
            }

            return new WP_Error('legacy_error', __( 'BuddyPress version not supported.', 'iarf-network' ), ['status' => 500]);

        } catch ( Exception $e ) {
            error_log( 'iarf-network: Group Invite Error: ' . $e->getMessage() );
            return new WP_Error( 'server_error', __( 'Critical error creating invite.', 'iarf-network' ), [ 'status' => 500 ] );
        } catch ( Throwable $e ) {
            error_log( 'iarf-network: Group Invite Fatal: ' . $e->getMessage() );
            return new WP_Error( 'server_error', __( 'Critical error creating invite.', 'iarf-network' ), [ 'status' => 500 ] );
        }
    }

    public function accept_invite( $group_id, $user_id ) {
        if ( groups_accept_invite( $user_id, $group_id ) ) {
            return ['success' => true];
        }
        return new WP_Error('failed', __( 'Could not accept invite', 'iarf-network' ), ['status' => 500]);
    }

    public function reject_invite( $group_id, $user_id ) {
        if ( groups_uninvite_user( $user_id, $group_id ) ) {
            return ['success' => true];
        }
        return new WP_Error('failed', __( 'Could not reject invite', 'iarf-network' ), ['status' => 500]);
    }

    public function remove_member( $group_id, $user_id ) {
        return IARF_Group_Hierarchy_Service::instance()->remove_direct_member( $group_id, $user_id );
    }

    public function promote_member( $group_id, $user_id, $role ) {
        if ( ! in_array( $role, ['admin', 'mod', 'member'] ) ) {
            return new WP_Error('invalid_role', __( 'Invalid role', 'iarf-network' ), ['status' => 400]);
        }

        if ( groups_is_user_creator( $user_id, $group_id ) && $role !== 'admin' ) {
             return new WP_Error('cannot_demote_creator', __( 'Cannot demote the group creator.', 'iarf-network' ), ['status' => 403]);
        }

        // Only a confirmed member has a role. Saving one for anyone else would create a row and,
        // for a promotion, a grant that makes them a member later.
        if ( ! groups_is_user_member( $user_id, $group_id ) ) {
            return new WP_Error('not_a_member', __( 'Only a member can be given a role.', 'iarf-network' ), ['status' => 400]);
        }

        // BuddyPress trusts its page-routing admin flag unless the acting admin is passed,
        // and that flag is never set in a REST request (group removal passes it the same way).
        $actor_id = get_current_user_id();
        $hierarchy = IARF_Group_Hierarchy_Service::instance();

        $changed = $hierarchy->change_role( function() use ( $group_id, $user_id, $role, $actor_id ) {
            return 'member' === $role
                ? groups_demote_member( $user_id, $group_id, $actor_id )
                : groups_promote_member( $user_id, $group_id, $role, $actor_id );
        } );
        if ( ! $changed ) {
            return new WP_Error('promote_failed', __( 'Could not change member role.', 'iarf-network' ), ['status' => 500]);
        }

        if ( 'member' === $role ) {
            $hierarchy->release_promotion( $group_id, $user_id );
        } else {
            $hierarchy->grant_promotion( $group_id, $user_id );
        }
        return ['success' => true, 'role' => $role];
    }

    public function add_member_direct( $group_id, $user_id, $inviter_id ) {
        if ( ! $user_id || ! $group_id ) return new WP_Error('missing_data', __( 'User ID and Group ID required', 'iarf-network' ), ['status' => 400]);

        if ( groups_is_user_member( $user_id, $group_id ) ) {
            $hierarchy = IARF_Group_Hierarchy_Service::instance();
            if ( $hierarchy->has_inherited_grant( $group_id, $user_id ) && ! $hierarchy->has_direct_grant( $group_id, $user_id ) ) {
                $hierarchy->add_direct_grant( $group_id, $user_id );
                return [ 'success' => true, 'made_direct' => true ];
            }
            return new WP_Error('already_member', __( 'User is already a member', 'iarf-network' ), ['status' => 400]);
        }

        if ( groups_join_group( $group_id, $user_id ) ) {
            $group = groups_get_group( ['group_id' => $group_id] );

            if (
                bp_is_active( 'notifications' )
                && iarf_notification_channel_is_enabled( $user_id, 'in_app', $group_id, 'transactional' )
            ) {
                bp_notifications_add_notification( array(
                    'user_id'           => $user_id,
                    'item_id'           => $group_id,
                    'secondary_item_id' => $inviter_id,
                    'component_name'    => 'groups',
                    'component_action'  => 'member_added_by_admin',
                    'date_notified'     => bp_core_current_time(),
                    'is_new'            => 1,
                ) );
            }

            $user = get_userdata( $user_id );
            $group_link = bp_get_group_url( $group );
            $inviter_name = bp_core_get_user_displayname( $inviter_id );
            $email_brand = $this->email_brand();

            if ( $user && iarf_notification_channel_is_enabled( $user_id, 'email', $group_id, 'transactional' ) ) {
                if ( ! function_exists( 'iarf_send_notification_email' ) || ! class_exists( 'IARF_Email_Delivery_Service' ) || ! class_exists( 'IARF_Outbound_Email' ) ) {
                    // Membership has already been granted. Surface the missing
                    // notification boundary explicitly without undoing the
                    // membership write.
                    error_log( 'iarf-network: group member notification skipped: email kernel is unavailable.' );
                } else {
                    // Written inside the send, under the added member's
                    // stored locale (TR-52b1).
                    IARF_Mail_Locale::in_locale( (int) $user_id, static function() use ( $user, $group, $inviter_name, $group_link, $email_brand ) {
                        /* translators: %s: group name, as written by members. */
                        $subject = sprintf( __( 'You have been added to the group "%s"', 'iarf-network' ), $group->name );
                        /* translators: 1: inviter display name, 2: group name, as written by members. */
                        $message_html = '<p>' . sprintf( __( 'Hi %s,', 'iarf-network' ), esc_html( $user->display_name ) ) . '</p><p>'
                            . sprintf( __( '<strong>%1$s</strong> has added you to the group <strong>%2$s</strong>.', 'iarf-network' ), esc_html( $inviter_name ), esc_html( $group->name ) ) . '</p>';
                        iarf_send_notification_email( [
                            'stream' => 'activity',
                            'to' => $user->user_email,
                            'subject' => $subject,
                            'display_title' => __( 'Added to a group', 'iarf-network' ),
                            'header_label' => __( 'Group', 'iarf-network' ),
                            /* translators: 1: inviter display name, 2: group name, as written by members. */
                            'preheader' => sprintf( __( '%1$s added you to %2$s.', 'iarf-network' ), $inviter_name, $group->name ),
                            'author_name' => $inviter_name,
                            'content' => $message_html,
                            'link' => $group_link,
                            'button_text' => __( 'View Group', 'iarf-network' ),
                            'target_user' => $user,
                            'show_author_header' => false,
                            'footer_link' => $email_brand['preference_center_url'],
                            /* translators: %s: organisation name. */
                            'footer_note' => sprintf( __( 'You received this email because you were added to a %s group.', 'iarf-network' ), $email_brand['organisation_name'] ),
                        ] );
                    } );
                }
            }

            // Preserve the historical mutation response. Submission failure
            // must not make an already-completed membership write look as if
            // it failed, and a policy skip must not be labelled as "sent".
            return [ 'success' => true ];
        }

        return new WP_Error('add_failed', __( 'Could not add member.', 'iarf-network' ), ['status' => 500]);
    }

    /**
     * Resolve display-only email brand data without coupling this service to
     * the optional admin/settings layer.
     */
    private function email_brand() {
        $brand = [];
        if ( class_exists( 'IARF_Email_Brand' ) && method_exists( 'IARF_Email_Brand', 'effective' ) ) {
            try {
                $resolved = IARF_Email_Brand::effective();
                if ( is_array( $resolved ) ) $brand = $resolved;
            } catch ( Throwable $error ) {
                // A misconfigured optional branding layer must not block a
                // transactional membership notification.
            }
        }

        $organisation = trim( (string) ( $brand['organisation_name'] ?? '' ) );
        if ( '' === $organisation && function_exists( 'get_bloginfo' ) ) $organisation = trim( (string) get_bloginfo( 'name' ) );
        if ( '' === $organisation ) $organisation = 'Network';

        $preference = trim( (string) ( $brand['preference_center_url'] ?? '' ) );
        if ( '' === $preference && function_exists( 'home_url' ) ) $preference = rtrim( (string) home_url(), '/' ) . '/network/members/me/settings/notifications';

        return [
            'organisation_name' => $organisation,
            'legal_name' => trim( (string) ( $brand['legal_name'] ?? $organisation ) ),
            'logo_url' => trim( (string) ( $brand['logo_url'] ?? '' ) ),
            'support_email' => trim( (string) ( $brand['support_email'] ?? '' ) ),
            'preference_center_url' => $preference,
        ];
    }

    // --- Pages ---
    public function get_pages( $group_id, $management_context = false ) {
        $group_id = (int) $group_id;
        $can_manage = $this->can_manage_group_pages( $group_id );
        $management_context = (bool) $management_context && $can_manage;
        $pages = get_posts([
            'post_type' => 'bp_group_page',
            'meta_key' => '_bp_group_id',
            'meta_value' => $group_id,
            'posts_per_page' => -1,
            'post_status' => $management_context ? [ 'publish', 'draft', 'pending', 'private', 'trash' ] : 'publish',
            'orderby' => [ 'menu_order' => 'ASC', 'ID' => 'ASC' ],
            'suppress_filters' => true,
        ]);

        return array_map(function($p) use ( $can_manage, $pages ) {
            global $post, $wp_scripts, $wp_styles;
            
            $previous_post = $post;
            $post = $p;
            setup_postdata($p);

            $scripts_before = $wp_scripts->queue ?? [];
            $styles_before  = $wp_styles->queue ?? [];

            $code_mode = get_post_meta($p->ID, '_iarf_code_mode', true) === '1';
            
            if ( $code_mode ) {
                $rendered = '';
            } else {
                $rendered = wp_kses_post( apply_filters('the_content', $p->post_content) );
            }

            $scripts_after = $wp_scripts->queue ?? [];
            $styles_after  = $wp_styles->queue ?? [];

            $new_scripts = array_diff($scripts_after, $scripts_before);
            $new_styles  = array_diff($styles_after, $styles_before);

            $assets = ['css' => [], 'js' => []];

            foreach( $code_mode ? [] : $new_styles as $handle ) {
                $obj = $wp_styles->registered[$handle] ?? null;
                if( $obj && isset($obj->src) ) {
                    $assets['css'][] = [
                        'id' => $handle,
                        'src' => $obj->src, 
                    ];
                }
            }

            $assets['js'] = $code_mode ? [] : self::page_script_assets( $wp_scripts, $new_scripts );

            $slug = $this->group_page_slug( $p, $pages );
            $page_type = get_post_meta( $p->ID, '_iarf_page_type', true ) ?: 'standard';
            $post = $previous_post;
            if ($post) setup_postdata($post); else wp_reset_postdata();

            return [
                'id'          => $p->ID,
                'parent_id'   => (int) $p->post_parent,
                'slug'        => $slug,
                'navigation_slug' => $slug,
                'title'       => $p->post_title,
                'rendered'    => $rendered,
                'sandbox_document' => $code_mode ? $this->sandbox_document( $p->post_content ) : '',
                'sandbox_policy' => $code_mode ? $this->sandbox_policy() : null,
                'render_mode' => $code_mode ? 'sandboxed_html' : 'sanitized_html',
                'raw_content' => $can_manage ? $p->post_content : '',
                'code_mode'   => $code_mode,
                'can_manage'  => $can_manage,
                'can_edit_code' => $can_manage,
                'page_type'   => $page_type,
                'custom_link' => $page_type === 'link'
                    ? $this->normalize_custom_link( get_post_meta( $p->ID, '_iarf_custom_link', true ) )
                    : '',
                'status'      => $p->post_status,
                'is_deleted'  => $p->post_status === 'trash',
                'expected_revision' => $this->page_revision( $p ),
                'modified_at' => get_post_modified_time( DATE_ATOM, true, $p ),
                'assets'      => $assets,
            ];
        }, $pages);
    }

    public function preview_page( $params, $can_use_code ) {
        $params = is_array( $params ) ? $params : [];
        $page_type = $this->normalize_page_type( $params['page_type'] ?? 'standard' );
        $code_mode = ! empty( $params['code_mode'] );
        if ( $code_mode && ! $can_use_code ) {
            return new WP_Error( 'group_page_code_forbidden', __( 'Only group administrators can preview custom code pages.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $content = (string) ( $params['content'] ?? '' );
        return [
            'title' => sanitize_text_field( $params['title'] ?? 'Preview' ),
            'page_type' => $page_type,
            'render_mode' => $code_mode ? 'sandboxed_html' : 'sanitized_html',
            'rendered' => $page_type === 'standard' && ! $code_mode
                ? wp_kses_post( apply_filters( 'the_content', wp_kses_post( $content ) ) )
                : '',
            'sandbox_document' => $page_type === 'standard' && $code_mode ? $this->sandbox_document( $content ) : '',
            'sandbox_policy' => $code_mode ? $this->sandbox_policy() : null,
        ];
    }

    private function can_manage_group_pages( $group_id ) {
        $user_id = get_current_user_id();
        return $user_id > 0 && (
            groups_is_user_admin( $user_id, (int) $group_id )
            || current_user_can( 'manage_options' )
            || is_super_admin( $user_id )
        );
    }

    private function normalize_page_type( $page_type ) {
        $page_type = sanitize_key( (string) $page_type );
        return in_array( $page_type, [ 'standard', 'heading', 'link' ], true ) ? $page_type : 'standard';
    }

    private function normalize_page_status( $status ) {
        $status = sanitize_key( (string) $status );
        return in_array( $status, [ 'publish', 'draft' ], true ) ? $status : 'publish';
    }

    private function normalize_custom_link( $value ) {
        if ( function_exists( 'iarf_group_page_normalize_custom_link' ) ) {
            return iarf_group_page_normalize_custom_link( $value );
        }

        $value = trim( (string) $value );
        if ( $value === '' ) return '';
        if ( str_starts_with( $value, '/' ) && ! str_starts_with( $value, '//' ) ) return esc_url_raw( $value );
        $url = esc_url_raw( $value, [ 'http', 'https' ] );
        return in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), [ 'http', 'https' ], true ) ? $url : '';
    }

    /**
     * WordPress owns custom-page post_name values, but hierarchical values are
     * only sibling-unique. The shared resolver scopes them to a safe flat
     * group route namespace without reconstructing mutable display titles.
     */
    private function group_page_slug( $page, $group_pages = [] ) {
        if ( function_exists( 'iarf_group_page_navigation_slug' ) ) {
            return iarf_group_page_navigation_slug( $page, $group_pages );
        }

        $slug = trim( (string) ( $page->post_name ?? '' ) );
        return $slug !== '' ? $slug : 'page-' . (int) ( $page->ID ?? 0 );
    }

    private function group_pages_for_navigation( $group_id ) {
        return get_posts( [
            'post_type'        => 'bp_group_page',
            // `any` excludes trash in WP_Query. Deleted pages retain their
            // recoverable routes, so include trash explicitly to prevent a
            // newly created page from claiming a route needed on restore.
            'post_status'      => [ 'publish', 'future', 'draft', 'pending', 'private', 'trash' ],
            'meta_key'         => '_bp_group_id',
            'meta_value'       => (int) $group_id,
            'posts_per_page'   => -1,
            'suppress_filters' => true,
        ] );
    }

    private function pin_group_page_navigation_slugs( $group_id ) {
        $group_pages = $this->group_pages_for_navigation( $group_id );
        foreach ( $group_pages as $page ) {
            $this->ensure_group_page_navigation_slug( $page, $group_pages );
        }
        return $group_pages;
    }

    /**
     * A hierarchical post_name can change when its parent changes. Pin the
     * resolved flat navigation slug on the first managed write so subsequent
     * title or hierarchy updates cannot move a published route.
     */
    private function ensure_group_page_navigation_slug( $page, $group_pages = [] ) {
        if ( ! $page || empty( $page->ID ) ) return '';
        $stored_slug = trim( (string) get_post_meta( $page->ID, '_iarf_navigation_slug', true ) );
        $resolved_slug = $this->group_page_slug( $page, $group_pages );
        if ( $stored_slug === $resolved_slug ) return $stored_slug;

        update_post_meta( $page->ID, '_iarf_navigation_slug', $resolved_slug );
        return $resolved_slug;
    }

    private function page_revision( $page ) {
        $page = is_object( $page ) ? $page : get_post( (int) $page );
        if ( ! $page ) return '';
        return hash( 'sha256', implode( "\n", [
            (string) ( $page->post_title ?? '' ),
            (string) ( $page->post_content ?? '' ),
            (string) ( $page->post_parent ?? 0 ),
            (string) ( $page->post_status ?? '' ),
            (string) get_post_meta( $page->ID, '_iarf_code_mode', true ),
            (string) get_post_meta( $page->ID, '_iarf_page_type', true ),
            (string) get_post_meta( $page->ID, '_iarf_custom_link', true ),
            (string) get_post_meta( $page->ID, '_iarf_navigation_slug', true ),
            (string) ( $page->post_modified_gmt ?? '' ),
        ] ) );
    }

    private function validate_expected_page_revision( $page, $expected_revision ) {
        $current_revision = $this->page_revision( $page );
        $expected_revision = (string) $expected_revision;
        if ( $expected_revision !== '' && hash_equals( $current_revision, $expected_revision ) ) {
            return true;
        }
        return new WP_Error(
            'group_page_edit_conflict',
            __( 'This page changed after it was opened. Reload the latest version before continuing.', 'iarf-network' ),
            [ 'status' => 409, 'expected_revision' => $current_revision ]
        );
    }

    private function sandbox_policy() {
        return [
            'scripts'    => 'allowed in an isolated, opaque-origin frame',
            'network'    => 'HTTPS resources and requests only',
            'navigation' => 'links open in a new tab',
            'forms'      => 'blocked',
            'same_origin'=> false,
        ];
    }

    private function sandbox_document( $content ) {
        $content = (string) $content;
        // Site and group administrators may author HTML, CSS, and JavaScript,
        // but the result never receives the Network app's origin or cookies.
        // Strip document-level policy primitives so the server-owned CSP and
        // base URL remain authoritative.
        $content = preg_replace( '#<(?:meta|base)\b[^>]*?/?>#is', '', $content );
        $content = preg_replace( '#<(?:object|embed|frameset)\b[^>]*>.*?</(?:object|embed|frameset)>#is', '', $content );
        $content = preg_replace( '#<(?:object|embed|frameset)\b[^>]*?/?>#is', '', $content );

        $base_url = trailingslashit( home_url( '/' ) );
        $csp = "default-src 'none'; script-src 'unsafe-inline' https:; connect-src https:; frame-src https:; child-src https:; worker-src blob:; object-src 'none'; form-action 'none'; base-uri https:; img-src https: data: blob:; media-src https: data: blob:; font-src https: data:; style-src 'unsafe-inline' https:";
        $bridge = <<<'HTML'
<script>
(() => {
  // Only the embedding parent can supply appearance; no origin access is granted.
  window.addEventListener('message', (event) => {
    const data = event.data;
    if (event.source !== window.parent || data?.type !== 'iarf-group-page-appearance' || data.version !== 1) return;
    if (data.mode !== 'light' && data.mode !== 'dark') return;
    const root = document.documentElement;
    const names = ['canvas', 'surface', 'sunken', 'elevated', 'text', 'muted', 'border', 'link', 'link-hover', 'selection', 'action', 'on-action', 'focus'];
    names.forEach((name) => {
      const color = data.colors?.[name];
      if (typeof color === 'string' && color.length < 100 && CSS.supports('color', color)) {
        root.style.setProperty('--iarf-appearance-' + name, color);
      }
    });
    root.dataset.iarfMode = data.mode;
    root.style.colorScheme = data.mode;
    window.dispatchEvent(new CustomEvent('iarf-appearance-change', { detail: { mode: data.mode } }));
  });
  window.parent.postMessage({ type: 'iarf-group-page-ready' }, '*');
  const prepareLink = (link) => {
    const href = link.getAttribute('href') || '';
    const nextTarget = href.startsWith('#') ? '_self' : '_blank';
    if (link.getAttribute('target') !== nextTarget) {
      link.setAttribute('target', nextTarget);
    }
    if (!href.startsWith('#')) {
      const rel = new Set((link.getAttribute('rel') || '').split(/\s+/).filter(Boolean));
      rel.add('noopener');
      rel.add('noreferrer');
      const nextRel = Array.from(rel).join(' ');
      if (link.getAttribute('rel') !== nextRel) {
        link.setAttribute('rel', nextRel);
      }
    }
  };
  const prepareLinks = (root = document) => {
    if (root?.nodeType === 1 && root.matches('a[href]')) {
      prepareLink(root);
    }
    root?.querySelectorAll?.('a[href]').forEach(prepareLink);
  };
  const reportHeight = () => {
    const height = Math.max(
      document.documentElement.scrollHeight,
      document.body ? document.body.scrollHeight : 0
    );
    window.parent.postMessage({ type: 'iarf-group-page-height', height }, '*');
  };
  let heightFrame = 0;
  const queueHeightReport = () => {
    if (heightFrame) {
      return;
    }
    heightFrame = window.requestAnimationFrame(() => {
      heightFrame = 0;
      reportHeight();
    });
  };
  const ready = () => {
    prepareLinks();
    reportHeight();
    new MutationObserver((records) => {
      records.forEach((record) => {
        if (record.type === 'attributes') {
          prepareLink(record.target);
          return;
        }
        record.addedNodes.forEach((node) => prepareLinks(node));
      });
      queueHeightReport();
    }).observe(document.documentElement, {
      childList: true,
      subtree: true,
      attributes: true,
      attributeFilter: ['href'],
    });
    if ('ResizeObserver' in window) {
      new ResizeObserver(queueHeightReport).observe(document.documentElement);
    }
    window.addEventListener('load', queueHeightReport);
  };
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', ready, { once: true });
  } else {
    ready();
  }
})();
</script>
HTML;
        return '<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="'
            . esc_attr( $csp )
            . '"><meta name="referrer" content="no-referrer"><base href="'
            . esc_url( $base_url )
            . '" target="_blank"><style>:root{color-scheme:light;--wp--preset--font-family--primary:system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;--wp--preset--color--primary:#246fbd;--wp--preset--color--primary-dark:#1a5494;--wp--preset--color--primary-light:#4a8ad6;--wp--preset--color--primary-subtle:#e8f2ff;--wp--preset--color--foreground:#343a40;--wp--preset--color--text-muted:#6c757d;--wp--preset--color--white:#fff;--wp--preset--color--border:#dee2e6;--iarf-color-primary:var(--wp--preset--color--primary);--iarf-color-primary-dark:var(--wp--preset--color--primary-dark);--iarf-color-primary-light:var(--wp--preset--color--primary-light);--iarf-color-primary-subtle:var(--wp--preset--color--primary-subtle);--iarf-color-text:var(--wp--preset--color--foreground);--iarf-color-muted:var(--wp--preset--color--text-muted);--iarf-color-surface:var(--wp--preset--color--white);--iarf-color-border:var(--wp--preset--color--border);--border-radius-base:.75rem}*{box-sizing:border-box}html{color-scheme:light}:root{--wp--preset--color--primary:var(--iarf-appearance-link,#246fbd);--wp--preset--color--foreground:var(--iarf-appearance-text,#343a40);--wp--preset--color--text-muted:var(--iarf-appearance-muted,#6c757d);--wp--preset--color--white:var(--iarf-appearance-surface,#fff);--wp--preset--color--border:var(--iarf-appearance-border,#dee2e6);--wp--preset--color--primary-subtle:var(--iarf-appearance-selection,#e8f2ff)}body{margin:0;padding:1rem;background:var(--iarf-appearance-surface,#fff);color:var(--wp--preset--color--foreground);font-family:var(--wp--preset--font-family--primary);overflow-wrap:anywhere}a{color:var(--wp--preset--color--primary)}img,video,svg{max-width:100%;height:auto}</style></head><body>'
            . $content
            . $bridge
            . '</body></html>';
    }

    private function get_owned_group_page( $page_id, $group_id = 0 ) {
        $page_id = (int) $page_id;
        $page = $page_id > 0 ? get_post( $page_id ) : null;

        if ( ! $page || $page->post_type !== 'bp_group_page' ) {
            return new WP_Error( 'group_page_not_found', __( 'Group page not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        if ( $group_id > 0 && (int) get_post_meta( $page_id, '_bp_group_id', true ) !== (int) $group_id ) {
            return new WP_Error(
                'invalid_group_page_hierarchy',
                __( 'Every page and parent must belong to this group.', 'iarf-network' ),
                [ 'status' => 400 ]
            );
        }

        return $page;
    }

    private function get_group_page_parent_map( $group_id ) {
        $pages = get_posts( [
            'post_type'        => 'bp_group_page',
            'post_status'      => 'any',
            'meta_key'         => '_bp_group_id',
            'meta_value'       => (int) $group_id,
            'posts_per_page'   => -1,
            'suppress_filters' => true,
        ] );
        $parents = [];

        foreach ( $pages as $page ) {
            $parents[ (int) $page->ID ] = (int) $page->post_parent;
        }

        return $parents;
    }

    private function validate_page_parent( $group_id, $parent_id, $page_id = 0 ) {
        $group_id = (int) $group_id;
        $parent_id = (int) $parent_id;
        $page_id = (int) $page_id;

        if ( $parent_id === 0 ) return true;
        if ( $parent_id === $page_id ) {
            return new WP_Error( 'invalid_group_page_hierarchy', __( 'A page cannot be its own parent.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $parent = $this->get_owned_group_page( $parent_id, $group_id );
        if ( is_wp_error( $parent ) ) return $parent;
        if ( $page_id === 0 ) return true;

        $parent_map = $this->get_group_page_parent_map( $group_id );
        $parent_map[ $page_id ] = $parent_id;
        $visited = [];
        $cursor = $page_id;

        while ( $cursor > 0 ) {
            if ( isset( $visited[ $cursor ] ) ) {
                return new WP_Error( 'invalid_group_page_hierarchy', __( 'The requested page hierarchy contains a cycle.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            $visited[ $cursor ] = true;
            $cursor = isset( $parent_map[ $cursor ] ) ? (int) $parent_map[ $cursor ] : 0;
        }

        return true;
    }

    private function validate_page_items( $group_id, $items ) {
        if ( ! is_array( $items ) || count( $items ) > 500 ) {
            return new WP_Error( 'invalid_group_page_reorder', __( 'Invalid page order payload.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $group_id = (int) $group_id;
        $parent_map = $this->get_group_page_parent_map( $group_id );
        $normalized = [];
        $seen = [];

        foreach ( $items as $item ) {
            if ( ! is_array( $item ) || ! isset( $item['id'], $item['parent_id'], $item['menu_order'] ) ) {
                return new WP_Error( 'invalid_group_page_reorder', __( 'Invalid page order payload.', 'iarf-network' ), [ 'status' => 400 ] );
            }

            $page_id = (int) $item['id'];
            $parent_id = (int) $item['parent_id'];
            $menu_order = (int) $item['menu_order'];

            if ( $page_id <= 0 || $parent_id < 0 || $menu_order < 0 || $menu_order > 10000 || isset( $seen[ $page_id ] ) ) {
                return new WP_Error( 'invalid_group_page_reorder', __( 'Invalid page order payload.', 'iarf-network' ), [ 'status' => 400 ] );
            }

            $page = $this->get_owned_group_page( $page_id, $group_id );
            if ( is_wp_error( $page ) ) return $page;
            if ( $parent_id > 0 ) {
                $parent = $this->get_owned_group_page( $parent_id, $group_id );
                if ( is_wp_error( $parent ) ) return $parent;
            }

            $seen[ $page_id ] = true;
            $parent_map[ $page_id ] = $parent_id;
            $normalized[] = [
                'id'          => $page_id,
                'parent_id'   => $parent_id,
                'menu_order'  => $menu_order,
                'old_parent'  => (int) $page->post_parent,
                'old_order'   => (int) $page->menu_order,
            ];
        }

        foreach ( array_keys( $parent_map ) as $page_id ) {
            $visited = [];
            $cursor = (int) $page_id;

            while ( $cursor > 0 ) {
                if ( isset( $visited[ $cursor ] ) ) {
                    return new WP_Error( 'invalid_group_page_hierarchy', __( 'The requested page hierarchy contains a cycle.', 'iarf-network' ), [ 'status' => 400 ] );
                }
                if ( ! array_key_exists( $cursor, $parent_map ) ) {
                    return new WP_Error(
                        'invalid_group_page_hierarchy',
                        __( 'Every page and parent must belong to this group.', 'iarf-network' ),
                        [ 'status' => 400 ]
                    );
                }
                $visited[ $cursor ] = true;
                $cursor = (int) $parent_map[ $cursor ];
            }
        }

        return $normalized;
    }

    public function create_page( $group_id, $params, $can_use_code ) {
        $group_id = (int) $group_id;
        $params = is_array( $params ) ? $params : [];
        $title = sanitize_text_field( $params['title'] ?? '' );
        $parent_id = isset( $params['parent_id'] ) ? (int) $params['parent_id'] : 0;

        if ( $group_id <= 0 || $title === '' ) {
            return new WP_Error( 'invalid_group_page', __( 'A group and page title are required.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $parent_validation = $this->validate_page_parent( $group_id, $parent_id );
        if ( is_wp_error( $parent_validation ) ) return $parent_validation;

        $code_mode = $can_use_code && ! empty( $params['code_mode'] );
        $page_type = $this->normalize_page_type( $params['page_type'] ?? 'standard' );
        $custom_link = $this->normalize_custom_link( $params['custom_link'] ?? '' );
        if ( $page_type === 'link' && $custom_link === '' ) {
            return new WP_Error( 'invalid_group_page_link', __( 'A valid HTTPS or site-relative link is required.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        $navigation_slug = array_key_exists( 'navigation_slug', $params )
            ? IARF_Group_Page_Redirects::normalize_navigation_slug( $params['navigation_slug'] )
            : '';
        if ( is_wp_error( $navigation_slug ) ) return $navigation_slug;
        if ( $navigation_slug !== '' && $page_type !== 'standard' ) {
            return new WP_Error( 'invalid_navigation_slug', __( 'Only standard pages can own a navigation permalink.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        if ( $navigation_slug !== '' ) {
            $navigation_validation = IARF_Group_Page_Redirects::validate_canonical_navigation_slug( $group_id, 0, $navigation_slug );
            if ( is_wp_error( $navigation_validation ) ) return $navigation_validation;
        }
        // Existing routes win over a new hierarchical post_name collision.
        $this->pin_group_page_navigation_slugs( $group_id );
        $raw_content = (string) ( $params['content'] ?? '' );
        $content = $page_type === 'standard'
            ? ( $code_mode ? $raw_content : wp_kses_post( $raw_content ) )
            : '';

        $kses_removed = $code_mode && remove_filter( 'content_save_pre', 'wp_filter_post_kses' );
        try {
            $id = wp_insert_post( [
                'post_type'    => 'bp_group_page',
                'post_title'   => $title,
                'post_content' => $content,
                'post_status'  => $this->normalize_page_status( $params['status'] ?? 'publish' ),
                'post_parent'  => $parent_id,
                'post_author'  => get_current_user_id(),
            ], true );
        } finally {
            if ( $kses_removed ) add_filter( 'content_save_pre', 'wp_filter_post_kses' );
        }
        if ( is_wp_error( $id ) ) return $id;

        update_post_meta( $id, '_bp_group_id', $group_id );
        $created = get_post( $id );
        if ( $navigation_slug !== '' ) {
            $group = groups_get_group( [ 'group_id' => $group_id ] );
            $navigation_claim = IARF_Group_Page_Redirects::claim_initial_page_navigation_slug( $created, $group, $navigation_slug );
            if ( is_wp_error( $navigation_claim ) ) {
                // This can occur only if another editor claimed the route in
                // the small interval after validation. Do not leave an
                // invisible half-created page behind.
                wp_delete_post( $id, true );
                return $navigation_claim;
            }
        } else {
            $this->ensure_group_page_navigation_slug( $created, $this->group_pages_for_navigation( $group_id ) );
        }
        if ( $code_mode ) update_post_meta( $id, '_iarf_code_mode', '1' );
        update_post_meta( $id, '_iarf_page_type', $page_type );
        update_post_meta( $id, '_iarf_custom_link', $custom_link );

        // A draft can coexist with a repair alias, but it may not become a
        // live canonical route that conflicts with one. Explicit slugs are
        // claimed above; this also protects generated/pinned page routes.
        if ( $page_type === 'standard' && ( $created->post_status ?? '' ) === 'publish'
            && class_exists( 'IARF_Group_Page_Redirects' ) && IARF_Group_Page_Redirects::schema_ready() ) {
            $route_validation = IARF_Group_Page_Redirects::validate_canonical_navigation_slug(
                $group_id,
                $id,
                $this->group_page_slug( get_post( $id ), $this->group_pages_for_navigation( $group_id ) )
            );
            if ( is_wp_error( $route_validation ) ) {
                wp_delete_post( $id, true );
                return $route_validation;
            }
        }

        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'group_page_created', [
                'actor_id' => get_current_user_id(),
                'group_id' => $group_id,
                'page_id'  => $id,
                'result'   => 'success',
            ] );
        }

        return [
            'success' => true,
            'id' => $id,
            'status' => $created->post_status,
            'slug' => $this->group_page_slug( get_post( $id ), $this->group_pages_for_navigation( $group_id ) ),
            'navigation_slug' => $this->group_page_slug( get_post( $id ), $this->group_pages_for_navigation( $group_id ) ),
            'expected_revision' => $this->page_revision( $created ),
        ];
    }

    public function update_page( $page_id, $params, $can_use_code ) {
        $page_id = (int) $page_id;
        $params = is_array( $params ) ? $params : [];
        $page = $this->get_owned_group_page( $page_id );
        if ( is_wp_error( $page ) ) return $page;
        if ( ( $page->post_status ?? '' ) === 'trash' ) {
            return new WP_Error( 'group_page_deleted', __( 'Restore this page before editing it.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        $group_id = (int) get_post_meta( $page_id, '_bp_group_id', true );
        if ( $group_id <= 0 ) {
            return new WP_Error( 'invalid_group_page_hierarchy', __( 'The page is not assigned to a group.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        $parent_id = isset( $params['parent_id'] ) ? (int) $params['parent_id'] : 0;
        $parent_validation = $this->validate_page_parent( $group_id, $parent_id, $page_id );
        if ( is_wp_error( $parent_validation ) ) return $parent_validation;

        $title = sanitize_text_field( $params['title'] ?? $page->post_title );
        if ( $title === '' ) {
            return new WP_Error( 'invalid_group_page', __( 'A page title is required.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $expected_revision = (string) ( $params['expected_revision'] ?? '' );
        $revision_validation = $this->validate_expected_page_revision( $page, $expected_revision );
        if ( is_wp_error( $revision_validation ) ) return $revision_validation;

        $was_code_mode = get_post_meta( $page_id, '_iarf_code_mode', true ) === '1';
        $page_type = $this->normalize_page_type( $params['page_type'] ?? get_post_meta( $page_id, '_iarf_page_type', true ) ?: 'standard' );
        $custom_link = $this->normalize_custom_link( $params['custom_link'] ?? get_post_meta( $page_id, '_iarf_custom_link', true ) );
        if ( $was_code_mode && ! $can_use_code ) {
            $page_type = $this->normalize_page_type( get_post_meta( $page_id, '_iarf_page_type', true ) ?: 'standard' );
            $custom_link = $this->normalize_custom_link( get_post_meta( $page_id, '_iarf_custom_link', true ) );
        }
        if ( $page_type === 'link' && $custom_link === '' ) {
            return new WP_Error( 'invalid_group_page_link', __( 'A valid HTTPS or site-relative link is required.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        $current_pages = $this->group_pages_for_navigation( $group_id );
        $current_navigation_slug = $this->group_page_slug( $page, $current_pages );
        $next_status = $this->normalize_page_status( $params['status'] ?? $page->post_status );
        $requested_navigation_slug = null;
        if ( array_key_exists( 'navigation_slug', $params ) ) {
            $requested_navigation_slug = IARF_Group_Page_Redirects::normalize_navigation_slug( $params['navigation_slug'] );
            if ( is_wp_error( $requested_navigation_slug ) ) return $requested_navigation_slug;
            // An empty optional field means "preserve the current route".
            if ( $requested_navigation_slug !== '' && $page_type !== 'standard' ) {
                return new WP_Error( 'invalid_navigation_slug', __( 'Only standard pages can own a navigation permalink.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            if ( $requested_navigation_slug !== '' && $requested_navigation_slug !== $current_navigation_slug ) {
                $navigation_validation = IARF_Group_Page_Redirects::validate_canonical_navigation_slug( $group_id, $page_id, $requested_navigation_slug );
                if ( is_wp_error( $navigation_validation ) ) return $navigation_validation;
            }
        }
        if ( $page_type === 'standard' && $next_status === 'publish'
            && ( $requested_navigation_slug === null || $requested_navigation_slug === '' || $requested_navigation_slug === $current_navigation_slug )
            && class_exists( 'IARF_Group_Page_Redirects' ) && IARF_Group_Page_Redirects::schema_ready() ) {
            $route_validation = IARF_Group_Page_Redirects::validate_canonical_navigation_slug( $group_id, $page_id, $current_navigation_slug );
            if ( is_wp_error( $route_validation ) ) return $route_validation;
        }
        $update = [
            'ID'          => $page_id,
            'post_title'  => $title,
            'post_parent' => $parent_id,
            'post_status' => $next_status,
        ];

        $persist_page = function() use ( $page_id, $was_code_mode, $can_use_code, $params, $page_type, &$update, $custom_link ) {
            wp_save_post_revision( $page_id );

            if ( ! $was_code_mode || $can_use_code ) {
                $code_mode = $can_use_code && ! empty( $params['code_mode'] );
                $raw_content = (string) ( $params['content'] ?? '' );
                $update['post_content'] = $page_type === 'standard'
                    ? ( $code_mode ? $raw_content : wp_kses_post( $raw_content ) )
                    : '';
                $kses_removed = $code_mode && remove_filter( 'content_save_pre', 'wp_filter_post_kses' );
                try {
                    $updated = wp_update_post( $update, true );
                } finally {
                    if ( $kses_removed ) add_filter( 'content_save_pre', 'wp_filter_post_kses' );
                }
                if ( is_wp_error( $updated ) ) return $updated;

                if ( $code_mode ) {
                    update_post_meta( $page_id, '_iarf_code_mode', '1' );
                } else {
                    delete_post_meta( $page_id, '_iarf_code_mode' );
                }
            } else {
                $updated = wp_update_post( $update, true );
                if ( is_wp_error( $updated ) ) return $updated;
            }

            update_post_meta( $page_id, '_iarf_page_type', $page_type );
            update_post_meta( $page_id, '_iarf_custom_link', $custom_link );
            return true;
        };

        if ( $requested_navigation_slug !== null && $requested_navigation_slug !== '' && $requested_navigation_slug !== $current_navigation_slug ) {
            $group = groups_get_group( [ 'group_id' => $group_id ] );
            $slug_change = IARF_Group_Page_Redirects::mutate_page_with_navigation_slug(
                $page,
                $group,
                $current_navigation_slug,
                $requested_navigation_slug,
                $persist_page
            );
            if ( is_wp_error( $slug_change ) ) return $slug_change;
        } elseif ( $page_type === 'standard' && $next_status === 'publish'
            && class_exists( 'IARF_Group_Page_Redirects' ) && IARF_Group_Page_Redirects::schema_ready() ) {
            // A draft/heading can become a live canonical page without its
            // slug changing. Use the same lock boundary so a concurrent
            // legacy/manual source claim cannot win between validation and
            // publication.
            $group = groups_get_group( [ 'group_id' => $group_id ] );
            $persisted = IARF_Group_Page_Redirects::mutate_page_with_navigation_slug(
                $page,
                $group,
                $current_navigation_slug,
                $current_navigation_slug,
                $persist_page
            );
            if ( is_wp_error( $persisted ) ) return $persisted;
        } else {
            $persisted = $persist_page();
            if ( is_wp_error( $persisted ) ) return $persisted;
        }

        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'group_page_updated', [
                'actor_id' => get_current_user_id(),
                'group_id' => $group_id,
                'page_id'  => $page_id,
                'result'   => 'success',
            ] );
        }

        $updated_page = get_post( $page_id );
        $group_pages = $this->group_pages_for_navigation( $group_id );
        return [
            'success' => true,
            'id' => $page_id,
            'title' => $updated_page->post_title,
            'slug' => $this->group_page_slug( $updated_page, $group_pages ),
            'navigation_slug' => $this->group_page_slug( $updated_page, $group_pages ),
            'status' => $updated_page->post_status,
            'expected_revision' => $this->page_revision( $updated_page ),
        ];
    }

    public function delete_page( $page_id, $expected_revision = '' ) {
        $page_id = (int) $page_id;
        $page = $this->get_owned_group_page( $page_id );
        if ( is_wp_error( $page ) ) return $page;

        $group_id = (int) get_post_meta( $page_id, '_bp_group_id', true );
        if ( $page->post_status === 'trash' ) {
            return [ 'success' => true, 'status' => 'trash' ];
        }
        $revision_validation = $this->validate_expected_page_revision( $page, $expected_revision );
        if ( is_wp_error( $revision_validation ) ) return $revision_validation;
        $this->pin_group_page_navigation_slugs( $group_id );
        if ( ! wp_trash_post( $page_id ) ) {
            return new WP_Error( 'group_page_delete_failed', __( 'The group page could not be deleted.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'group_page_deleted', [
                'actor_id' => get_current_user_id(),
                'group_id' => $group_id,
                'page_id'  => $page_id,
                'result'   => 'success',
            ] );
        }

        return [ 'success' => true, 'status' => 'trash', 'recoverable' => true ];
    }

    public function restore_page( $page_id, $expected_revision = '' ) {
        $page = $this->get_owned_group_page( (int) $page_id );
        if ( is_wp_error( $page ) ) return $page;
        if ( $page->post_status !== 'trash' ) {
            return new WP_Error( 'group_page_not_deleted', __( 'This group page is not in the trash.', 'iarf-network' ), [ 'status' => 409 ] );
        }
        $revision_validation = $this->validate_expected_page_revision( $page, $expected_revision );
        if ( is_wp_error( $revision_validation ) ) return $revision_validation;
        $group_id = (int) get_post_meta( $page->ID, '_bp_group_id', true );
        $group_pages = $this->group_pages_for_navigation( $group_id );
        $page_type = $this->normalize_page_type( get_post_meta( $page->ID, '_iarf_page_type', true ) ?: 'standard' );
        $restore = function() use ( $page, $group_pages ) {
            $this->ensure_group_page_navigation_slug( $page, $group_pages );
            if ( ! wp_untrash_post( $page->ID ) ) {
                return new WP_Error( 'group_page_restore_failed', __( 'The group page could not be restored.', 'iarf-network' ), [ 'status' => 500 ] );
            }
            return true;
        };
        if ( $page_type === 'standard' && class_exists( 'IARF_Group_Page_Redirects' ) ) {
            $group = groups_get_group( [ 'group_id' => $group_id ] );
            $slug = $this->group_page_slug( $page, $group_pages );
            $restored = IARF_Group_Page_Redirects::mutate_page_with_navigation_slug( $page, $group, $slug, $slug, $restore );
            if ( is_wp_error( $restored ) ) return $restored;
        } else {
            $restored = $restore();
            if ( is_wp_error( $restored ) ) return $restored;
        }
        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'group_page_restored', [
                'actor_id' => get_current_user_id(),
                'group_id' => (int) get_post_meta( $page->ID, '_bp_group_id', true ),
                'page_id'  => $page->ID,
                'result'   => 'success',
            ] );
        }
        $restored = get_post( $page->ID );
        return [
            'success' => true,
            'status' => $restored->post_status,
            'expected_revision' => $this->page_revision( $restored ),
        ];
    }

    public function get_page_revisions( $page_id ) {
        $page = $this->get_owned_group_page( (int) $page_id );
        if ( is_wp_error( $page ) ) return $page;
        $revisions = wp_get_post_revisions( $page->ID, [
            'posts_per_page' => 20,
            'orderby' => 'ID',
            'order' => 'DESC',
        ] );
        return [
            'current_revision' => $this->page_revision( $page ),
            'revisions' => array_values( array_map( static function( $revision ) {
                return [
                    'id' => (int) $revision->ID,
                    'author_id' => (int) $revision->post_author,
                    'author_name' => get_the_author_meta( 'display_name', (int) $revision->post_author ),
                    'created_at' => mysql2date( DATE_ATOM, $revision->post_date_gmt . ' GMT', false ),
                    'title' => (string) $revision->post_title,
                ];
            }, $revisions ) ),
        ];
    }

    public function restore_page_revision( $page_id, $revision_id, $expected_revision = '' ) {
        $page = $this->get_owned_group_page( (int) $page_id );
        if ( is_wp_error( $page ) ) return $page;
        // Core accepts the post/revision identifier by reference. Passing a
        // cast expression is fatal on supported PHP 8.x runtimes.
        $revision_id = (int) $revision_id;
        $revision = wp_get_post_revision( $revision_id );
        if ( ! $revision || (int) $revision->post_parent !== (int) $page->ID ) {
            return new WP_Error( 'group_page_revision_not_found', __( 'That page revision was not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }
        $revision_validation = $this->validate_expected_page_revision( $page, $expected_revision );
        if ( is_wp_error( $revision_validation ) ) return $revision_validation;
        $group_id = (int) get_post_meta( $page->ID, '_bp_group_id', true );
        $group_pages = $this->group_pages_for_navigation( $group_id );
        $revision_page_type = $this->normalize_page_type( get_metadata( 'post', $revision->ID, '_iarf_page_type', true ) ?: 'standard' );
        $restore = function() use ( $page, $revision, $group_pages ) {
            $this->ensure_group_page_navigation_slug( $page, $group_pages );
            wp_save_post_revision( $page->ID );
            if ( class_exists( 'IARF_Group_Page_Redirects' ) ) {
                IARF_Group_Page_Redirects::authorize_revision_meta_restore( $page->ID, $revision->ID );
            }
            try {
                $restored = wp_restore_post_revision( $revision->ID );
            } finally {
                if ( class_exists( 'IARF_Group_Page_Redirects' ) ) {
                    IARF_Group_Page_Redirects::revoke_revision_meta_restore( $page->ID, $revision->ID );
                }
            }
            if ( ! $restored ) {
                return new WP_Error( 'group_page_revision_restore_failed', __( 'The page revision could not be restored.', 'iarf-network' ), [ 'status' => 500 ] );
            }
            return true;
        };
        // Core revision restore publishes the restored post state, including
        // when the current page was a nonstandard/draft route placeholder.
        // Any standard revision therefore needs the canonical-route gate.
        if ( $revision_page_type === 'standard' ) {
            if ( ! class_exists( 'IARF_Group_Page_Redirects' ) ) {
                return new WP_Error( 'group_page_redirect_guard_unavailable', __( 'The revision cannot be restored until redirect route protection is available.', 'iarf-network' ), [ 'status' => 503 ] );
            }
            $group = groups_get_group( [ 'group_id' => $group_id ] );
            $slug = $this->group_page_slug( $page, $group_pages );
            $restored = IARF_Group_Page_Redirects::mutate_page_with_navigation_slug( $page, $group, $slug, $slug, $restore );
            if ( is_wp_error( $restored ) ) return $restored;
        } else {
            $restored = $restore();
            if ( is_wp_error( $restored ) ) return $restored;
        }
        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'group_page_revision_restored', [
                'actor_id' => get_current_user_id(),
                'group_id' => (int) get_post_meta( $page->ID, '_bp_group_id', true ),
                'page_id' => $page->ID,
                'revision_id' => $revision->ID,
                'result' => 'success',
            ] );
        }
        $page = get_post( $page->ID );
        return [ 'success' => true, 'expected_revision' => $this->page_revision( $page ) ];
    }

    public function reorder_pages( $group_id, $items ) {
        $normalized = $this->validate_page_items( (int) $group_id, $items );
        if ( is_wp_error( $normalized ) ) return $normalized;

        $this->pin_group_page_navigation_slugs( $group_id );

        $applied = [];
        foreach ( $normalized as $item ) {
            $result = wp_update_post( [
                'ID'          => $item['id'],
                'menu_order'  => $item['menu_order'],
                'post_parent' => $item['parent_id'],
            ], true );

            if ( is_wp_error( $result ) ) {
                foreach ( array_reverse( $applied ) as $previous ) {
                    wp_update_post( [
                        'ID'          => $previous['id'],
                        'menu_order'  => $previous['old_order'],
                        'post_parent' => $previous['old_parent'],
                    ] );
                }
                return $result;
            }
            $applied[] = $item;
        }

        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'group_page_hierarchy_changed', [
                'actor_id'  => get_current_user_id(),
                'group_id'  => (int) $group_id,
                'item_count'=> count( $normalized ),
                'result'    => 'success',
            ] );
        }

        return [ 'success' => true ];
    }

    // --- Documents ---
    /**
     * The Drive item a docs action acts on. A shortcut resolves to its target, and
     * the target is what is checked. Used where the target is listed, shared or
     * written into. A refusal is the same for an object outside the group and one
     * that does not exist.
     */
    private function docs_authorize_object( IARF_GDrive_Service $service, $group_id, $file_id, $allow_root = true ) {
        if ( empty( $service->group_root_ids( (int) $group_id ) ) ) {
            return new WP_Error( 'no_root', __( 'Group folder not configured', 'iarf-network' ), [ 'status' => 404 ] );
        }
        $resolved = $service->resolve_group_object( $file_id, (int) $group_id, $allow_root );
        if ( is_string( $resolved ) ) return $resolved;
        if ( is_wp_error( $resolved ) && in_array( $resolved->get_error_code(), [ 'gdrive_config', 'gdrive_unavailable' ], true ) ) return $resolved;
        return $this->docs_outside_group();
    }

    /**
     * The item named, not its target. Used where the action changes the shortcut
     * itself (delete, rename, move), so a shortcut is judged by where it lies.
     */
    private function docs_authorize_item( IARF_GDrive_Service $service, $group_id, $file_id ) {
        $roots = $service->group_root_ids( (int) $group_id );
        if ( empty( $roots ) ) {
            return new WP_Error( 'no_root', __( 'Group folder not configured', 'iarf-network' ), [ 'status' => 404 ] );
        }
        $contained = $service->object_is_within_roots( $file_id, $roots, false );
        if ( is_wp_error( $contained ) && in_array( $contained->get_error_code(), [ 'gdrive_config', 'gdrive_unavailable' ], true ) ) return $contained;
        return true === $contained ? $file_id : $this->docs_outside_group();
    }

    private function docs_outside_group() {
        return new WP_Error(
            'docs_object_outside_group',
            __( 'The requested Drive object is not contained in this group.', 'iarf-network' ),
            [ 'status' => 403 ]
        );
    }

    public function docs_list_files( $group_id, $folder_id ) {
        $service = new IARF_GDrive_Service();
        $current_meta = null;

        if ( ! $folder_id ) {
            $folders = $service->get_group_folders( $group_id );
            if ( empty( $folders ) ) {
                return new WP_Error( 'no_root', __( 'Group folder not configured', 'iarf-network' ), ['status' => 404] );
            }
            if ( count( $folders ) === 1 ) {
                $folder_id = $folders[0]['id'];
                $current_meta = ['id' => $folder_id, 'name' => $folders[0]['name']];
            } else {
                $data = [];
                foreach( $folders as $f ) {
                    $data[] = [
                        'id' => $f['id'],
                        'name' => $f['name'],
                        'mimeType' => 'application/vnd.google-apps.folder',
                        'type' => 'folder'
                    ];
                }
                return $this->docs_decorate_listing( [
                    'files' => $data,
                    'current' => ['id' => null, 'name' => __( 'Home', 'iarf-network' )]
                ], $service, $group_id, null );
            }
        }

        $authorized = $this->docs_authorize_object( $service, $group_id, $folder_id, true );
        if ( is_wp_error( $authorized ) ) return $authorized;
        $folder_id = $authorized;

        $cache_key = 'iarf_gdrive_list_v3_' . $folder_id;
        $cached = get_transient($cache_key);
        if ( $cached !== false ) return $this->docs_decorate_listing( $cached, $service, $group_id, $folder_id );

        $files = $service->list_files( $folder_id );
        if ( is_wp_error( $files ) ) return $files;

        $ancestry = [];
        if ( ! $current_meta ) {
            $meta_res = $service->get_file_metadata( $folder_id );
            if ( ! is_wp_error( $meta_res ) ) {
                $current_meta = ['id' => $meta_res->id, 'name' => $meta_res->name];
                $roots = $service->get_group_folders( $group_id );
                $root_ids = array_column($roots, 'id');
                $ancestry = $service->get_file_ancestry( $folder_id, $root_ids );
            } else {
                $current_meta = ['id' => $folder_id, 'name' => __( 'Folder', 'iarf-network' )];
            }
        }

        $data = [];
        foreach($files as $file) {
            $data[] = [
                'id' => $file->id,
                'name' => $file->name,
                'mimeType' => $file->mimeType,
                'thumbnailLink' => $file->thumbnailLink,
                'webViewLink' => $file->webViewLink,
                'iconLink' => $file->iconLink,
                'modifiedTime' => $file->modifiedTime,
                'type' => ($file->mimeType === 'application/vnd.google-apps.folder') ? 'folder' : 'file',
                'uploader' => IARF_Group_Documents_Change::uploader_of( $file->getAppProperties() )
            ];
        }
        
        $response = [
            'files' => $data,
            'current' => $current_meta,
            'ancestry' => $ancestry
        ];

        set_transient($cache_key, $response, 15 * MINUTE_IN_SECONDS);
        return $this->docs_decorate_listing( $response, $service, $group_id, $folder_id );
    }

    public function docs_create_folder( $group_id, $parent_id, $name ) {
        $service = new IARF_GDrive_Service();
        if ( ! $parent_id ) {
            $folders = $service->get_group_folders( $group_id );
            if ( count($folders) > 1 ) {
                return new WP_Error('virtual_root', __( 'Cannot create folders at the top level. Please navigate into a specific drive folder.', 'iarf-network' ), ['status' => 400]);
            }
            if ( !empty($folders) ) $parent_id = $folders[0]['id'];
        }

        if ( !$parent_id ) return new WP_Error('no_root', __( 'Root folder not configured', 'iarf-network' ), ['status' => 400]);

        $authorized = $this->docs_authorize_object( $service, $group_id, $parent_id, true );
        if ( is_wp_error( $authorized ) ) return $authorized;
        $parent_id = $authorized;

        $folder = $service->create_folder( $name, $parent_id );
        if ( is_wp_error( $folder ) ) return $folder;

        delete_transient('iarf_gdrive_list_v3_' . $parent_id);

        return [
            'id' => $folder->id, 
            'name' => $folder->name, 
            'type' => 'folder'
        ];
    }

    public function docs_create_google_file( $group_id, $parent_id, $name, $type ) {
        $service = new IARF_GDrive_Service();
        if ( ! $parent_id ) {
            $folders = $service->get_group_folders( $group_id );
            if ( count($folders) > 1 ) {
                return new WP_Error('virtual_root', __( 'Cannot create files at the top level.', 'iarf-network' ), ['status' => 400]);
            }
            if ( !empty($folders) ) $parent_id = $folders[0]['id'];
        }

        if ( !$parent_id ) return new WP_Error('no_root', __( 'Root folder not configured', 'iarf-network' ), ['status' => 400]);

        $authorized = $this->docs_authorize_object( $service, $group_id, $parent_id, true );
        if ( is_wp_error( $authorized ) ) return $authorized;
        $parent_id = $authorized;

        $mimeType = 'application/vnd.google-apps.document';
        if ($type === 'sheet') {
            $mimeType = 'application/vnd.google-apps.spreadsheet';
        }

        $file = $service->create_google_file( $name, $mimeType, $parent_id, IARF_Group_Documents_Access::for_group( (int) $group_id ), get_current_user_id() );
        if ( is_wp_error( $file ) ) return $file;

        delete_transient('iarf_gdrive_list_v3_' . $parent_id);

        return [
            'id' => $file->id, 
            'name' => $file->name, 
            'webViewLink' => $file->webViewLink,
            'iconLink' => $file->iconLink,
            'type' => 'file'
        ];
    }

    public function docs_upload_file( $group_id, $parent_id, $files ) {
        if ( empty($files) ) return new WP_Error('no_file', __( 'No file provided', 'iarf-network' ), ['status' => 400]);

        $service = new IARF_GDrive_Service();
        if ( ! $parent_id ) {
            $folders = $service->get_group_folders( $group_id );
            if ( count($folders) > 1 ) {
                return new WP_Error('virtual_root', __( 'Cannot upload files at the top level. Please navigate into a specific drive folder.', 'iarf-network' ), ['status' => 400]);
            }
            if ( !empty($folders) ) $parent_id = $folders[0]['id'];
        }

        if ( !$parent_id ) return new WP_Error('no_root', __( 'Root folder not configured', 'iarf-network' ), ['status' => 400]);

        $authorized = $this->docs_authorize_object( $service, $group_id, $parent_id, true );
        if ( is_wp_error( $authorized ) ) return $authorized;
        $parent_id = $authorized;

        $open_to = IARF_Group_Documents_Access::for_group( (int) $group_id );
        $uploaded = [];
        $failed = [];
        foreach($files as $file) {
            $name = is_array( $file ) ? (string) ( $file['name'] ?? '' ) : '';
            $transfer_error = is_array( $file ) ? (int) ( $file['error'] ?? UPLOAD_ERR_OK ) : UPLOAD_ERR_NO_FILE;
            if ( UPLOAD_ERR_OK !== $transfer_error ) {
                $failed[] = [ 'name' => $name, 'code' => $this->upload_transfer_code( $transfer_error ) ];
                continue;
            }
            $res = $service->upload_file( $file, $parent_id, $open_to, get_current_user_id() );
            if ( is_wp_error($res) ) {
                $failed[] = [ 'name' => $name, 'code' => $res->get_error_code() ];
                continue;
            }
            $uploaded[] = [
                'id' => $res->id,
                'name' => $res->name,
                'webViewLink' => $res->webViewLink,
                'thumbnailLink' => $res->thumbnailLink,
                'type' => 'file'
            ];
        }

        delete_transient('iarf_gdrive_list_v3_' . $parent_id);
        // Each file is answered on its own: what was stored, and what was not with the reason as a code.
        return [ 'uploaded' => $uploaded, 'failed' => $failed ];
    }

    /** The reason the transfer of a file failed, as a code the screen reads. */
    private function upload_transfer_code( int $error ): string {
        if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) return 'upload_too_large';
        if ( UPLOAD_ERR_PARTIAL === $error ) return 'upload_incomplete';
        if ( UPLOAD_ERR_NO_FILE === $error ) return 'upload_missing';
        return 'upload_failed';
    }

    public function docs_delete_file( $group_id, $file_id ) {
        $service = new IARF_GDrive_Service();
        $authorized = $this->docs_authorize_item( $service, $group_id, $file_id );
        if ( is_wp_error( $authorized ) ) return $authorized;
        $refusal = $this->docs_change_refusal( $service, (int) $group_id, $authorized );
        if ( is_wp_error( $refusal ) ) return $refusal;

        $res = $service->delete_file( $file_id );
        if ( is_wp_error( $res ) ) return $res;

        $parents = $res->getParents();
        if (is_array($parents)) {
            foreach ($parents as $pid) {
                delete_transient('iarf_gdrive_list_v3_' . $pid);
            }
        }

        return ['success' => true];
    }

    public function docs_rename_file( $group_id, $file_id, $name ) {
        $service = new IARF_GDrive_Service();
        $authorized = $this->docs_authorize_item( $service, $group_id, $file_id );
        if ( is_wp_error( $authorized ) ) return $authorized;
        $refusal = $this->docs_change_refusal( $service, (int) $group_id, $authorized );
        if ( is_wp_error( $refusal ) ) return $refusal;

        $res = $service->rename_file( $file_id, $name );
        if ( is_wp_error( $res ) ) return $res;

        $parents = $res->getParents();
        if (is_array($parents)) {
            foreach ($parents as $pid) {
                delete_transient('iarf_gdrive_list_v3_' . $pid);
            }
        }

        return ['success' => true, 'name' => $res->name];
    }

    public function docs_move_file( $group_id, $file_id, $new_parent_id ) {
        $service = new IARF_GDrive_Service();
        $source_authorized = $this->docs_authorize_item( $service, $group_id, $file_id );
        if ( is_wp_error( $source_authorized ) ) return $source_authorized;
        $destination_authorized = $this->docs_authorize_object( $service, $group_id, $new_parent_id, true );
        if ( is_wp_error( $destination_authorized ) ) return $destination_authorized;
        $new_parent_id = $destination_authorized;
        $refusal = $this->docs_change_refusal( $service, (int) $group_id, $source_authorized, $new_parent_id );
        if ( is_wp_error( $refusal ) ) return $refusal;

        $old_meta = $service->get_file_metadata( $file_id );
        $old_parents = [];
        if ( ! is_wp_error( $old_meta ) && method_exists( $old_meta, 'getParents' ) ) {
            $old_parents = (array) $old_meta->getParents();
        }

        $res = $service->move_file( $file_id, $new_parent_id );
        if ( is_wp_error( $res ) ) return $res;

        delete_transient('iarf_gdrive_list_v3_' . $new_parent_id);

        foreach ( $old_parents as $pid ) {
            delete_transient('iarf_gdrive_list_v3_' . $pid);
        }

        $parents = $res->getParents();
        if (is_array($parents)) {
            foreach ($parents as $pid) {
                delete_transient('iarf_gdrive_list_v3_' . $pid);
            }
        }

        return ['success' => true];
    }

    /**
     * The read-only link of a file. Where the group is open to its members only, the link is the file's own
     * address and nothing is shared: Google opens it for members with an account. Where anyone with the link
     * may open the group's files, the file gets a reader link, which only a person who may manage documents
     * can create. Folders have no link.
     */
    public function docs_share_file( $group_id, $file_id ) {
        if ( ! $this->docs_may_manage( (int) $group_id ) && ! $this->docs_is_member( (int) $group_id ) ) return $this->docs_forbidden();
        $service = new IARF_GDrive_Service();
        $authorized = $this->docs_authorize_object( $service, $group_id, $file_id, false );
        if ( is_wp_error( $authorized ) ) return $authorized;

        $meta = $service->get_file_metadata( $authorized );
        if ( is_wp_error( $meta ) || ! is_object( $meta ) ) return new WP_Error( 'gdrive_share_failed', __( 'Google Drive could not share this item.', 'iarf-network' ), [ 'status' => 503 ] );
        if ( 'application/vnd.google-apps.folder' === $meta->mimeType ) return new WP_Error( 'docs_share_files_only', __( 'Only files can be shared by link.', 'iarf-network' ), [ 'status' => 400 ] );

        if ( ! IARF_Group_Documents_Access::grants_links( IARF_Group_Documents_Access::for_group( (int) $group_id ) ) ) {
            return ['success' => true, 'webViewLink' => $meta->webViewLink];
        }
        if ( ! $this->docs_may_manage( (int) $group_id ) ) return $this->docs_forbidden();

        $res = $service->set_file_permissions( $authorized, 'reader' );
        if ( is_wp_error( $res ) ) return new WP_Error( 'gdrive_share_failed', __( 'Google Drive could not share this item.', 'iarf-network' ), [ 'status' => 503 ] );

        return ['success' => true, 'webViewLink' => $res->webViewLink];
    }

    /** Whether the current person may manage this group's documents: its administrators, moderators and site administrators. */
    private function docs_may_manage( int $group_id ): bool {
        $user_id = get_current_user_id();
        return groups_is_user_admin( $user_id, $group_id ) || groups_is_user_mod( $user_id, $group_id ) || current_user_can( 'manage_options' ) || is_super_admin();
    }

    private function docs_forbidden() {
        return new WP_Error( 'docs_forbidden', __( 'You may not change this item.', 'iarf-network' ), [ 'status' => 403 ] );
    }

    /** Takes the public link off a Drive item. Only a manager may, as only a manager may create one; a folder may carry one from before. */
    public function docs_unshare_file( $group_id, $file_id ) {
        $group_id = (int) $group_id;
        if ( ! $this->docs_may_manage( $group_id ) ) return $this->docs_forbidden();
        $service = new IARF_GDrive_Service();
        $authorized = $this->docs_authorize_object( $service, $group_id, $file_id, false );
        if ( is_wp_error( $authorized ) ) return $authorized;
        $res = $service->revoke_public_link( $authorized );
        if ( is_wp_error( $res ) ) return new WP_Error( 'gdrive_share_failed', __( 'Google Drive could not change this item.', 'iarf-network' ), [ 'status' => 503 ] );
        return [ 'success' => true ];
    }

    /** Whether the person is a member of the group. Documents of a public group are listed to others, but not changed or linked by them. */
    private function docs_is_member( int $group_id ): bool {
        return groups_is_user_member( get_current_user_id(), $group_id );
    }

    /** Whether the person may decide who opens the group's files and who changes them: a group administrator or a site administrator. */
    private function docs_may_administer( int $group_id ): bool {
        $user_id = get_current_user_id();
        return groups_is_user_admin( $user_id, $group_id ) || current_user_can( 'manage_options' ) || is_super_admin();
    }

    /**
     * Whether the person may change a Drive item the group contains: rename, move or delete. Managers may. Anyone
     * else is decided by the choice of the folder the item lies in and, for a move, of the folder it goes to, from
     * the folders Drive reports. A failure to find them refuses.
     *
     * @return null|WP_Error Null when the change may go ahead.
     */
    private function docs_change_refusal( IARF_GDrive_Service $service, int $group_id, string $item_id, $destination_id = null ) {
        if ( $this->docs_may_manage( $group_id ) ) return null;
        if ( ! $this->docs_is_member( $group_id ) ) return $this->docs_forbidden();

        $state = $service->item_change_state( $item_id );
        if ( is_wp_error( $state ) ) return $state;
        if ( 1 !== count( $state['parents'] ) ) return $this->docs_forbidden();

        $roots = $service->group_root_ids( $group_id );
        $choices = IARF_Group_Documents_Change::stored( $group_id );
        $folders = [ $state['parents'][0] ];
        if ( null !== $destination_id ) $folders[] = (string) $destination_id;
        foreach ( $folders as $index => $folder_id ) {
            $chain = $service->folder_chain( $folder_id, $roots );
            if ( is_wp_error( $chain ) ) return $chain;
            $policy = IARF_Group_Documents_Change::effective( $chain, $choices );
            if ( ! IARF_Group_Documents_Change::may_change( $policy, $state['is_folder'], $state['uploader'], get_current_user_id() ) ) {
                // A file that may be changed where it is, but not in the folder it is moved to, gets the reason.
                if ( 1 === $index && ! $state['is_folder'] ) return new WP_Error( 'docs_move_refused', __( 'You can move your files only into folders where members may change files.', 'iarf-network' ), [ 'status' => 403 ] );
                return $this->docs_forbidden();
            }
        }
        return null;
    }

    /**
     * Adds to a listing what this person may do with each entry, and the group's choices for its folders. The
     * flags depend on the person, so they are worked out for each request and kept out of the cached listing.
     */
    private function docs_decorate_listing( array $response, IARF_GDrive_Service $service, $group_id, $folder_id ) {
        $group_id = (int) $group_id;
        $manager = $this->docs_may_manage( $group_id );
        $member = $manager || $this->docs_is_member( $group_id );
        $choices = IARF_Group_Documents_Change::stored( $group_id );
        $chain = null;
        if ( null !== $folder_id ) {
            $found = $service->folder_chain( (string) $folder_id, $service->group_root_ids( $group_id ) );
            $chain = is_wp_error( $found ) ? null : $found;
        }
        $policy = null === $chain ? IARF_Group_Documents_Change::ADMINS : IARF_Group_Documents_Change::effective( $chain, $choices );
        $links = IARF_Group_Documents_Access::grants_links( IARF_Group_Documents_Access::for_group( $group_id ) );
        $user_id = get_current_user_id();

        foreach ( $response['files'] as $index => $entry ) {
            $uploader = $entry['uploader'] ?? null;
            unset( $response['files'][ $index ]['uploader'] );
            $is_folder = 'folder' === ( $entry['type'] ?? '' );
            $response['files'][ $index ]['can_change'] = $manager
                || ( $member && null !== $chain && IARF_Group_Documents_Change::may_change( $policy, $is_folder, $uploader, $user_id ) );
            $response['files'][ $index ]['can_unshare'] = $manager;
            if ( $is_folder ) {
                $id = (string) $entry['id'];
                $response['files'][ $index ]['change_policy'] = $choices[ $id ] ?? null;
                $response['files'][ $index ]['change_effective'] = IARF_Group_Documents_Change::effective( array_merge( [ $id ], $chain ?? [] ), $choices );
            } else {
                $response['files'][ $index ]['can_share'] = $member && ( $manager || ! $links );
            }
        }

        if ( null !== $folder_id && isset( $response['current'] ) && is_array( $response['current'] ) ) {
            $response['current']['change_policy'] = $choices[ (string) $folder_id ] ?? null;
            $response['current']['change_effective'] = IARF_Group_Documents_Change::effective( $chain ?? [ (string) $folder_id ], $choices );
        }

        return array_merge( $response, $this->docs_sharing_state( $group_id ) );
    }

    /** A group administrator chooses who may change the items in one folder. "inherit" removes the folder's own choice. */
    public function docs_set_change_policy( $group_id, $folder_id, $policy ) {
        $group_id = (int) $group_id;
        if ( ! $this->docs_may_administer( $group_id ) ) return $this->docs_forbidden();

        $service = new IARF_GDrive_Service();
        $authorized = $this->docs_authorize_object( $service, $group_id, (string) $folder_id, true );
        if ( is_wp_error( $authorized ) ) return $authorized;
        $meta = $service->get_file_metadata( $authorized );
        if ( is_wp_error( $meta ) || ! is_object( $meta ) ) return new WP_Error( 'gdrive_unavailable', __( 'Google Drive did not answer. Try again.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        if ( 'application/vnd.google-apps.folder' !== $meta->mimeType ) return new WP_Error( 'docs_folders_only', __( 'Only folders take a choice of who may change their items.', 'iarf-network' ), [ 'status' => 400 ] );

        $inherit = 'inherit' === $policy;
        $choice = $inherit ? null : IARF_Group_Documents_Change::valid( $policy );
        if ( ! $inherit && null === $choice ) return new WP_Error( 'docs_change_invalid', __( 'Choose who may change the items in this folder.', 'iarf-network' ), [ 'status' => 400 ] );
        if ( ! IARF_Group_Documents_Change::set_folder( $group_id, $authorized, $choice ) ) return new WP_Error( 'docs_change_invalid', __( 'Choose who may change the items in this folder.', 'iarf-network' ), [ 'status' => 400 ] );

        return [ 'success' => true, 'folder_id' => $authorized, 'change_policy' => $choice ];
    }

    /** Who may open the group's files, and for managers what Google refused. Read outside the listing's cache. */
    private function docs_sharing_state( $group_id ) {
        $state = [
            'open_to' => IARF_Group_Documents_Access::for_group( (int) $group_id ),
            'open_to_group' => IARF_Group_Documents_Access::group_choice( (int) $group_id ),
            'site_open_to' => IARF_Group_Documents_Access::site_setting(),
            'can_administer' => $this->docs_may_administer( (int) $group_id ),
        ];
        if ( ! $this->docs_may_manage( (int) $group_id ) ) return $state;
        $problems = groups_get_groupmeta( (int) $group_id, IARF_Group_Documents_Sharing::PROBLEMS_META, true );
        $state['sharing_problems'] = [];
        foreach ( is_array( $problems ) ? $problems : [] as $key => $problem ) {
            $name = '';
            if ( is_int( $key ) ) {
                $user = get_userdata( $key );
                $name = $user ? (string) $user->display_name : '';
            }
            $state['sharing_problems'][] = [ 'user_id' => is_int( $key ) ? $key : 0, 'name' => $name, 'reason' => (string) ( $problem['reason'] ?? '' ) ];
        }
        return $state;
    }

    /** A group administrator asks Google again for a member whose grant or removal Google refused. */
    public function docs_retry_sharing( $group_id, $user_id ) {
        if ( ! $this->docs_may_administer( (int) $group_id ) ) return $this->docs_forbidden();
        if ( ! IARF_Group_Documents_Sharing::retry_for_user( (int) $group_id, (int) $user_id ) ) {
            return new WP_Error( 'docs_no_sharing_problem', __( 'Nothing is waiting for Google for this member.', 'iarf-network' ), [ 'status' => 404 ] );
        }
        return [ 'retried' => true, 'user_id' => (int) $user_id ];
    }

    /** A group administrator sets whether the group's files are open to anyone with the link, or to members. A blank value follows the site. */
    public function docs_set_group_access( $group_id, $open_to ) {
        $group_id = (int) $group_id;
        if ( ! $this->docs_may_administer( $group_id ) ) return $this->docs_forbidden();
        $value = is_string( $open_to ) ? $open_to : '';
        if ( ! IARF_Group_Documents_Access::set_group_setting( $group_id, $value ) ) {
            return new WP_Error( 'docs_access_invalid', __( 'Choose anyone with the link or the group\'s members only.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        IARF_Group_Documents_Sharing::schedule( $group_id );
        return [ 'success' => true, 'open_to' => IARF_Group_Documents_Access::for_group( $group_id ) ];
    }

    /** A site administrator sets the site's answer. Groups that follow it are brought up to date by the platform job. */
    public function docs_set_site_access( $open_to ) {
        if ( ! current_user_can( 'manage_options' ) && ! is_super_admin() ) return $this->docs_forbidden();
        if ( ! IARF_Group_Documents_Access::set_site_setting( is_string( $open_to ) ? $open_to : '' ) ) {
            return new WP_Error( 'docs_access_invalid', __( 'Choose anyone with the link or the group\'s members only.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        IARF_Group_Documents_Sharing::schedule_all();
        return [ 'success' => true, 'open_to' => IARF_Group_Documents_Access::site_setting() ];
    }

    public function group_theme_batch_move($request) {
        $group_id = (int) $request['id'];
        $old_slug = sanitize_key($request->get_param('old_slug'));

        if (!$old_slug) return new WP_Error('missing_param', __( 'Old slug required', 'iarf-network' ), ['status'=>400]);

        $updated = $this->clear_theme_from_posts( $group_id, $old_slug );
        if ( 0 === $updated ) return ['updated' => 0];

        return ['success' => true, 'updated' => $updated];
        }

        public function update_group_nav_order($request) {
        $params = $request->get_json_params();
        $group_id = $request['id'];

        if (is_array($params) && !isset($params['order'])) {
            groups_update_groupmeta($group_id, 'iarf_group_tab_order', array_map('sanitize_text_field', $params));
        } else {
            if (isset($params['order']) && is_array($params['order'])) {
                groups_update_groupmeta($group_id, 'iarf_group_tab_order', array_map('sanitize_text_field', $params['order']));
            }
            if (isset($params['names']) && is_array($params['names'])) {
                $clean_names = [];
                foreach($params['names'] as $k => $v) {
                    $slug = sanitize_text_field($k);
                    $name = sanitize_text_field($v);
                    // A default name is not kept: it follows the reader's language whenever it is shown.
                    if ('' === $name || IARF_Group_Service::is_default_tab_name($slug, $name)) continue;
                    $clean_names[$slug] = $name;
                }
                groups_update_groupmeta($group_id, 'iarf_group_tab_names', $clean_names);
            }
        }
        return ['success' => true];
        }

        }
