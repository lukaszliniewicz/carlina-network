<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Registers every sensitive administrative mutation at one typed boundary.
 *
 * Secrets are intentionally absent from all command schemas. Integration
 * credentials remain host-managed and the application only reports status.
 */
final class IARF_Admin_Command_Registry {
    public static function register_defaults( IARF_Admin_Command_Bus $bus ) {
        $bus->register( new IARF_Admin_Command_Definition(
            'system.global-settings.update',
            [
                'capability'    => 'manage_options',
                'validate'      => [ self::class, 'validate_global_settings' ],
                'execute'       => static function( array $payload ) {
                    return ( new IARF_System_Service() )->update_global_settings( $payload );
                },
                'transactional' => true,
            ]
        ) );

        $bus->register( new IARF_Admin_Command_Definition(
            'system.new-member-groups.update',
            [
                'capability'    => 'manage_options',
                'validate'      => [ self::class, 'validate_new_member_groups' ],
                'execute'       => static function( array $payload ) {
                    $saved = IARF_New_Member_Groups::save( $payload['group_ids'] );
                    return is_wp_error( $saved ) ? $saved : IARF_New_Member_Groups::admin_state();
                },
                'transactional' => true,
            ]
        ) );

        $bus->register( new IARF_Admin_Command_Definition(
            'system.sign-up-reviewers.update',
            [
                'capability'    => 'manage_options',
                'validate'      => [ self::class, 'validate_sign_up_reviewers' ],
                'execute'       => static function( array $payload ) {
                    $saved = IARF_Sign_Up_Reviewers::save( $payload['user_ids'] );
                    return is_wp_error( $saved ) ? $saved : [ 'reviewers' => $saved ];
                },
                'transactional' => true,
            ]
        ) );

        $bus->register( new IARF_Admin_Command_Definition(
            'notifications.preferences.bulk-update',
            [
                'capability'  => 'manage_options',
                'destructive' => true,
                'validate'    => [ self::class, 'validate_bulk_preferences' ],
                'preview'     => static function( array $payload ) {
                    return ( new IARF_System_Service() )->admin_bulk_set_group_prefs_preview( $payload );
                },
                'execute'     => static function( array $payload ) {
                    return ( new IARF_System_Service() )->admin_bulk_set_group_prefs( $payload );
                },
                'transactional' => true,
            ]
        ) );

        $bus->register( new IARF_Admin_Command_Definition(
            'analytics.preferences.update',
            [
                'capability'    => 'manage_options',
                'validate'      => [ self::class, 'validate_analytics_preferences' ],
                'execute'       => static function( array $payload ) {
                    return ( new IARF_Analytics_Service() )->update_stats_prefs( $payload );
                },
                'transactional' => true,
            ]
        ) );

        $bus->register( new IARF_Admin_Command_Definition(
            'analytics.settings.update',
            [
                'capability'    => 'manage_options',
                'validate'      => [ self::class, 'validate_analytics_settings' ],
                'execute'       => static function( array $payload ) {
                    return ( new IARF_Analytics_Service() )->update_stats_settings( $payload );
                },
                'transactional' => true,
            ]
        ) );

        $bus->register( new IARF_Admin_Command_Definition(
            'analytics.stats.purge',
            [
                'capability'  => 'manage_options',
                'destructive' => true,
                'validate'    => [ self::class, 'validate_empty_payload' ],
                'preview'     => [ self::class, 'preview_analytics_purge' ],
                'execute'     => static function() {
                    return ( new IARF_Analytics_Service() )->purge_stats();
                },
            ]
        ) );

        $bus->register( new IARF_Admin_Command_Definition(
            'lms.zoom-settings.update',
            [
                'capability'    => 'manage_options',
                'validate'      => [ self::class, 'validate_zoom_settings' ],
                'execute'       => static function( array $payload ) {
                    $service = new IARF_LMS_Zoom_Service();
                    $service->update_settings( $payload );
                    return [
                        'success'  => true,
                        'settings' => ( new IARF_LMS_Zoom_Service() )->get_settings(),
                    ];
                },
                'transactional' => true,
            ]
        ) );

        $bus->register( new IARF_Admin_Command_Definition(
            'lms.settings.update',
            [
                'capability'    => 'manage_options',
                'validate'      => [ self::class, 'validate_lms_settings' ],
                'execute'       => static function( array $payload ) {
                    if ( ! class_exists( 'IARF_LMS_API_Controller' ) ) {
                        return self::error( 'admin_command_unavailable', 'LMS settings are unavailable.', 503 );
                    }
                    return ( new IARF_LMS_API_Controller() )->apply_settings_payload( $payload );
                },
                'transactional' => true,
            ]
        ) );

        $bus->register( new IARF_Admin_Command_Definition(
            'topics.index.rebuild',
            [
                'capability'  => 'manage_options',
                'destructive' => true,
                'validate'    => [ self::class, 'validate_empty_payload' ],
                'preview'     => static function() {
                    return function_exists( 'iarf_preview_topics_index_rebuild' )
                        ? iarf_preview_topics_index_rebuild()
                        : self::error( 'admin_command_unavailable', 'The topic-index preview is unavailable.', 503 );
                },
                'execute'     => static function() {
                    return function_exists( 'iarf_rebuild_topics_index' )
                        ? iarf_rebuild_topics_index()
                        : self::error( 'admin_command_unavailable', 'The topic-index rebuild is unavailable.', 503 );
                },
            ]
        ) );

        $bus->register( new IARF_Admin_Command_Definition(
            'integration.vapid.legacy-options.purge',
            [
                'capability'  => 'manage_options',
                'destructive' => true,
                'validate'    => [ self::class, 'validate_empty_payload' ],
                'preview'     => static function() {
                    return [
                        'legacy_public_option_present'  => function_exists( 'get_option' )
                            && get_option( 'iarf_vapid_public_key', null ) !== null,
                        'legacy_private_option_present' => function_exists( 'get_option' )
                            && get_option( 'iarf_vapid_private_key', null ) !== null,
                        'host_public_configured'         => function_exists( 'iarf_vapid_public_key' )
                            && iarf_vapid_public_key() !== '',
                        'host_private_configured'        => function_exists( 'iarf_vapid_private_key' )
                            && iarf_vapid_private_key() !== '',
                    ];
                },
                'execute'     => static function() {
                    $public_deleted = function_exists( 'delete_option' )
                        ? (bool) delete_option( 'iarf_vapid_public_key' )
                        : false;
                    $private_deleted = function_exists( 'delete_option' )
                        ? (bool) delete_option( 'iarf_vapid_private_key' )
                        : false;
                    return [
                        'success'                => true,
                        'legacy_public_deleted'  => $public_deleted,
                        'legacy_private_deleted' => $private_deleted,
                    ];
                },
            ]
        ) );

        return $bus;
    }

    /** A list of whole numbers, repeated numbers counted once, at most the group limit. Whether each group exists is checked on save. */
    public static function validate_new_member_groups( array $payload ) {
        $keys = self::allow_keys( $payload, [ 'group_ids' ], true );
        if ( is_wp_error( $keys ) ) return $keys;
        if ( ! isset( $payload['group_ids'] ) || ! is_array( $payload['group_ids'] ) ) return self::invalid();

        $ids = [];
        foreach ( $payload['group_ids'] as $value ) {
            $id = is_string( $value ) && ctype_digit( $value ) ? (int) $value : $value;
            if ( ! is_int( $id ) || $id < 1 ) return self::invalid();
            $ids[] = $id;
        }
        $ids = array_values( array_unique( $ids ) );
        if ( count( $ids ) > IARF_New_Member_Groups::MAX ) return self::invalid();
        return [ 'group_ids' => $ids ];
    }

    /** The same rule as the groups list: whole numbers, repeated numbers counted once, at most the reviewer limit. Who each number is, is checked on save. */
    public static function validate_sign_up_reviewers( array $payload ) {
        $keys = self::allow_keys( $payload, [ 'user_ids' ], true );
        if ( is_wp_error( $keys ) ) return $keys;
        if ( ! isset( $payload['user_ids'] ) || ! is_array( $payload['user_ids'] ) ) return self::invalid();

        $ids = [];
        foreach ( $payload['user_ids'] as $value ) {
            $id = is_string( $value ) && ctype_digit( $value ) ? (int) $value : $value;
            if ( ! is_int( $id ) || $id < 1 ) return self::invalid();
            $ids[] = $id;
        }
        $ids = array_values( array_unique( $ids ) );
        if ( count( $ids ) > IARF_Sign_Up_Reviewers::MAX ) return self::invalid();
        return [ 'user_ids' => $ids ];
    }

    public static function validate_global_settings( array $payload ) {
        $keys = self::allow_keys( $payload, [ 'feed_image_style', 'forum_themes' ], true );
        if ( is_wp_error( $keys ) ) return $keys;
        $result = [];
        if ( array_key_exists( 'feed_image_style', $payload ) ) {
            if ( ! is_string( $payload['feed_image_style'] ) || ! in_array( $payload['feed_image_style'], [ 'full', 'half' ], true ) ) {
                return self::invalid();
            }
            $result['feed_image_style'] = $payload['feed_image_style'];
        }
        if ( array_key_exists( 'forum_themes', $payload ) ) {
            if ( ! is_array( $payload['forum_themes'] ) || ! array_is_list( $payload['forum_themes'] ) || count( $payload['forum_themes'] ) > 100 ) {
                return self::invalid();
            }
            $themes = [];
            foreach ( $payload['forum_themes'] as $theme ) {
                if ( ! is_array( $theme ) ) return self::invalid();
                $theme_keys = self::allow_keys( $theme, [ 'slug', 'label', 'color', 'description' ] );
                if (
                    is_wp_error( $theme_keys )
                    || ! isset( $theme['slug'], $theme['label'] )
                    || ! is_string( $theme['slug'] )
                    || ! is_string( $theme['label'] )
                    || strlen( $theme['slug'] ) > 64
                    || strlen( $theme['label'] ) > 160
                    || ( isset( $theme['color'] ) && ! is_string( $theme['color'] ) )
                    || ( isset( $theme['description'] ) && ( ! is_string( $theme['description'] ) || strlen( $theme['description'] ) > 500 ) )
                ) {
                    return self::invalid();
                }
                $slug = sanitize_key( $theme['slug'] );
                $label = sanitize_text_field( $theme['label'] );
                $color = isset( $theme['color'] ) ? sanitize_hex_color( $theme['color'] ) : '';
                if ( $slug === '' || $label === '' || ( ! empty( $theme['color'] ) && $color === '' ) ) return self::invalid();
                $themes[] = [
                    'slug'        => $slug,
                    'label'       => $label,
                    'color'       => $color,
                    'description' => sanitize_text_field( $theme['description'] ?? '' ),
                ];
            }
            $result['forum_themes'] = $themes;
        }
        return $result;
    }

    public static function validate_bulk_preferences( array $payload ) {
        if (
            self::keys_differ( $payload, [ 'value' ] )
            || ! is_string( $payload['value'] ?? null )
            || ! in_array( $payload['value'], [ 'immediate', 'daily', 'threedays', 'weekly', 'none' ], true )
        ) {
            return self::invalid();
        }
        return [ 'value' => $payload['value'] ];
    }

    public static function validate_analytics_preferences( array $payload ) {
        if ( self::keys_differ( $payload, [ 'excluded_ids' ] ) || ! is_array( $payload['excluded_ids'] ?? null ) || ! array_is_list( $payload['excluded_ids'] ) || count( $payload['excluded_ids'] ) > 10000 ) {
            return self::invalid();
        }
        foreach ( $payload['excluded_ids'] as $id ) {
            if ( ! is_int( $id ) || $id <= 0 ) return self::invalid();
        }
        return [ 'excluded_ids' => array_values( array_unique( $payload['excluded_ids'] ) ) ];
    }

    public static function validate_analytics_settings( array $payload ) {
        if (
            self::keys_differ( $payload, [ 'raw_retention_days' ] )
            || ! is_int( $payload['raw_retention_days'] ?? null )
            || $payload['raw_retention_days'] < 30
            || $payload['raw_retention_days'] > 3650
        ) {
            return self::invalid();
        }
        return [ 'raw_retention_days' => $payload['raw_retention_days'] ];
    }

    public static function validate_zoom_settings( array $payload ) {
        $keys = self::allow_keys( $payload, [ 'account_id', 'client_id', 'host_user', 'waiting_room', 'join_before_host' ], true );
        if ( is_wp_error( $keys ) ) return $keys;
        $result = [];
        foreach ( $payload as $key => $value ) {
            if ( in_array( $key, [ 'waiting_room', 'join_before_host' ], true ) ) {
                if ( ! is_bool( $value ) ) return self::invalid();
                $result[ $key ] = $value;
                continue;
            }
            if ( ! is_string( $value ) || strlen( $value ) > 255 ) return self::invalid();
            $result[ $key ] = sanitize_text_field( $value );
        }
        if (
            isset( $result['host_user'] )
            && '' !== $result['host_user']
            && (
                'me' === strtolower( $result['host_user'] )
                || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9@._:+-]{0,190}$/', $result['host_user'] )
            )
        ) {
            return self::invalid();
        }
        return $result;
    }

    public static function validate_lms_settings( array $payload ) {
        $boolean_fields = [
            'async_publication_enabled',
            'localization_editor_enabled',
            'localized_public_reads_enabled',
            'partner_learning_enabled',
            'share_links_enabled',
        ];
        $canary_fields = [
            'async_publication_canary_course_ids',
            'localization_canary_course_ids',
            'localized_public_canary_course_ids',
        ];
        $allowed = array_merge(
            [
                'intro_html',
                'partner_learning_collection_id',
                'catalogue_group_update',
                'catalogue_title',
                'catalogue_image_attachment_id',
                'catalogue_image_position',
                'catalogue_overlay_color',
                'catalogue_overlay_intensity',
            ],
            $boolean_fields,
            $canary_fields
        );
        $keys = self::allow_keys( $payload, $allowed, true );
        if ( is_wp_error( $keys ) ) return $keys;
        $result = [];
        if ( array_key_exists( 'intro_html', $payload ) ) {
            if ( ! is_string( $payload['intro_html'] ) || strlen( $payload['intro_html'] ) > 200000 ) return self::invalid();
            $result['intro_html'] = wp_kses_post( $payload['intro_html'] );
        }
        if ( array_key_exists( 'catalogue_title', $payload ) ) {
            $title = $payload['catalogue_title'];
            if ( ! is_string( $title ) || strlen( $title ) > 800 ) return self::invalid();
            $title = sanitize_text_field( $title );
            $characters = preg_match_all( '/./us', $title );
            if ( false === $characters || $characters > 200 || strlen( $title ) > 800 ) return self::invalid();
            $result['catalogue_title'] = $title;
        }
        if ( array_key_exists( 'catalogue_image_attachment_id', $payload ) ) {
            $attachment_id = $payload['catalogue_image_attachment_id'];
            if ( ! is_int( $attachment_id ) || $attachment_id < 0 ) return self::invalid();
            $result['catalogue_image_attachment_id'] = $attachment_id;
        }
        if ( array_key_exists( 'catalogue_image_position', $payload ) ) {
            $position = $payload['catalogue_image_position'];
            if ( ! is_array( $position )
                || 2 !== count( $position )
                || ! array_key_exists( 'x', $position )
                || ! array_key_exists( 'y', $position )
            ) return self::invalid();
            foreach ( [ 'x', 'y' ] as $axis ) {
                $coordinate = $position[ $axis ];
                if ( ( ! is_int( $coordinate ) && ! is_float( $coordinate ) )
                    || ! is_finite( (float) $coordinate )
                    || $coordinate < 0
                    || $coordinate > 100
                ) return self::invalid();
            }
            $result['catalogue_image_position'] = [ 'x' => $position['x'], 'y' => $position['y'] ];
        }
        if ( array_key_exists( 'catalogue_overlay_color', $payload ) ) {
            $overlay_color = $payload['catalogue_overlay_color'];
            if ( ! is_string( $overlay_color ) || ! preg_match( '/\A#[0-9A-Fa-f]{6}\z/', $overlay_color ) ) return self::invalid();
            $result['catalogue_overlay_color'] = strtolower( $overlay_color );
        }
        if ( array_key_exists( 'catalogue_overlay_intensity', $payload ) ) {
            $overlay_intensity = $payload['catalogue_overlay_intensity'];
            if ( ! is_int( $overlay_intensity ) || $overlay_intensity < 0 || $overlay_intensity > 100 ) return self::invalid();
            $result['catalogue_overlay_intensity'] = $overlay_intensity;
        }
        foreach ( $boolean_fields as $field ) {
            if ( ! array_key_exists( $field, $payload ) ) continue;
            if ( ! is_bool( $payload[ $field ] ) ) return self::invalid();
            $result[ $field ] = $payload[ $field ];
        }
        if ( array_key_exists( 'catalogue_group_update', $payload ) ) {
            $update = $payload['catalogue_group_update'];
            if ( ! is_array( $update ) || count( $update ) !== 2
                || ! isset( $update['course_id'], $update['group'] )
                || ! is_int( $update['course_id'] ) || $update['course_id'] < 1
                || ! in_array( $update['group'], [ 'auto', 'current', 'past' ], true ) ) return self::invalid();
            $result['catalogue_group_update'] = $update;
        }
        if ( array_key_exists( 'partner_learning_collection_id', $payload ) ) {
            $collection_id = $payload['partner_learning_collection_id'];
            if ( null !== $collection_id && ( ! is_int( $collection_id ) || $collection_id <= 0 ) ) return self::invalid();
            $result['partner_learning_collection_id'] = $collection_id;
        }
        foreach ( $canary_fields as $field ) {
            if ( ! array_key_exists( $field, $payload ) ) continue;
            $ids = $payload[ $field ];
            if ( ! is_array( $ids ) || ! array_is_list( $ids ) || count( $ids ) > 1000 ) return self::invalid();
            foreach ( $ids as $id ) if ( ! is_int( $id ) || $id <= 0 ) return self::invalid();
            $result[ $field ] = array_values( array_unique( $ids ) );
        }
        return $result;
    }

    public static function validate_empty_payload( array $payload ) {
        return $payload === [] ? [] : self::invalid();
    }

    public static function preview_analytics_purge() {
        global $wpdb;
        if ( ! is_object( $wpdb ) ) return self::error( 'admin_command_unavailable', 'Analytics storage is unavailable.', 503 );
        $counts = [];
        foreach ( [ 'events', 'daily', 'search' ] as $suffix ) {
            $table = $wpdb->prefix . 'iarf_analytics_' . $suffix;
            $value = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
            if ( $value === null ) return self::error( 'admin_command_unavailable', 'Analytics storage is unavailable.', 503 );
            $counts[ $suffix ] = max( 0, (int) $value );
        }
        foreach ( [ 'audience_daily', 'audience_monthly', 'audience_markers' ] as $suffix ) {
            $table = $wpdb->prefix . 'iarf_' . $suffix;
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) continue;
            $value = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
            if ( $value === null ) return self::error( 'admin_command_unavailable', 'Analytics storage is unavailable.', 503 );
            $counts[ $suffix ] = max( 0, (int) $value );
        }
        return [
            'row_counts'   => $counts,
            'total_rows'   => array_sum( $counts ),
            'irreversible' => true,
        ];
    }

    private static function allow_keys( array $payload, array $allowed, $require_one = false ) {
        if ( $require_one && $payload === [] ) return self::invalid();
        return array_diff( array_keys( $payload ), $allowed ) === [] ? true : self::invalid();
    }

    private static function keys_differ( array $payload, array $required ) {
        $keys = array_keys( $payload );
        sort( $keys, SORT_STRING );
        sort( $required, SORT_STRING );
        return $keys !== $required;
    }

    private static function invalid() {
        return self::error( 'invalid_command_payload', 'The administrative command payload is invalid.', 400 );
    }

    private static function error( $code, $message, $status ) {
        return new WP_Error( (string) $code, (string) $message, [ 'status' => (int) $status ] );
    }
}

function iarf_admin_command_context_from_rest( $request ) {
    $nonce = is_object( $request ) && method_exists( $request, 'get_header' )
        ? (string) $request->get_header( 'x-wp-nonce' )
        : '';
    $idempotency_key = is_object( $request ) && method_exists( $request, 'get_header' )
        ? (string) $request->get_header( 'idempotency-key' )
        : '';
    return new IARF_Admin_Command_Context(
        function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
        'rest',
        function_exists( 'wp_verify_nonce' ) && wp_verify_nonce( $nonce, 'wp_rest' ) !== false,
        $idempotency_key,
        static function( $capability ) {
            return function_exists( 'current_user_can' ) && current_user_can( $capability );
        }
    );
}

function iarf_admin_command_context_from_admin_post( $nonce_verified, $idempotency_key ) {
    return new IARF_Admin_Command_Context(
        function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
        'admin_post',
        (bool) $nonce_verified,
        (string) $idempotency_key,
        static function( $capability ) {
            return function_exists( 'current_user_can' ) && current_user_can( $capability );
        }
    );
}

function iarf_dispatch_admin_rest_command( $command, $request, $payload = null ) {
    $bus = $GLOBALS['iarf_admin_command_bus'] ?? null;
    if ( ! $bus instanceof IARF_Admin_Command_Bus ) {
        return new WP_Error(
            'admin_command_unavailable',
            'The administrative command service is unavailable.',
            [ 'status' => 503 ]
        );
    }
    if ( $payload === null ) {
        $payload = is_object( $request ) && method_exists( $request, 'get_json_params' )
            ? $request->get_json_params()
            : null;
    }
    if ( $payload === null ) $payload = [];
    if ( ! is_array( $payload ) ) {
        return new WP_Error(
            'invalid_command_payload',
            'The administrative command payload is invalid.',
            [ 'status' => 400 ]
        );
    }
    $mode = $payload['_command_mode'] ?? 'execute';
    unset( $payload['_command_mode'] );
    if ( ! in_array( $mode, [ 'preview', 'execute' ], true ) ) {
        return new WP_Error(
            'invalid_command_payload',
            'The administrative command payload is invalid.',
            [ 'status' => 400 ]
        );
    }
    $context = iarf_admin_command_context_from_rest( $request );
    return $mode === 'preview'
        ? $bus->preview( $command, $payload, $context )
        : $bus->execute( $command, $payload, $context );
}

/**
 * Execute the fixed Partner Learning settings command for the authenticated
 * Network MCP transport. Authentication and the command name are derived from
 * the server, never from caller-controlled tool arguments.
 */
function iarf_dispatch_admin_mcp_lms_settings( array $payload, $idempotency_key ) {
    $oauth_authorized = class_exists( 'IARF_MCP_Connect_Adapter', false )
        && IARF_MCP_Connect_Adapter::instance()->authorize_admin_command();
    $application_password_uuid = null;
    if ( function_exists( 'rest_get_authenticated_app_password' ) ) {
        $application_password_uuid = rest_get_authenticated_app_password();
    } elseif ( ! empty( $GLOBALS['wp_rest_application_password_uuid'] ) ) {
        $application_password_uuid = $GLOBALS['wp_rest_application_password_uuid'];
    }

    if (
        ! function_exists( 'is_user_logged_in' )
        || ! is_user_logged_in()
        || ( ! $application_password_uuid && ! $oauth_authorized )
    ) {
        return new WP_Error(
            'iarf_mcp_authentication_required',
            'Authenticate with a WordPress Application Password.',
            [ 'status' => 401 ]
        );
    }

    $actor_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
    $is_admin = function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
    if ( function_exists( 'is_super_admin' ) ) $is_admin = $is_admin || is_super_admin( $actor_id );
    if ( $actor_id <= 0 || ! $is_admin ) {
        return new WP_Error(
            'iarf_mcp_admin_required',
            'The ' . iarf_network_short_name() . ' MCP server is currently restricted to administrators.',
            [ 'status' => 403 ]
        );
    }

    $enable_collection_id = array_key_exists( 'partner_learning_collection_id', $payload )
        ? (int) $payload['partner_learning_collection_id']
        : ( function_exists( 'get_option' ) ? (int) get_option( 'iarf_lms_partner_learning_collection_id', 0 ) : 0 );
    if ( ! empty( $payload['partner_learning_enabled'] ) && $enable_collection_id <= 0 ) {
        return new WP_Error(
            'iarf_mcp_partner_collection_required',
            'Configure a positive Library collection ID before enabling Partner Learning.',
            [ 'status' => 409 ]
        );
    }

    $bus = $GLOBALS['iarf_admin_command_bus'] ?? null;
    if ( ! $bus instanceof IARF_Admin_Command_Bus ) {
        return new WP_Error(
            'admin_command_unavailable',
            'The administrative command service is unavailable.',
            [ 'status' => 503 ]
        );
    }

    $context = new IARF_Admin_Command_Context(
        $actor_id,
        'mcp',
        true,
        (string) $idempotency_key,
        static function( $capability ) {
            return function_exists( 'current_user_can' ) && current_user_can( $capability );
        }
    );
    return $bus->execute( 'lms.settings.update', $payload, $context );
}
