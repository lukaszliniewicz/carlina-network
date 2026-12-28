<?php
/**
 * Global Helper Functions
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/profile-field-aliases.php';

/**
 * Validate an IANA timezone identifier, including backwards-compatible aliases.
 * Fixed numeric offsets are deliberately excluded from the scheduling contract.
 */
function iarf_is_valid_iana_timezone( $timezone ) {
    static $valid_timezones = null;

    if ( ! is_string( $timezone ) || '' === $timezone || trim( $timezone ) !== $timezone ) {
        return false;
    }
    if ( null === $valid_timezones ) {
        $valid_timezones = array_fill_keys(
            DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ),
            true
        );
        $valid_timezones['UTC'] = true;
    }

    return isset( $valid_timezones[ $timezone ] );
}

/**
 * Return the current IANA name for a time zone, or '' when it is not one.
 *
 * Browsers and old settings use retired aliases (Asia/Calcutta); messages show
 * the name PHP lists today (Asia/Kolkata). Fixed offsets are refused.
 */
function iarf_canonical_iana_timezone( string $zone ): string {
    $zone = trim( $zone );
    if ( '' === $zone || strlen( $zone ) > 64 ) return '';
    if ( preg_match( '/^(?:UTC|GMT)?\s*[+-]\s*\d/i', $zone ) ) return '';
    if ( ! iarf_is_valid_iana_timezone( $zone ) ) {
        // PHP built on the system time zone database does
        // not know retired aliases that browsers still send (Chrome reports
        // Asia/Calcutta), so ask ICU for the listed member of the alias group.
        return iarf_listed_timezone_equivalent( $zone );
    }
    if ( 'UTC' === $zone || 'Etc/UTC' === $zone ) return 'UTC';

    $listed = iarf_listed_timezone_identifiers();
    if ( class_exists( 'IntlTimeZone' ) ) {
        $canonical = IntlTimeZone::getCanonicalID( $zone );
        if ( is_string( $canonical ) && '' !== $canonical && isset( $listed[ $canonical ] ) ) return $canonical;
        // ICU keeps CLDR's frozen IDs as canonical (Asia/Calcutta), so take
        // the listed member of the same alias group instead.
        if ( ! isset( $listed[ $zone ] ) ) {
            $equivalent = iarf_listed_timezone_equivalent( $zone );
            if ( '' !== $equivalent ) return $equivalent;
        }
    }

    return $zone;
}

/** @return array<string, true> The zones DateTimeZone lists today, as keys. */
function iarf_listed_timezone_identifiers(): array {
    static $listed = null;
    if ( null === $listed ) $listed = array_fill_keys( DateTimeZone::listIdentifiers(), true );
    return $listed;
}

/**
 * The zone PHP lists today from the ICU alias group of $zone, or '' when ICU
 * does not know it or no member of the group is listed.
 */
function iarf_listed_timezone_equivalent( string $zone ): string {
    if ( ! class_exists( 'IntlTimeZone' ) ) return '';
    $canonical = IntlTimeZone::getCanonicalID( $zone, $is_system_id );
    if ( ! is_string( $canonical ) || '' === $canonical || ! $is_system_id ) return '';
    $listed = iarf_listed_timezone_identifiers();
    if ( isset( $listed[ $canonical ] ) ) return $canonical;
    $count = (int) IntlTimeZone::countEquivalentIDs( $canonical );
    for ( $index = 0; $index < $count; $index++ ) {
        $equivalent = IntlTimeZone::getEquivalentID( $canonical, $index );
        if ( is_string( $equivalent ) && isset( $listed[ $equivalent ] ) ) return $equivalent;
    }
    return '';
}

/**
 * Choose the time zone for times in a member's emails and push messages.
 *
 * A zone chosen in the Calendar wins; a Calendar saved without a zone is a
 * deliberate "no choice", so the legacy timezone_string only counts while the
 * Calendar preferences have never been saved. Then the zone of the member's
 * last visit, then UTC.
 *
 * @return array{zone: string, source: string} source is calendar, device or utc.
 */
function iarf_member_message_timezone( int $user_id ): array {
    if ( $user_id > 0 ) {
        $preferences = class_exists( 'IARF_Personal_Calendar_Preferences_Service' )
            ? ( new IARF_Personal_Calendar_Preferences_Service() )->get_preferences( $user_id )
            : array( 'revision' => 0, 'timezone' => '' );
        if ( (int) $preferences['revision'] > 0 ) {
            $calendar = iarf_canonical_iana_timezone( (string) $preferences['timezone'] );
        } else {
            $legacy = get_user_meta( $user_id, 'timezone_string', true );
            $calendar = is_string( $legacy ) ? iarf_canonical_iana_timezone( $legacy ) : '';
        }
        if ( '' !== $calendar ) return array( 'zone' => $calendar, 'source' => 'calendar' );

        $device = get_user_meta( $user_id, 'iarf_network_device_timezone', true );
        $device = is_string( $device ) ? iarf_canonical_iana_timezone( $device ) : '';
        if ( '' !== $device ) return array( 'zone' => $device, 'source' => 'device' );
    }

    return array( 'zone' => 'UTC', 'source' => 'utc' );
}

/**
 * WordPress permits fixed-offset site settings; API scheduling writes require
 * an IANA identifier, so fall back to UTC when the site setting is an offset.
 */
function iarf_default_iana_timezone() {
    $timezone = function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : '';
    return iarf_is_valid_iana_timezone( $timezone ) ? $timezone : 'UTC';
}

/**
 * Get xProfile Field ID by name (string or array)
 */
function iarf_get_xprofile_field_id($field_name) {
    global $wpdb;

    static $cache = [];
    static $cache_hooks_registered = false;

    if ( ! function_exists( 'buddypress' ) ) return 0;
    $bp = buddypress();
    if ( ! isset($bp->profile->table_name_fields) ) return 0;

    if ( ! $cache_hooks_registered && function_exists( 'add_action' ) ) {
        $reset_cache = static function() use ( &$cache ) {
            $cache = [];
        };
        add_action( 'xprofile_fields_saved_field', $reset_cache );
        add_action( 'xprofile_fields_deleted_field', $reset_cache );
        $cache_hooks_registered = true;
    }

    $table_name = (string) $bp->profile->table_name_fields;
    $cache_key = $table_name . ':' . serialize( $field_name );
    if ( array_key_exists( $cache_key, $cache ) ) {
        return $cache[ $cache_key ];
    }

    if ( is_array($field_name) ) {
        if ( ! $field_name ) {
            $cache[ $cache_key ] = 0;
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($field_name), '%s'));
        $cache[ $cache_key ] = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table_name} WHERE parent_id = 0 AND name IN ($placeholders) LIMIT 1", ...$field_name));
        return $cache[ $cache_key ];
    }

    $cache[ $cache_key ] = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table_name} WHERE parent_id = 0 AND name = %s LIMIT 1", $field_name));
    return $cache[ $cache_key ];
}

/**
 * Resolve managed profile semantic roles against the current Native catalogue.
 *
 * The configuration option is checked on every call so byte changes and
 * BuddyPress field save/delete hooks invalidate this request-local snapshot.
 * No profile values are read here.
 *
 * @return array{managed:bool,fields:array<string,array>,catalogue_revision:?string}
 */
function iarf_get_profile_semantic_fields(): array {
    static $state = null;
    static $hooks_registered = false;

    if ( ! $hooks_registered && function_exists( 'add_action' ) ) {
        $invalidate = static function() use ( &$state ) {
            if ( is_array( $state ) ) {
                $state['invalidated'] = true;
            }
        };
        add_action( 'xprofile_fields_saved_field', $invalidate );
        add_action( 'xprofile_fields_deleted_field', $invalidate );
        $hooks_registered = true;
    }

    $unmanaged = [ 'managed' => false, 'fields' => [], 'catalogue_revision' => null ];
    if ( ! class_exists( 'IARF_Profile_Manager_Module' ) ) {
        return $unmanaged;
    }

    if ( ! function_exists( 'get_option' ) ) {
        return [ 'managed' => true, 'fields' => [], 'catalogue_revision' => null ];
    }

    try {
        $raw_configuration = get_option( 'iarf_profile_configuration_v1', null );
    } catch ( Throwable $error ) {
        return [ 'managed' => true, 'fields' => [], 'catalogue_revision' => null ];
    }

    if (
        is_array( $state )
        && empty( $state['invalidated'] )
        && array_key_exists( 'raw_configuration', $state )
        && $state['raw_configuration'] === $raw_configuration
    ) {
        return [
            'managed' => $state['managed'],
            'fields' => $state['fields'],
            'catalogue_revision' => $state['catalogue_revision'],
        ];
    }

    $state = [
        'raw_configuration' => $raw_configuration,
        'invalidated' => false,
        'managed' => false,
        'fields' => [],
        'catalogue_revision' => null,
    ];

    if ( null === $raw_configuration ) {
        return $unmanaged;
    }
    if ( ! is_string( $raw_configuration ) || '' === $raw_configuration ) {
        $state['managed'] = true;
        return [ 'managed' => true, 'fields' => [], 'catalogue_revision' => null ];
    }

    $configuration = json_decode( $raw_configuration, true );
    if ( ! is_array( $configuration ) || ! class_exists( 'IARF_Profile_Configuration_Store' ) ) {
        $state['managed'] = true;
        return [ 'managed' => true, 'fields' => [], 'catalogue_revision' => null ];
    }

    try {
        $configuration_errors = ( new IARF_Profile_Configuration_Store() )->validate( $configuration );
    } catch ( Throwable $error ) {
        $configuration_errors = [ 'configuration' => 'invalid' ];
    }
    if ( $configuration_errors ) {
        $state['managed'] = true;
        return [ 'managed' => true, 'fields' => [], 'catalogue_revision' => null ];
    }

    $bindings = $configuration['bindings'];
    $configured_roles = [];
    foreach ( $bindings as $binding ) {
        if ( ! is_array( $binding ) || ! array_key_exists( 'semantic_role', $binding ) ) {
            $state['managed'] = true;
            return [ 'managed' => true, 'fields' => [], 'catalogue_revision' => null ];
        }
        $role = $binding['semantic_role'];
        if ( null === $role ) {
            continue;
        }
        if ( ! is_string( $role ) || isset( $configured_roles[ $role ] ) ) {
            $state['managed'] = true;
            return [ 'managed' => true, 'fields' => [], 'catalogue_revision' => null ];
        }
        $configured_roles[ $role ] = true;
    }

    if ( ! $configured_roles ) {
        return $unmanaged;
    }

    $state['managed'] = true;
    try {
        $module = new IARF_Profile_Manager_Module();
        $catalogue = $module->catalogue();
        $snapshot = $catalogue->snapshot();
    } catch ( Throwable $error ) {
        return [ 'managed' => true, 'fields' => [], 'catalogue_revision' => null ];
    }

    if (
        ( function_exists( 'is_wp_error' ) && is_wp_error( $snapshot ) )
        || ! is_array( $snapshot )
        || ! is_array( $snapshot['fields'] ?? null )
        || ! is_string( $snapshot['catalogue_revision'] ?? null )
    ) {
        return [ 'managed' => true, 'fields' => [], 'catalogue_revision' => null ];
    }

    $semantic_fields = [];
    foreach ( $snapshot['fields'] as $field ) {
        if ( ! is_array( $field ) || null === ( $field['semantic_role'] ?? null ) ) {
            continue;
        }
        $role = $field['semantic_role'];
        $field_id = $field['source']['field_id'] ?? null;
        if (
            ! is_string( $role )
            || 'buddypress' !== ( $field['source']['provider'] ?? null )
            || ! is_int( $field_id )
            || $field_id < 1
            || isset( $semantic_fields[ $role ] )
        ) {
            return [ 'managed' => true, 'fields' => [], 'catalogue_revision' => null ];
        }
        $semantic_fields[ $role ] = $field;
    }

    $state['fields'] = $semantic_fields;
    $state['catalogue_revision'] = $snapshot['catalogue_revision'];
    return [
        'managed' => true,
        'fields' => $semantic_fields,
        'catalogue_revision' => $snapshot['catalogue_revision'],
    ];
}

/** Resolve a semantic role, falling back to the established label resolver only when unmanaged. */
function iarf_get_profile_field_id( string $role, array $aliases = [] ): int {
    $semantic_fields = iarf_get_profile_semantic_fields();
    if ( $semantic_fields['managed'] ) {
        $field_id = $semantic_fields['fields'][ $role ]['source']['field_id'] ?? 0;
        return is_int( $field_id ) && $field_id > 0 ? $field_id : 0;
    }

    return function_exists( 'iarf_get_xprofile_field_id' )
        ? (int) iarf_get_xprofile_field_id( $aliases )
        : 0;
}

/**
 * The address of the group that a profile names as its chapter or organisation.
 *
 * The name is turned into one slug first: BuddyPress splits a string slug on spaces,
 * so a raw name would look up each of its words. A hidden group is named only to its members.
 */
function iarf_get_entity_url_by_name( $name, int $viewer_id = 0 ) {
    $slug = sanitize_title( (string) $name );
    if ( '' === $slug ) return null;
    $group_id = BP_Groups_Group::get_id_from_slug( $slug );
    if ( ! $group_id ) return null;
    $group = groups_get_group( ['group_id' => $group_id] );
    if ( empty( $group->slug ) ) return null;
    if ( 'hidden' === $group->status && ( $viewer_id <= 0 || ! groups_is_user_member( $viewer_id, (int) $group->id ) ) ) return null;
    return home_url('/network/groups/' . $group->slug . '/');
}

/**
 * Get Extended Member Data for Admin Review and Directory, as the viewer may see it.
 *
 * The viewer is required: a caller that forgets it must fail, not read everything.
 */
function iarf_get_extended_member_data( $user_id, int $viewer_id, $hidden_field_ids = null ) {
    if ( ! function_exists('xprofile_get_field_data') ) return [];

    $user_id = (int) $user_id;
    $read_value = static function( int|string $field ) use ( $user_id ) {
        $read = static fn() => xprofile_get_field_data( $field, $user_id );
        // Native WordPress field getters also construct setter callbacks. Keep
        // that lifecycle inside the shared summary read for every caller.
        return class_exists( 'IARF_BuddyPress_Field_Adapter' )
            ? IARF_BuddyPress_Field_Adapter::with_native_wordpress_setters( $read )
            : $read();
    };
    $can_view_private = $viewer_id === $user_id
        || ( $viewer_id > 0 && function_exists( 'iarf_user_is_site_administrator' ) && iarf_user_is_site_administrator( $viewer_id ) );
    $hidden_field_lookup = [];
    $has_viewer_visibility_api = function_exists( 'bp_xprofile_get_hidden_fields_for_user' );
    if ( ! $can_view_private && $has_viewer_visibility_api ) {
        if ( null === $hidden_field_ids ) {
            $hidden_field_ids = bp_xprofile_get_hidden_fields_for_user( $user_id, $viewer_id );
        }
        $hidden_field_lookup = is_array( $hidden_field_ids )
            ? array_fill_keys( array_map( 'intval', $hidden_field_ids ), true )
            : [ '*' => true ];
    }

    $semantic_fields = iarf_get_profile_semantic_fields();
    $semantic_catalogue = null;
    if ( $semantic_fields['managed'] ) {
        try {
            if ( class_exists( 'IARF_Profile_Manager_Module' ) ) {
                $semantic_catalogue = ( new IARF_Profile_Manager_Module() )->catalogue();
            }
        } catch ( Throwable $error ) {
            $semantic_catalogue = null;
        }
    }

    $field_data = static function( string $role, array $aliases ) use ( $user_id, $can_view_private, $hidden_field_lookup, $has_viewer_visibility_api, $semantic_fields, $semantic_catalogue, $read_value ) {
        $field_id = iarf_get_profile_field_id( $role, $aliases );
        if ( $field_id > 0 ) {
            if ( $semantic_fields['managed'] ) {
                $field = $semantic_fields['fields'][ $role ] ?? null;
                if ( ! is_array( $field ) || ! is_object( $semantic_catalogue ) ) {
                    return false;
                }
                try {
                    if ( ! $semantic_catalogue->is_applicable( $field, $user_id ) ) {
                        return false;
                    }
                } catch ( Throwable $error ) {
                    return false;
                }
            }
            if ( ! $can_view_private ) {
                if ( $has_viewer_visibility_api ) {
                    if ( isset( $hidden_field_lookup['*'] ) || isset( $hidden_field_lookup[ $field_id ] ) ) return false;
                } elseif (
                    ! function_exists( 'xprofile_get_field_visibility_level' )
                    || 'public' !== xprofile_get_field_visibility_level( $field_id, $user_id )
                ) {
                    return false;
                }
            }
            return $read_value( $field_id );
        }

        // A working resolver's zero result is authoritative. Calling BuddyPress
        // with each label would repeat its name lookup for every projected user.
        if ( $semantic_fields['managed'] || function_exists( 'iarf_get_xprofile_field_id' ) ) return false;

        // Without a field ID there is no safe way to apply viewer-specific
        // visibility, so only the owner and administrators get the label fallback.
        if ( ! $can_view_private ) return false;
        foreach ( $aliases as $alias ) {
            $value = $read_value( $alias );
            if ( false !== $value && '' !== $value ) return $value;
        }
        return false;
    };

    return [
        'country'      => $field_data( 'country', iarf_profile_field_aliases( 'country' ) ),
        'chapter'      => $field_data( 'chapter', iarf_profile_field_aliases( 'chapter' ) ),
        'organisation' => $field_data( 'organisation', iarf_profile_field_aliases( 'organisation' ) ),
        'function'     => $field_data( 'function', iarf_profile_field_aliases( 'function' ) ),
        'bio'          => $field_data( 'bio', iarf_profile_field_aliases( 'bio' ) ),
    ];
}

/**
 * The words of the update prompt outside the app, translated. The page passes them to service-worker-client.js.
 *
 * @return array<string,string>
 */
function iarf_network_pwa_prompt_strings(): array {
	return array(
		'title'   => __( 'Update available', 'iarf-network' ),
		'message' => __( 'A fresh version is ready.', 'iarf-network' ),
		'reload'  => __( 'Reload', 'iarf-network' ),
		'later'   => __( 'Later', 'iarf-network' ),
		'heading' => __( 'Update Available', 'iarf-network' ),
		'dismiss' => __( 'Dismiss update notification', 'iarf-network' ),
	);
}

/**
 * The prompt an embed shows a visitor who is not signed in. Signing in returns to the page that holds the embed.
 *
 * @return string
 */
function iarf_network_embed_login_prompt(): string {
	$page      = get_permalink();
	$return_to = is_string( $page ) && '' !== $page ? $page : home_url( '/' );
	return '<p>' . sprintf(
		wp_kses_post( __( 'Please <a href="%s">log in</a>.', 'iarf-network' ) ),
		esc_url( wp_login_url( $return_to ) )
	) . '</p>';
}

function iarf_is_lms_instructor($user_id = 0) {
    $user_id = $user_id ? (int) $user_id : get_current_user_id();
    if ( ! $user_id ) return false;

    return user_can($user_id, 'manage_options')
        || ( function_exists( 'user_can' ) && user_can( $user_id, 'iarf_manage_lms_courses' ) )
        || get_user_meta($user_id, 'iarf_lms_course_author', true) === '1'
        || get_user_meta($user_id, 'iarf_lms_instructor', true) === '1';
}

function iarf_user_can_manage_lms_courses($user_id = 0) {
    return iarf_is_lms_instructor($user_id);
}

/**
 * Check whether the user should be able to browse all media items.
 */
function iarf_user_can_view_all_media($user_id = 0) {
    $user_id = $user_id ? (int) $user_id : get_current_user_id();
    if ( ! $user_id ) return false;

    return user_can($user_id, 'manage_options')
        || user_can($user_id, 'edit_others_posts')
        || user_can($user_id, 'edit_others_pages');
}

/**
 * Detect REST media requests coming from the app (`/wp/v2/media`).
 */
function iarf_is_wp_rest_media_request() {
    if ( ! defined('REST_REQUEST') || ! REST_REQUEST ) return false;

    $request_uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
    if ( $request_uri === '' ) return false;

    return strpos($request_uri, '/wp/v2/media') !== false;
}

function iarf_user_can_manage_own_app_media($user_id = 0) {
    $user_id = $user_id ? (int) $user_id : get_current_user_id();
    if ( ! $user_id ) return false;

    // An account from before approvals has no stored state, and is a member.
    $approval_status = get_user_meta( $user_id, 'iarf_approval_status', true );
    return ! in_array( $approval_status, [ 'pending', 'rejected', 'suspended', 'deleted' ], true );
}

/**
 * Allow approved app members to edit or delete their own media through the app REST modal.
 * Uploads use the dedicated Network endpoints and must not gain access to core WordPress uploads.
 */
add_filter( 'user_has_cap', function( $allcaps, $caps, $args, $user ) {
    $user_id = ! empty( $user->ID ) ? (int) $user->ID : 0;

    // Global LMS course-author access is an entitlement, not a WordPress
    // role. Project both the canonical and legacy user-meta markers into a
    // real capability so all callers can use current_user_can()/user_can().
    // Do not project manage_options: authoring never grants site admin access.
    if ( $user_id > 0 && in_array( 'iarf_manage_lms_courses', (array) $caps, true ) ) {
        if (
            get_user_meta( $user_id, 'iarf_lms_course_author', true ) === '1'
            || get_user_meta( $user_id, 'iarf_lms_instructor', true ) === '1'
        ) {
            $allcaps['iarf_manage_lms_courses'] = true;
        }
    }

    if ( ! empty( $caps[0] ) && $caps[0] === 'upload_files' && $user_id > 0 ) {
        if (
            get_user_meta( $user_id, 'iarf_lms_course_author', true ) === '1'
            || get_user_meta( $user_id, 'iarf_lms_instructor', true ) === '1'
        ) {
            $allcaps['upload_files'] = true;
        }
    }

    $requested_cap = $args[0] ?? '';
    $attachment_id = ( isset( $args[2] ) && is_scalar( $args[2] ) && is_numeric( $args[2] ) ) ? (int) $args[2] : 0;
    if (
        iarf_is_wp_rest_media_request()
        && in_array( $requested_cap, [ 'edit_post', 'delete_post' ], true )
        && $attachment_id > 0
        && $user_id > 0
        && iarf_user_can_manage_own_app_media( $user_id )
    ) {
        $attachment = get_post( $attachment_id );
        if ( $attachment && $attachment->post_type === 'attachment' && (int) $attachment->post_author === $user_id ) {
            foreach ( $caps as $required_cap ) {
                $allcaps[ $required_cap ] = true;
            }
        }
    }

    return $allcaps;
}, 10, 4 );

/**
 * Restrict REST media listing to the current user's uploads unless elevated.
 */
add_filter( 'rest_attachment_query', function( $args, $request ) {
    if ( ! is_user_logged_in() ) return $args;

    $user_id = get_current_user_id();
    if ( iarf_user_can_view_all_media($user_id) ) {
        return $args;
    }

    // Force "my uploads" for standard members.
    $args['author'] = $user_id;
    return $args;
}, 10, 2 );

/**
 * Route app uploads into a dedicated, per-user folder hierarchy.
 */
function iarf_app_user_upload_dir( $param ) {
    $time = current_time( 'mysql' );
    $y = substr( $time, 0, 4 );
    $m = substr( $time, 5, 2 );
    $user_id = (int) get_current_user_id();

    $subdir = "/iarf-app-media/user-{$user_id}/{$y}/{$m}";

    $param['path']   = $param['basedir'] . $subdir;
    $param['url']    = $param['baseurl'] . $subdir;
    $param['subdir'] = $subdir;

    return $param;
}

/**
 * Custom Human-Readable Time Diff
 */
function iarf_human_time_diff($from, $to = '') {
    if ( empty( $to ) ) $to = time();
    $diff = (int) abs( $to - $from );
    
    if ( $diff < HOUR_IN_SECONDS ) {
        $mins = round( $diff / MINUTE_IN_SECONDS );
        if ( $mins <= 1 ) $mins = 1;
        return sprintf(
            /* translators: %s: number of minutes. */
            _n( '%s min', '%s mins', $mins, 'iarf-network' ),
            $mins
        );
    } elseif ( $diff < DAY_IN_SECONDS ) {
        $hours = round( $diff / HOUR_IN_SECONDS );
        if ( $hours <= 1 ) $hours = 1;
        return sprintf(
            /* translators: %s: number of hours. */
            _n( '%s hour', '%s hours', $hours, 'iarf-network' ),
            $hours
        );
    } elseif ( $diff < WEEK_IN_SECONDS ) {
        $days = round( $diff / DAY_IN_SECONDS );
        if ( $days <= 1 ) $days = 1;
        return sprintf(
            /* translators: %s: number of days. */
            _n( '%s day', '%s days', $days, 'iarf-network' ),
            $days
        );
    } elseif ( $diff < MONTH_IN_SECONDS ) {
        $weeks = round( $diff / WEEK_IN_SECONDS );
        if ( $weeks <= 1 ) $weeks = 1;
        return sprintf(
            /* translators: %s: number of weeks. */
            _n( '%s week', '%s weeks', $weeks, 'iarf-network' ),
            $weeks
        );
    } elseif ( $diff < YEAR_IN_SECONDS ) {
        $months = round( $diff / MONTH_IN_SECONDS );
        if ( $months <= 1 ) $months = 1;
        return sprintf(
            /* translators: %s: number of months. */
            _n( '%s month', '%s months', $months, 'iarf-network' ),
            $months
        );
    } else {
        $years = round( $diff / YEAR_IN_SECONDS );
        if ( $years <= 1 ) $years = 1;
        return sprintf(
            /* translators: %s: number of years. */
            _n( '%s year', '%s years', $years, 'iarf-network' ),
            $years
        );
    }
}

/**
 * Allowed HTML Tags for Activity content
 */
function iarf_allowed_activity_tags($extra = []) {
    $tags = [
        'a' => [ 'href' => true, 'title' => true, 'class' => true, 'data-id' => true, 'data-type' => true, 'target' => true, 'rel' => true ],
        'b' => [], 'i' => [], 'strong' => [ 'class' => true ], 'em' => [], 'u' => [], 's' => [],
        'blockquote' => [ 'data-activity-id' => true, 'data-author' => true, 'class' => true ],
        'code' => [ 'class' => true, 'style' => true ], 'pre' => [ 'class' => true ], 'br' => [],
        'figure' => [ 'class' => true ], 'figcaption' => [ 'class' => true ],
        'table' => [ 'class' => true, 'style' => true ],
        'caption' => [ 'class' => true ],
        'thead' => [ 'class' => true ], 'tbody' => [ 'class' => true ], 'tfoot' => [ 'class' => true ],
        'tr' => [ 'class' => true ],
        'th' => [ 'class' => true, 'style' => true, 'colspan' => true, 'rowspan' => true, 'colwidth' => true, 'scope' => true, 'align' => true ],
        'td' => [ 'class' => true, 'style' => true, 'colspan' => true, 'rowspan' => true, 'colwidth' => true, 'align' => true ],
        'colgroup' => [ 'span' => true ], 'col' => [ 'span' => true, 'style' => true, 'width' => true ],
        'p' => [ 'class' => true, 'style' => true ], 
        'ul' => [ 'class' => true ], 
        'ol' => [ 'class' => true ], 
        'li' => [ 'class' => true ],
        'img' => [
            'src' => true, 'alt' => true, 'title' => true, 'width' => true, 'height' => true, 'class' => true, 'style' => true, 'role' => true,
            'data-iarf-attachment-id' => true, 'data-iarf-media-kind' => true,
            'data-iarf-viewer-url' => true, 'data-iarf-download-url' => true,
        ],
        'iframe' => [ 'src' => true, 'width' => true, 'height' => true, 'frameborder' => true, 'allowfullscreen' => true, 'allow' => true, 'class' => true ],
        'span' => [ 'class' => true, 'style' => true, 'data-id' => true, 'data-type' => true, 'data-label' => true, 'data-denotation-char' => true ],
        'time' => [
            'class' => true,
            'datetime' => true,
            'title' => true,
            'aria-label' => true,
            'data-iarf-source-local' => true,
            'data-iarf-source-timezone' => true,
            'data-iarf-time-version' => true,
        ],
        'div' => [ 'class' => true, 'style' => true, 'contenteditable' => true ],
        'h1' => [ 'class' => true ], 'h2' => [ 'class' => true ], 'h3' => [ 'class' => true ], 'h4' => [ 'class' => true ], 'h5' => [ 'class' => true ], 'h6' => [ 'class' => true ]
    ];
    // BuddyPress supplies overlapping tags with smaller attribute lists. Merge
    // attributes so its display filter retains the same inert markup as writes.
    return array_replace_recursive($tags, $extra);
}

/**
 * Preserve the same inert semantic time contract anywhere Network rich HTML is
 * sanitized with wp_kses_post(), including messages and standard group pages.
 */
add_filter( 'wp_kses_allowed_html', function( $tags, $context ) {
    if ( 'post' !== $context || ! is_array( $tags ) ) return $tags;

    // Replace WordPress's default time allowlist instead of merging it. Core
    // contributes global style and data-* attributes to post-context tags;
    // this widget deliberately permits only its inert semantic contract.
    $tags['time'] = [
        'class' => true,
        'datetime' => true,
        'title' => true,
        'aria-label' => true,
        'data-iarf-source-local' => true,
        'data-iarf-source-timezone' => true,
        'data-iarf-time-version' => true,
    ];
    return $tags;
}, 10, 2 );

/**
 * Resolve the activity card linked to a domain resource.
 */
function iarf_find_resource_activity_id( $type, $resource_id ) {
    global $wpdb;

    $type = sanitize_key( $type );
    $resource_id = (int) $resource_id;
    if ( $type === '' || $resource_id <= 0 || ! function_exists( 'buddypress' ) ) return 0;

    $bp = buddypress();
    if ( empty( $bp->activity->table_name ) ) return 0;

    return (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT id FROM {$bp->activity->table_name}
         WHERE type = %s AND secondary_item_id = %d AND is_spam = 0
         ORDER BY id ASC LIMIT 1",
        $type,
        $resource_id
    ) );
}

/** Return an installation-scoped advisory lock for one resource activity. */
function iarf_resource_activity_lock_name( $type, $resource_id ) {
    global $wpdb;
    $database = defined( 'DB_NAME' ) ? DB_NAME : ( $wpdb->dbname ?? '' );
    $identity = implode( '|', [ (string) $database, (string) ( $wpdb->prefix ?? '' ), sanitize_key( $type ), (int) $resource_id ] );
    return 'iarf_resource_activity_' . substr( hash( 'sha256', $identity ), 0, 40 );
}

/**
 * Dispatch the resource activity hook at least once while downstream channel
 * ledgers keep a crash-boundary replay idempotent for each recipient/channel.
 */
function iarf_dispatch_resource_activity( $activity_id ) {
    require_once __DIR__ . '/services/activity/class-resource-activity-service.php';
    return IARF_Resource_Activity_Service::dispatch( $activity_id );
}

/** Create/adopt one resource card through shared resource/topic/root admission. */
function iarf_ensure_resource_activity( $args ) {
    require_once __DIR__ . '/services/activity/class-resource-activity-service.php';
    return IARF_Resource_Activity_Service::ensure( $args );
}

/** Keep an existing card aligned with its canonical resource. */
function iarf_sync_resource_activity( $type, $resource_id, $args ) {
    require_once __DIR__ . '/services/activity/class-resource-activity-service.php';
    return IARF_Resource_Activity_Service::sync( $type, $resource_id, $args );
}

/**
 * Delete activity cards linked to a domain resource.
 */
function iarf_delete_resource_activities( $type, $resource_id ) {
    global $wpdb;

    $type = sanitize_key( $type );
    $resource_id = (int) $resource_id;
    if ( $type === '' || $resource_id <= 0 || ! function_exists( 'buddypress' ) || ! function_exists( 'bp_activity_delete' ) ) return 0;

    $bp = buddypress();
    if ( empty( $bp->activity->table_name ) ) return 0;

    $ids = $wpdb->get_col( $wpdb->prepare(
        "SELECT id FROM {$bp->activity->table_name} WHERE type = %s AND secondary_item_id = %d",
        $type,
        $resource_id
    ) );

    if ( ! is_array( $ids ) || ! empty( $wpdb->last_error ) || empty( $bp->activity->table_name_meta ) ) return 0;
    require_once __DIR__ . '/services/activity/class-activity-mutation-coordinator.php';
    $coordinator = new IARF_Activity_Mutation_Coordinator( $wpdb, $bp->activity->table_name, $bp->activity->table_name_meta );
    $deleted = 0;
    foreach ( array_unique( $ids ) as $activity_id ) {
        $result = $coordinator->run_for_activity( (int) $activity_id, static function() use ( $wpdb, $bp, $activity_id, $type, $resource_id ) {
            $wpdb->last_error = '';
            $current = $wpdb->get_row( $wpdb->prepare( 'SELECT type,secondary_item_id FROM %i WHERE id=%d', $bp->activity->table_name, (int) $activity_id ), ARRAY_A );
            if ( ! empty( $wpdb->last_error ) || ! is_array( $current ) || $current['type'] !== $type || (int) $current['secondary_item_id'] !== $resource_id ) return false;
            bp_activity_delete( [ 'id' => (int) $activity_id ] );
            $wpdb->last_error = '';
            $remaining = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id=%d', $bp->activity->table_name, (int) $activity_id ) );
            return null === $remaining && empty( $wpdb->last_error );
        } );
        if ( true !== $result ) break;
        $deleted++;
    }

    return $deleted;
}
