<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/class-database-transaction-control.php';
require_once dirname( __DIR__ ) . '/localization/class-activity-translation-privacy.php';
require_once __DIR__ . '/class-personal-data-support.php';
require_once __DIR__ . '/class-profile-privacy.php';
require_once __DIR__ . '/class-media-privacy.php';
require_once __DIR__ . '/class-calendar-privacy.php';
require_once __DIR__ . '/class-session-register-privacy.php';
require_once __DIR__ . '/class-personal-data-register.php';
require_once __DIR__ . '/class-social-privacy.php';
require_once __DIR__ . '/class-privacy-adapters.php';

/**
 * WordPress-native export and erasure of the Network's member data. The records are listed in
 * config/personal-data-register.php and read through IARF_Personal_Data_Register. This class
 * registers the groups with WordPress and holds the handlers that need more than a table rule.
 */
final class IARF_Personal_Data_Lifecycle {
    public static function register_hooks() {
        IARF_Activity_Translation_Privacy::register_hooks();
        add_filter( 'wp_privacy_personal_data_exporters', [ __CLASS__, 'register_exporters' ] );
        add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'register_erasers' ] );
        add_filter( 'debug_information', [ __CLASS__, 'site_health_information' ] );
        add_action( 'admin_init', [ __CLASS__, 'add_privacy_policy_text' ] );
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
        add_action( 'delete_user', [ __CLASS__, 'erase_account_before_deletion' ], 2, 3 );

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            WP_CLI::add_command( 'iarf-network privacy-inventory', static function() {
                WP_CLI::line( wp_json_encode( self::inventory(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
            } );
        }
    }

    public static function register_exporters( $exporters ) {
        $network = iarf_network_name();
        $exporters['iarf-network-profile'] = [
            'exporter_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s settings and devices', 'iarf-network' ), $network ),
            'callback'               => self::group_callback( 'profile', 'export' ),
        ];
        $exporters['iarf-network-chat'] = [
            'exporter_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s chat', 'iarf-network' ), $network ),
            'callback'               => self::group_callback( 'chat', 'export' ),
        ];
        $exporters['iarf-network-reports'] = [
            'exporter_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s reports', 'iarf-network' ), $network ),
            'callback'               => self::group_callback( 'reports', 'export' ),
        ];
        $exporters['iarf-network-learning'] = [
            'exporter_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s learning', 'iarf-network' ), $network ),
            'callback'               => self::group_callback( 'learning', 'export' ),
        ];
        $exporters['iarf-network-collaboration'] = [
            'exporter_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s collaboration', 'iarf-network' ), $network ),
            'callback'               => self::group_callback( 'collaboration', 'export' ),
        ];
        $exporters['iarf-network-calendar'] = [
            'exporter_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s calendar and rosters', 'iarf-network' ), $network ),
            'callback'               => self::group_callback( 'calendar', 'export' ),
        ];
        $exporters['iarf-network-media'] = [
            'exporter_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s media', 'iarf-network' ), $network ),
            'callback'               => self::group_callback( 'media', 'export' ),
        ];
        $exporters['iarf-network-telemetry'] = [
            'exporter_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s delivery and analytics records', 'iarf-network' ), $network ),
            'callback'               => self::group_callback( 'telemetry', 'export' ),
        ];
        return $exporters;
    }

    public static function register_erasers( $erasers ) {
        $network = iarf_network_name();
        $erasers['iarf-network-social'] = [
            'eraser_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s friends, groups and private messages', 'iarf-network' ), $network ),
            'callback'             => self::group_callback( 'social', 'erase' ),
        ];
        $erasers['iarf-network-profile'] = [
            'eraser_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s settings and devices', 'iarf-network' ), $network ),
            'callback'             => self::group_callback( 'profile', 'erase' ),
        ];
        $erasers['iarf-network-chat'] = [
            'eraser_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s chat', 'iarf-network' ), $network ),
            'callback'             => self::group_callback( 'chat', 'erase' ),
        ];
        $erasers['iarf-network-reports'] = [
            'eraser_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s reports', 'iarf-network' ), $network ),
            'callback'             => self::group_callback( 'reports', 'erase' ),
        ];
        $erasers['iarf-network-learning'] = [
            'eraser_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s learning', 'iarf-network' ), $network ),
            'callback'             => self::group_callback( 'learning', 'erase' ),
        ];
        $erasers['iarf-network-collaboration'] = [
            'eraser_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s collaboration', 'iarf-network' ), $network ),
            'callback'             => self::group_callback( 'collaboration', 'erase' ),
        ];
        $erasers['iarf-network-calendar'] = [
            'eraser_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s calendar and rosters', 'iarf-network' ), $network ),
            'callback'             => self::group_callback( 'calendar', 'erase' ),
        ];
        $erasers['iarf-network-telemetry'] = [
            'eraser_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s delivery and analytics records', 'iarf-network' ), $network ),
            'callback'             => self::group_callback( 'telemetry', 'erase' ),
        ];
        $erasers['iarf-network-registration'] = [
            'eraser_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s sign-up records', 'iarf-network' ), $network ),
            'callback'             => self::group_callback( 'registration', 'erase' ),
        ];
        $erasers['iarf-network-groups'] = [
            'eraser_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s groups and group contacts', 'iarf-network' ), $network ),
            'callback'             => self::group_callback( 'groups', 'erase' ),
        ];
        $erasers['iarf-network-media'] = [
            'eraser_friendly_name' => sprintf( /* translators: %s: name of the network. */ __( '%s media attribution', 'iarf-network' ), $network ),
            'callback'             => self::group_callback( 'media', 'erase' ),
        ];
        return $erasers;
    }

    /** The WordPress callback of a group. WordPress passes the e-mail address and the page. */
    private static function group_callback( string $group, string $mode ): callable {
        if ( 'export' === $mode ) {
            return static fn( $email, $page = 1 ) => IARF_Personal_Data_Register::export_group( $group, (string) $email, (int) $page );
        }
        return static fn( $email, $page = 1 ) => IARF_Personal_Data_Register::erase_group( $group, (string) $email, (int) $page );
    }


    /**
     * Detaches the files the member sent in chats from their messages. It runs before the chat
     * messages lose their sender, so the media erasure can then remove a file that nothing else shows.
     */
    public static function drop_chat_attachments( int $user_id, string $email, int $page ): array {
        global $wpdb;
        unset( $email, $page );
        if ( $user_id <= 0 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        $references = $wpdb->prefix . 'iarf_media_references';
        $messages   = $wpdb->prefix . 'iarf_chat_messages';
        if ( ! IARF_Personal_Data_Support::table_exists( $references ) || ! IARF_Personal_Data_Support::table_exists( $messages ) ) {
            return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        }
        $count = $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$references} WHERE id IN (
                SELECT id FROM (
                    SELECT r.id FROM {$references} r
                    INNER JOIN {$messages} m ON m.id = r.reference_sub_id AND m.thread_id = r.reference_id
                    WHERE r.reference_type = 'chat_thread' AND r.role = 'message_attachment' AND m.sender_id = %d
                ) AS member_chat_attachments
            )",
            $user_id
        ) );
        if ( false === $count || '' !== (string) $wpdb->last_error ) {
            return IARF_Personal_Data_Support::erase_result( false, true, [ __( 'Files sent in chats could not be detached from their messages.', 'iarf-network' ) ], true );
        }
        return IARF_Personal_Data_Support::erase_result( $count > 0, false, [], true );
    }

    /**
     * Releases the files the member uploaded for assignments. The reference of each of the member's
     * attempts goes first; a file that nothing else holds is then removed. The artifact rows follow
     * with the attempts, and a file a post or another attempt still holds stays.
     */
    public static function release_assessment_files( int $user_id, string $email, int $page, bool $account = false ): array {
        global $wpdb;
        unset( $email, $page );
        if ( $user_id <= 0 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        $artifacts  = $wpdb->prefix . 'iarf_lms_assessment_artifacts';
        $attempts   = $wpdb->prefix . 'iarf_lms_assessment_attempts';
        $references = $wpdb->prefix . 'iarf_media_references';
        if ( ! IARF_Personal_Data_Support::table_exists( $artifacts ) || ! IARF_Personal_Data_Support::table_exists( $attempts ) ) {
            return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        }
        $objects = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT a.media_object_id FROM {$artifacts} a INNER JOIN {$attempts} t ON t.id = a.attempt_id WHERE t.user_id = %d AND a.media_object_id > 0",
            $user_id
        ) );
        if ( ! is_array( $objects ) || '' !== (string) $wpdb->last_error ) {
            return IARF_Personal_Data_Support::erase_result( false, true, [ __( 'Assignment files could not be read.', 'iarf-network' ) ], true );
        }

        $removed    = false;
        $kept       = false;
        $failed     = false;
        $texts      = null;
        $texts_read = false;
        foreach ( $objects as $object ) {
            $object_id = (int) $object;
            $dropped   = $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$references} WHERE object_id = %d AND reference_type = 'lms_course' AND role = 'assessment_submission' AND reference_sub_id IN (SELECT t.id FROM {$attempts} t WHERE t.user_id = %d)",
                $object_id,
                $user_id
            ) );
            $held   = IARF_Media_Registry::get_references( $object_id );
            $record = IARF_Media_Registry::get_object( $object_id );
            if ( [] === $held && is_array( $record ) ) {
                if ( ! $texts_read ) {
                    $texts      = IARF_Media_Privacy::files_named_in_texts( $user_id, $account );
                    $texts_read = true;
                }
                if ( IARF_Media_Privacy::named_in_texts( $record, $texts ) ) {
                    $kept = true;
                    continue;
                }
            }
            if ( false === $dropped || '' !== (string) $wpdb->last_error || ! is_array( $held ) ) {
                $failed = true;
                continue;
            }
            if ( [] !== $held ) {
                $kept = true;
                continue;
            }
            if ( IARF_Media_Object_Removal::remove( $object_id ) ) {
                $removed = true;
            } else {
                $failed = true;
            }
        }

        $messages = $failed ? [ __( 'Some assignment files could not be removed.', 'iarf-network' ) ] : [];
        return IARF_Personal_Data_Support::erase_result( $removed, $kept || $failed, $messages, true );
    }

    /**
     * Erases a deleted account's data before WordPress removes the user, by user id and by e-mail. It runs at priority 2,
     * after the media guard at priority 1, and it runs the same way from the app, wp-admin and WP-CLI. Media runs last, so
     * the other groups have dropped their references first. A group that cannot finish throws, and WordPress then keeps
     * the account, so no member data stays behind a deleted account.
     */
    public static function erase_account_before_deletion( $user_id, $reassign = null, $user = null ): void {
        unset( $reassign );
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) return;
        $account = $user instanceof WP_User ? $user : get_user_by( 'id', $user_id );
        $email   = $account ? (string) $account->user_email : '';

        $groups   = array_values( array_diff( IARF_Personal_Data_Register::group_names(), [ 'media' ] ) );
        $groups[] = 'media';
        $started  = microtime( true );
        foreach ( $groups as $group ) {
            do {
                $result = IARF_Personal_Data_Register::erase_member( $user_id, $email, $group, true );
                if ( ! empty( $result['failed'] ) ) {
                    throw new RuntimeException( __( 'Member data could not be erased, so the account was not deleted.', 'iarf-network' ) );
                }
                // A step that still has files to decide answers done = false. Its resume point is kept, so deleting the
                // account again continues where this stopped.
                if ( empty( $result['done'] ) && microtime( true ) - $started > 45 ) {
                    throw new RuntimeException( __( 'Member data is still being erased, so the account was not deleted. Delete the account again to continue.', 'iarf-network' ) );
                }
            } while ( empty( $result['done'] ) );
        }
    }

    /** Enrolments, with the title of their course. */
    public static function export_enrollments( int $user_id, string $email, int $page ): array {
        global $wpdb;
        unset( $email );
        $table        = $wpdb->prefix . 'iarf_lms_enrollment';
        $course_table = $wpdb->prefix . 'iarf_lms_courses';
        if ( $user_id <= 0 || ! IARF_Personal_Data_Support::table_exists( $table ) ) return IARF_Personal_Data_Support::export_result( [], true );
        $has_courses = IARF_Personal_Data_Support::table_exists( $course_table );
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT e.id, e.course_id, e.status, e.progress, e.date_enrolled'
            . ( $has_courses ? ', c.title AS course_title' : '' )
            . " FROM {$table} e"
            . ( $has_courses ? " LEFT JOIN {$course_table} c ON c.id = e.course_id" : '' )
            . ' WHERE e.user_id = %d ORDER BY e.id ASC LIMIT %d OFFSET %d',
            $user_id,
            IARF_Personal_Data_Register::PAGE_SIZE,
            ( max( 1, $page ) - 1 ) * IARF_Personal_Data_Register::PAGE_SIZE
        ), ARRAY_A );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) throw new RuntimeException( 'Enrolments could not be read.' );
        $items = [];
        $done  = true;
        IARF_Personal_Data_Support::append_export_rows( $items, $done, $rows, 'iarf-network-learning', iarf_network_name() . ' learning records', 'learning-enrollment-' );
        return IARF_Personal_Data_Support::export_result( $items, $done );
    }

    /** Participation in anonymous activity polls. The fact is listed; the ballot choice is not linked to it. */
    public static function export_activity_poll_tracking( int $user_id, string $email, int $page ): array {
        global $wpdb;
        unset( $email );
        $tracking = $wpdb->prefix . 'iarf_activity_poll_tracking';
        if ( $user_id <= 0 || ! IARF_Personal_Data_Support::table_exists( $tracking ) ) return IARF_Personal_Data_Support::export_result( [], true );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT poll_id FROM {$tracking} WHERE user_id = %d ORDER BY poll_id ASC LIMIT %d OFFSET %d",
            $user_id,
            IARF_Personal_Data_Register::PAGE_SIZE,
            ( max( 1, $page ) - 1 ) * IARF_Personal_Data_Register::PAGE_SIZE
        ), ARRAY_A );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) throw new RuntimeException( 'Poll participation could not be read.' );
        $items = [];
        foreach ( $rows as $row ) {
            $poll_id = (int) ( $row['poll_id'] ?? 0 );
            $items[] = IARF_Personal_Data_Support::item(
                'iarf-network-collaboration',
                iarf_network_name() . ' collaboration',
                'activity-poll-participation-' . $poll_id,
                [
                    IARF_Personal_Data_Support::datum( 'Record type', 'Anonymous activity poll participation' ),
                    IARF_Personal_Data_Support::datum( 'Poll ID', $poll_id ),
                    IARF_Personal_Data_Support::datum( 'Ballot choice', 'Not linked to this participation record.' ),
                ]
            );
        }
        return IARF_Personal_Data_Support::export_result( $items, count( $rows ) < IARF_Personal_Data_Register::PAGE_SIZE );
    }

    /** Private meetings the member is invited to, with the title and time of each meeting. */
    public static function export_personal_meeting_invitations( int $user_id, string $email, int $page ): array {
        global $wpdb;
        unset( $email );
        $participants = $wpdb->prefix . 'iarf_personal_meeting_participants';
        $meetings     = $wpdb->prefix . 'iarf_personal_meetings';
        if ( $user_id <= 0 || ! IARF_Personal_Data_Support::table_exists( $participants ) || ! IARF_Personal_Data_Support::table_exists( $meetings ) ) {
            return IARF_Personal_Data_Support::export_result( [], true );
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.id, p.meeting_id, p.role, p.status, p.created_at, p.updated_at,
                    m.title AS meeting_title, m.start_at, m.timezone
             FROM {$participants} p
             INNER JOIN {$meetings} m ON m.id = p.meeting_id
             WHERE p.user_id = %d ORDER BY p.id ASC LIMIT %d OFFSET %d",
            $user_id,
            IARF_Personal_Data_Register::PAGE_SIZE,
            ( max( 1, $page ) - 1 ) * IARF_Personal_Data_Register::PAGE_SIZE
        ), ARRAY_A );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) throw new RuntimeException( 'Private meeting invitations could not be read.' );
        $items = [];
        $done  = true;
        IARF_Personal_Data_Support::append_export_rows( $items, $done, $rows, 'iarf-network-collaboration', 'Private meeting invitations', 'personal-meeting-invitation-' );
        return IARF_Personal_Data_Support::export_result( $items, $done );
    }

    /**
     * The private meetings the member owns. Each goes through the meeting service, which also
     * removes or queues the provider meeting. Participants and links are erased by the register.
     */
    public static function erase_personal_meetings( int $user_id, string $email, int $page ): array {
        global $wpdb;
        unset( $email );
        $meetings = $wpdb->prefix . 'iarf_personal_meetings';
        if ( $user_id <= 0 || $page > 1 || ! IARF_Personal_Data_Support::table_exists( $meetings ) ) {
            return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        }
        $owned_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM {$meetings} WHERE owner_user_id = %d",
            $user_id
        ) ) );
        $removed   = false;
        $retained  = false;
        $pending   = false;
        $failed    = false;
        foreach ( $owned_ids as $meeting_id ) {
            $deleted = class_exists( 'IARF_Personal_Meetings_Service' )
                ? ( new IARF_Personal_Meetings_Service() )->delete( $meeting_id, $user_id )
                : new WP_Error( 'personal_meeting_cleanup_unavailable', 'Private meeting cleanup is unavailable.' );
            if ( is_wp_error( $deleted ) ) {
                $failed   = true;
                $retained = true;
                continue;
            }
            $removed = true;
            $pending = ( is_array( $deleted ) && ! empty( $deleted['zoom_cleanup_pending'] ) ) || $pending;
        }
        $messages = [];
        if ( $pending ) $messages[] = 'Generated Zoom meetings were queued for retryable provider deletion after their private meeting records were erased.';
        if ( $failed ) $messages[] = 'At least one private meeting was retained because provider cleanup could not be completed or durably queued; an administrator must retry erasure.';
        return IARF_Personal_Data_Support::erase_result( $removed, $retained, $messages, true );
    }

    /** Translation-work notification state kept for the member. */
    public static function erase_translation_notifications( int $user_id, string $email, int $page ): array {
        unset( $email );
        if ( $user_id <= 0 || $page > 1 || ! class_exists( 'IARF_Translation_Work_Notifications' ) ) {
            return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        }
        $removed = IARF_Translation_Work_Notifications::erase_member_meta( $user_id ) > 0;
        return IARF_Personal_Data_Support::erase_result( $removed, false, [], true );
    }

    public static function register_routes() {
        register_rest_route( 'iarf/v1', '/privacy/status', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ __CLASS__, 'rest_status' ],
            'permission_callback' => 'is_user_logged_in',
        ] );
        register_rest_route( 'iarf/v1', '/privacy/requests', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'rest_create_request' ],
            'permission_callback' => 'is_user_logged_in',
            'args'                => [
                'action' => [
                    'required'          => true,
                    'type'              => 'string',
                    'enum'              => [ 'export', 'erase' ],
                    'sanitize_callback' => 'sanitize_key',
                ],
                // Sends the confirmation email again for a request still waiting for its confirmation.
                'resend' => [
                    'required' => false,
                    'type'     => 'boolean',
                    'default'  => false,
                ],
            ],
        ] );
    }

    /** WordPress shows this text in its privacy guide, which the site's administrator publishes as the privacy policy. */
    public static function add_privacy_policy_text() {
        if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
            return;
        }
        wp_add_privacy_policy_content( iarf_network_name(), wp_kses_post( self::privacy_policy_text() ) );
    }

    /** Drawn from the personal data register: every entry that says what it is kept for, grouped by group. */
    public static function privacy_policy_text(): string {
        $html = '<p>' . sprintf( /* translators: %s: name of the Network. */ esc_html__( 'The %s keeps the information below about members. Each item says what it is kept for.', 'iarf-network' ), esc_html( iarf_network_name() ) ) . '</p>';
        foreach ( IARF_Personal_Data_Register::group_names() as $group ) {
            $items = '';
            foreach ( IARF_Personal_Data_Register::group_entries( $group ) as $entry ) {
                if ( ! isset( $entry['why'] ) ) {
                    continue;
                }
                $label = $entry['export']['label'] ?? $entry['name'];
                $items .= '<li>' . esc_html( $label ) . ': ' . esc_html( $entry['why'] ) . '</li>';
            }
            if ( '' !== $items ) {
                $html .= '<h3>' . esc_html( ucfirst( $group ) ) . '</h3><ul>' . $items . '</ul>';
            }
        }
        return $html;
    }

    public static function rest_status() {
        $user = wp_get_current_user();
        return rest_ensure_response( [
            'requests'  => self::requests_for_email( $user->user_email ),
            'privacy_policy_url' => get_privacy_policy_url(),
            'inventory' => array_values( self::inventory() ),
            'admin_url' => current_user_can( 'manage_options' ) ? admin_url( 'tools.php?page=export_personal_data' ) : '',
        ] );
    }

    public static function rest_create_request( $request ) {
        $limited = function_exists( 'iarf_rate_limit_current_user' )
            ? iarf_rate_limit_current_user( 'privacy_request', 3, DAY_IN_SECONDS )
            : false;
        if ( is_wp_error( $limited ) ) return $limited;

        $action = $request->get_param( 'action' ) === 'erase' ? 'remove_personal_data' : 'export_personal_data';
        $user = wp_get_current_user();
        foreach ( self::requests_for_email( $user->user_email ) as $existing ) {
            if (
                $existing['action_name'] === $action
                && in_array( $existing['status'], [ 'request-pending', 'request-confirmed' ], true )
            ) {
                if ( $request->get_param( 'resend' ) && 'request-pending' === $existing['status'] ) {
                    $sent = wp_send_user_request( $existing['id'] );
                    if ( is_wp_error( $sent ) ) return $sent;
                    return rest_ensure_response( [ 'created' => false, 'sent' => true, 'request' => $existing ] );
                }
                return rest_ensure_response( [ 'created' => false, 'sent' => false, 'request' => $existing ] );
            }
        }

        $request_id = wp_create_user_request( $user->user_email, $action, [
            'source'  => 'iarf-network-self-service',
            'user_id' => $user->ID,
        ] );
        if ( is_wp_error( $request_id ) ) return $request_id;
        $sent = wp_send_user_request( $request_id );
        if ( is_wp_error( $sent ) ) return $sent;

        return new WP_REST_Response( [
            'created' => true,
            'sent'    => true,
            'request' => self::request_projection( get_post( $request_id ) ),
        ], 201 );
    }

    public static function inventory() {
        $network = iarf_network_name();
        $items = [
            'network-profile' => [
                'data_class' => 'Account settings, bookmarks, preferences, push devices, profile fields and biography',
                'owner' => $network,
                'export' => 'Implemented',
                'erase' => 'Preferences, devices, profile fields other than the name, biography and visibility settings deleted; the name and access-control status retained',
                'retention' => 'Account security state lifetime; push devices are pruned after 180 inactive days',
            ],
            'network-activity-translations' => [
                'data_class' => 'Activity and event translation attribution, languages, revision/workflow metadata, shared working/active translated text, readers\' translation suggestions (suggested text, note, who suggested or decided), and operator-owned run/batch journals; journals store IDs, hashes, references and outcomes without copied source or context payloads, except that an open check run keeps copies of the public feed texts it tests until the run is answered, cancelled, or left untouched for 14 days',
                'owner' => $network,
                'export' => 'Metadata only for requester attribution and own run status/counts/timestamps; the requester\'s own suggestions with the text and note they wrote; no private source, context, shared translated HTML or lease credentials',
                'erase' => 'Operator runs and batches deleted; matching numeric actor attribution anonymized in activity and event translations, hand-in and return records included (a return note goes with its name); the requester\'s suggestions deleted and their decisions unattributed; translations of requester-authored native activity removed before native source erasure; suggestions on a deleted post removed with it; other shared translated text retained',
                'retention' => 'Shared translated text for source-content lifetime; suggestions until their author erases them or the post is deleted; operator journals until explicit owner erasure; a check run untouched for 14 days is cancelled by the daily clean-up, which ends its copies of post text; confirmed source deletion removes indexed target translations',
            ],
            'network-chat' => [
                'data_class' => 'Custom chat messages and participation',
                'owner' => $network,
                'export' => 'Implemented',
                'erase' => 'Content and attribution erased; thread structure retained',
                'retention' => 'Conversation lifetime',
            ],
            'network-learning' => [
                'data_class' => 'Enrolment, progress, contribution attribution',
                'owner' => $network . ' LMS',
                'export' => 'Implemented',
                'erase' => 'Enrolment deleted; published shared work anonymized',
                'retention' => 'Enrolment, progress and watch totals for course lifetime; raw player events 90 days by default (configurable with a 30-day minimum, or retained indefinitely when set to 0)',
            ],
            'network-collaboration' => [
                'data_class' => 'Meetings, artifacts, polls and responses',
                'owner' => $network,
                'export' => 'Implemented',
                'erase' => 'Identity erased; shared operational records retained',
                'retention' => 'Group/workspace lifetime',
            ],
            'network-calendar' => [
                'data_class' => 'Saved events and views, timezone, event authorship/access, subscriptions, reminders, notifications and roster participation',
                'owner' => $network . ' Events module',
                'export' => 'Implemented',
                'erase' => 'Preferences and delivery records deleted; shared event/roster structure retained with attribution removed',
                'retention' => 'Saved preferences/account lifetime; personal reminder rows until delivery, removal or erasure; delivery ledger 30–180 days; shared records for event/group lifetime',
            ],
            'network-media' => [
                'data_class' => 'Uploaded media objects, references and profile photo',
                'owner' => $network . ' media registry',
                'export' => 'Implemented',
                'erase' => 'Attribution and original metadata anonymized; referenced object retained; profile photo deleted',
                'retention' => 'Referencing content lifetime',
            ],
            'network-telemetry' => [
                'data_class' => 'Analytics, delivery ledger, email reply capabilities',
                'owner' => $network,
                'export' => 'Implemented',
                'erase' => 'Delete',
                'retention' => 'Delivery ledger 30–180 days; raw analytics configurable 30–3650 days (default 90), or earlier erasure; daily activity per member 13 months then aggregate totals without a member; daily search terms 13 months; course audience totals never name a member, and the scrambled markers behind them go when the month ends; aggregate statistics retained separately',
            ],
            'wordpress-buddypress' => [
                'data_class' => 'Core account, profile, activity, messages and notifications',
                'owner' => 'WordPress/BuddyPress',
                'export' => 'Native provider',
                'erase' => 'Native provider',
                'retention' => 'Core/site policy',
            ],
            'free-library' => [
                'data_class' => 'Library submissions, translations and reviewer records',
                'owner' => ( function_exists( 'free_library_product_name' ) ? free_library_product_name() : 'Carlina Library' ),
                'export' => 'Plugin owner boundary',
                'erase' => 'Published attribution policy owned by the Library',
                'retention' => 'Publication/legal record policy',
            ],
            'tours-tasks' => [
                'data_class' => 'Community-tour and task records',
                'owner' => 'Community Tours / Pandatask plugins',
                'export' => 'Plugin owner boundary',
                'erase' => 'Shared-record policy owned by each plugin',
                'retention' => 'Owning workspace policy',
            ],
        ];
        /**
         * Filters the register of personal data the site holds, so that plugins can add their own entries. Each entry
         * gives its data class, its owner and how it is exported, erased and retained.
         */
        return apply_filters( 'iarf_personal_data_inventory', $items );
    }

    public static function site_health_information( $info ) {
        $fields = [];
        foreach ( self::inventory() as $key => $item ) {
            $fields[ sanitize_key( $key ) ] = [
                'label' => $item['data_class'],
                'value' => sprintf( '%s: export %s; erase %s', $item['owner'], $item['export'], $item['erase'] ),
            ];
        }
        $info['iarf-personal-data'] = [
            'label'  => sprintf( /* translators: %s: short name of the organisation. */ __( '%s personal data lifecycle', 'iarf-network' ), iarf_network_short_name() ),
            'fields' => $fields,
        ];
        return $info;
    }

    private static function requests_for_email( $email ) {
        global $wpdb;
        $posts = $wpdb->get_results( $wpdb->prepare(
            "SELECT ID, post_name, post_status, post_date_gmt, post_modified_gmt
             FROM {$wpdb->posts}
             WHERE post_type = 'user_request' AND post_title = %s
             ORDER BY ID DESC LIMIT 20",
            (string) $email
        ) );
        return array_map( [ __CLASS__, 'request_projection' ], $posts ?: [] );
    }

    private static function request_projection( $post ) {
        return [
            'id'          => (int) ( $post->ID ?? 0 ),
            'action_name' => (string) ( $post->post_name ?? '' ),
            'status'      => (string) ( $post->post_status ?? '' ),
            'created_at'  => (string) ( $post->post_date_gmt ?? '' ),
            'updated_at'  => (string) ( $post->post_modified_gmt ?? '' ),
        ];
    }

}
