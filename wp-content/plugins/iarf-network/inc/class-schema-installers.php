<?php
if ( ! defined( 'ABSPATH' ) ) exit;

// The session register store is outside the plugin autoloader's paths, so the self-starting entry below can name it.
require_once __DIR__ . '/lms/register/class-session-register-store.php';

/**
 * The registry of the network's database modules. IARF_Schema_Migrator runs them: on
 * activation, on a new site of a network, after an update on an ordinary request, from the
 * wp-admin button and by `wp iarf-network upgrade`.
 *
 * Installers only create and add; none drops, renames or rewrites. Each one keeps its own
 * readiness check. A site that manages its tables itself (IARF_NETWORK_SCHEMA_MANAGED, or
 * IARF_EMAIL_SCHEMA_MANAGED, which came first) keeps the manual commands, so nothing changes
 * there by itself. A failing installer is logged once for that run, and the others still run.
 */
final class IARF_Schema_Installers {
    /** Bump when an installer is added or changed, so each site runs the update set once more. */
    const VERSION = '1.0.8';
    const OPTION = 'iarf_network_schema_version';
    /** Either one says that the owner runs the migration commands by hand. */
    const MANAGED_CONSTANTS = [ 'IARF_NETWORK_SCHEMA_MANAGED', IARF_Email_Schema::MANAGED_CONSTANT ];

    public static function register_hooks(): void {
        add_action( 'init', static function (): void { self::maybe_update(); }, 4 );
        add_action( 'wp_initialize_site', [ __CLASS__, 'initialize_site' ], 20 );
        add_filter( 'site_status_tests', [ __CLASS__, 'add_site_health_test' ] );
        IARF_Schema_Migrator::register_hooks();
    }

    /**
     * Once per version, when this site's stored version is older than VERSION, the update set runs. It steps only the
     * modules that are not current, and only those that take one small step; the rest run from activation, the
     * upgrade button or the command, so a page load never runs a long installation.
     */
    public static function maybe_update(): bool {
        if ( version_compare( (string) get_option( self::OPTION, '0.0.0' ), self::VERSION, '>=' ) ) {
            return false;
        }
        // Flags only, no table: a managed site gets the switch too, as its stored version needs it to answer without a query.
        IARF_Schema_Version::autoload_options();
        // The meeting derivative queue is retired: its option goes once it holds nothing, and stays while it does.
        if ( class_exists( 'IARF_Meeting_Artifact_Media_Service', false ) ) {
            IARF_Meeting_Artifact_Media_Service::retire_derivative_queue();
        }
        // The recurring jobs are asked again after an update, so a changed schedule takes effect on the next request.
        IARF_Recurring_Job_Check::forget_all();
        self::run( 'update' );
        return true;
    }

    /** A new site of a network where the plugin is active everywhere. Elsewhere the site's own activation installs the tables. */
    public static function initialize_site( $site ): void {
        if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( ! is_plugin_active_for_network( plugin_basename( dirname( __DIR__ ) . '/iarf-network.php' ) ) ) {
            return;
        }
        switch_to_blog( (int) $site->id );
        try {
            self::run( 'site' );
        } finally {
            restore_current_blog();
        }
    }

    /**
     * @param string $trigger activate, site, update, button or command.
     * @return array<string,string> The status of each module that the trigger ran or considered.
     */
    public static function run( string $trigger ): array {
        $report = IARF_Schema_Migrator::run( $trigger );
        return array_map( static fn( array $module ): string => $module['status'], $report['modules'] );
    }

    /**
     * The installers, in the order they run. `triggers` says when each one runs; `manageable`
     * says whether a managed site runs its command by hand instead. `option` and `version` are
     * the stamp that says a module is current, and `tables` lists what it owns.
     *
     * @return array<string,array{source:string,triggers:string[],manageable:bool,install:callable,tables:callable,option:?string,version:mixed,current:?callable,blocking:bool,group:string}>
     */
    public static function installers(): array {
        $install_triggers = [ 'activate', 'site' ];
        $update_triggers  = [ 'activate', 'site', 'update' ];
        $self_starting    = [];
        foreach ( self::self_starting() as $source => $row ) {
            $self_starting[ $source ] = self::entry( $source, $install_triggers, false, [
                'install'  => static function () use ( $row ) {
                    // Some of these answer false for "already there", so only an error they return counts as a failure.
                    $outcome = call_user_func( $row['install'] );
                    return is_wp_error( $outcome ) ? $outcome : null;
                },
            ] + $row );
        }
        return $self_starting + [
            'translation_activity' => self::entry( 'inc/localization/class-activity-translation-schema.php', $install_triggers, false, [
                'install' => [ 'IARF_Activity_Translation_Schema', 'install' ],
                'tables'  => static fn(): array => array_values( IARF_Activity_Translation_Schema::tables( $GLOBALS['wpdb'] ) ),
                'option'  => 'iarf_activity_translations_schema_version',
                'version' => static fn() => IARF_Activity_Translation_Schema::VERSION,
                'group'   => __( 'Translations', 'iarf-network' ),
            ] ),
            'translation_content' => self::entry( 'inc/localization/class-content-translation-schema.php', $install_triggers, false, [
                'install' => [ 'IARF_Content_Translation_Schema', 'install' ],
                'tables'  => static fn(): array => array_values( IARF_Content_Translation_Schema::tables( $GLOBALS['wpdb'] ) ),
                'option'  => 'iarf_content_translations_schema_version',
                'version' => static fn() => IARF_Content_Translation_Schema::VERSION,
                'group'   => __( 'Translations', 'iarf-network' ),
            ] ),
            'profile' => self::entry( 'inc/profiles/class-registration-attempt-store.php', $install_triggers, false, [
                'install' => [ 'IARF_Profile_Manager_Module', 'install' ],
                'tables'  => static fn(): array => [ IARF_Registration_Attempt_Store::table() ],
                'option'  => 'iarf_registration_attempts_db_version',
                'version' => static fn() => IARF_Registration_Attempt_Store::db_version(),
                'group'   => __( 'Sign-in and registration', 'iarf-network' ),
            ] ),
            'email_suppression' => self::entry( 'inc/notifications/email/class-email-schema.php', $update_triggers, true, [
                'install' => [ 'IARF_Email_Schema', 'apply' ],
                // The table names carry the site's prefix only when the database object is passed.
                'tables'  => static fn(): array => [ IARF_Email_Schema::suppression_table( $GLOBALS['wpdb'] ), IARF_Email_Schema::token_table( $GLOBALS['wpdb'] ) ],
                'option'  => 'iarf_email_schema_version',
                'version' => static fn() => IARF_Email_Schema::VERSION,
                'group'   => __( 'Notifications and e-mail', 'iarf-network' ),
            ] ),
            'topic_index' => self::entry( 'inc/topic-index-core.php', $update_triggers, true, [
                'install' => 'iarf_topics_index_install',
                'tables'  => static fn(): array => [ $GLOBALS['wpdb']->prefix . 'iarf_topics_index' ],
                'option'  => 'iarf_topics_index_db_version',
                'version' => static fn() => IARF_TOPICS_INDEX_DB_VERSION,
                'group'   => __( 'Group pages and meetings', 'iarf-network' ),
            ] ),
            'personal_meetings' => self::entry( 'inc/personal-meetings-core.php', $update_triggers, true, [
                'install' => [ 'IARF_Personal_Meetings_Migration', 'install' ],
                'tables'  => static fn(): array => array_values( IARF_Personal_Meetings_Migration::tables() ),
                'option'  => 'iarf_personal_meetings_db_version',
                'version' => static fn() => IARF_Personal_Meetings_Migration::VERSION,
                'group'   => __( 'Personal meetings and calendar', 'iarf-network' ),
            ] ),
            'group_page_redirects' => self::entry( 'inc/group-page-redirects.php', $update_triggers, true, [
                'install' => [ 'IARF_Group_Page_Redirects', 'install_schema' ],
                'tables'  => static fn(): array => [ IARF_Group_Page_Redirects::table_name() ],
                'option'  => 'iarf_group_page_redirects_db_version',
                'version' => static fn() => IARF_Group_Page_Redirects::db_version(),
                'group'   => __( 'Group pages and meetings', 'iarf-network' ),
            ] ),
            // Also on a managed site: sign-in needs the table and its stored version after an update, and before the version check the first sign-in created the table on every site.
            'external_identities' => self::entry( 'inc/identity/class-external-identity-repository.php', $update_triggers, false, [
                'install' => static fn(): true|WP_Error => ( new IARF_External_Identity_Repository() )->install_schema(),
                'tables'  => static fn(): array => [ IARF_External_Identity_Repository::table_name() ],
                'option'  => 'iarf_external_identity_db_version',
                'version' => static fn() => IARF_External_Identity_Repository::SCHEMA_VERSION,
                'group'   => __( 'Sign-in and registration', 'iarf-network' ),
            ] ),
            'lms_base' => self::entry( 'inc/lms/helpers/lms-db-installer.php', $update_triggers, true, [
                'install' => [ self::class, 'install_lms_base' ],
                'tables'  => static fn(): array => [],
                'option'  => 'iarf_lms_db_version',
                'version' => static function (): string {
                    self::load_lms_installer();
                    return IARF_LMS_DB_Installer::db_version();
                },
                'current' => static function (): bool {
                    self::load_lms_installer();
                    return IARF_LMS_DB_Installer::schema_current();
                },
                'blocking' => true,
                'group'   => __( 'Learning', 'iarf-network' ),
            ] ),
            // One additive column with a stamp of its own. The course tables' own check never adds it.
            'lms_learner_note' => self::entry( 'inc/lms/helpers/lms-db-installer.php', $update_triggers, true, [
                'install' => static function () {
                    self::load_learner_note_command();
                    return ( new IARF_LMS_Learner_Note_Command() )->install();
                },
                'tables'  => static fn(): array => self::prefixed( 'iarf_lms_assessment_attempts' ),
                'option'  => 'iarf_lms_learner_note_schema_version',
                'version' => static function (): string {
                    self::load_learner_note_command();
                    return IARF_LMS_Learner_Note_Command::VERSION;
                },
                'group'   => __( 'Learning', 'iarf-network' ),
            ] ),
            // Not in the update set: it alters tables and records a progression version, which is too long for a page load.
            'course_structure' => self::entry( 'inc/lms/class-lms-course-structure-command.php', $install_triggers, true, [
                'install' => [ self::class, 'install_course_structure' ],
                'tables'  => static function (): array {
                    self::load_course_structure_schema();
                    return self::prefixed(
                        ...IARF_LMS_Course_Structure_Schema::PAGE_TABLES,
                        ...IARF_LMS_Course_Structure_Schema::TRANSLATION_TABLES,
                        ...IARF_LMS_Course_Structure_Schema::SECTION_TABLES
                    );
                },
                'option'  => 'iarf_lms_course_structure_schema_version',
                'version' => static function (): int {
                    self::load_course_structure_schema();
                    return IARF_LMS_Course_Structure_Schema::VERSION;
                },
                'group'   => __( 'Learning', 'iarf-network' ),
            ] ),
        ];
    }

    /** Creates the course tables of a new site and records their version; an existing site is left to its migration command. A failure is returned for the runner to report. */
    public static function install_lms_base() {
        // During activation the course module is not loaded yet.
        if ( ! class_exists( 'IARF_LMS_DB_Installer', false ) ) {
            require_once __DIR__ . '/lms/helpers/lms-db-installer.php';
        }
        if ( ! class_exists( 'IARF_LMS_Share_Link_Schema', false ) ) {
            require_once __DIR__ . '/lms/services/class-share-link-schema.php';
        }
        $result = IARF_LMS_DB_Installer::check_version();
        return is_wp_error( $result ) ? $result : true;
    }

    /** The course texts' command class is loaded only for WP-CLI; the runner needs its install method on the web too. */
    public static function install_course_structure() {
        if ( ! class_exists( 'IARF_LMS_Course_Structure_Command', false ) ) {
            require_once __DIR__ . '/lms/class-lms-course-structure-command.php';
        }
        return ( new IARF_LMS_Course_Structure_Command() )->install();
    }

    /** @return string[] Tables the installers own that are not in the database. */
    public static function missing_tables(): array {
        global $wpdb;
        $missing = [];
        foreach ( IARF_Schema_Migrator::modules() as $module ) {
            foreach ( $module['tables'] as $table ) {
                if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
                    $missing[] = $table;
                }
            }
        }
        return $missing;
    }

    public static function add_site_health_test( array $tests ): array {
        $tests['direct']['iarf_network_schema_tables'] = [
            'label' => /* translators: %s: name of the Network. */ sprintf( __( '%s tables', 'iarf-network' ), iarf_network_name() ),
            'test'  => [ __CLASS__, 'site_health_result' ],
        ];
        return $tests;
    }

    public static function site_health_result(): array {
        $missing = self::missing_tables();
        $ready   = [] === $missing;
        return [
            'label'       => $ready ? /* translators: %s: name of the Network. */ sprintf( __( 'The %s tables are in place', 'iarf-network' ), iarf_network_name() ) : /* translators: %s: name of the Network. */ sprintf( __( 'Some %s tables are missing', 'iarf-network' ), iarf_network_name() ),
            'status'      => $ready ? 'good' : 'critical',
            'badge'       => [ 'label' => iarf_network_name(), 'color' => $ready ? 'blue' : 'red' ],
            'description' => '<p>' . esc_html( $ready
                ? __( 'Every table the plugin needs is present.', 'iarf-network' )
                : sprintf( __( 'Missing tables: %s. Reactivate the plugin to create them. Sites that manage their schema by hand run their own migration command.', 'iarf-network' ), implode( ', ', $missing ) )
            ) . '</p>',
            'actions'     => '',
            'test'        => 'iarf_network_schema_tables',
        ];
    }

    /** @return array<string,array> The installers, after the `iarf_network_schema_installers` filter. */
    public static function registry(): array {
        /** @internal Seam that the schema tests use to replace the installers. */
        return apply_filters( 'iarf_network_schema_installers', self::installers() );
    }

    public static function managed(): bool {
        foreach ( self::MANAGED_CONSTANTS as $constant ) {
            if ( defined( $constant ) && constant( $constant ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The self-starting installers, by source file: each checks its own version on a request, and each runs on
     * activation and on a new site. Nothing in these rows loads a class; the tables and versions are read when asked.
     *
     * @return array<string,array{install:string|array,option:string,version:callable,tables:callable,group:string}>
     */
    public static function self_starting(): array {
        return [
            'inc/analytics-core.php' => [
                'install' => 'iarf_analytics_ensure_schema',
                'option'  => 'iarf_analytics_db_version',
                'version' => static fn() => IARF_ANALYTICS_DB_VERSION,
                'tables'  => static fn(): array => iarf_analytics_tables(),
                'group'   => __( 'Analytics and audience', 'iarf-network' ),
            ],
            'inc/audience/class-audience-schema.php' => [
                'install' => [ 'IARF_Audience_Schema', 'maybe_install' ],
                'option'  => 'iarf_audience_db_version',
                'version' => static fn() => IARF_Audience_Schema::VERSION,
                'tables'  => static fn(): array => [ IARF_Audience_Schema::table( 'daily' ), IARF_Audience_Schema::table( 'monthly' ), IARF_Audience_Schema::table( 'markers' ) ],
                'group'   => __( 'Analytics and audience', 'iarf-network' ),
            ],
            'inc/chat-core.php' => [
                'install' => 'iarf_chat_ensure_schema',
                'option'  => 'iarf_chat_db_version',
                'version' => static fn() => IARF_CHAT_DB_VERSION,
                'tables'  => static fn(): array => self::prefixed( 'iarf_chat_threads', 'iarf_chat_participants', 'iarf_chat_messages' ),
                'group'   => __( 'Chat', 'iarf-network' ),
            ],
            'inc/contacts/class-group-contacts-schema.php' => [
                'install' => [ 'IARF_Group_Contacts_Schema', 'maybe_install' ],
                'option'  => 'iarf_group_contacts_db_version',
                'version' => static fn() => IARF_Group_Contacts_Schema::DB_VERSION,
                'tables'  => static fn(): array => array_values( IARF_Group_Contacts_Schema::tables() ),
                'group'   => __( 'Group pages and meetings', 'iarf-network' ),
            ],
            'inc/group-hierarchy-core.php' => [
                'install' => 'iarf_group_hierarchy_ensure_schema',
                'option'  => 'iarf_group_hierarchy_db_version',
                'version' => static fn() => IARF_GROUP_HIERARCHY_DB_VERSION,
                'tables'  => static fn(): array => [ iarf_group_hierarchy_grants_table(), iarf_group_hierarchy_edges_table() ],
                'group'   => __( 'Group pages and meetings', 'iarf-network' ),
            ],
            'inc/integrations/class-email-reply-capability-store.php' => [
                'install' => 'iarf_install_email_reply_capability_schema',
                'option'  => 'iarf_email_reply_capability_db_version',
                'version' => static fn() => IARF_EMAIL_REPLY_CAPABILITY_DB_VERSION,
                'tables'  => static fn(): array => [ iarf_email_reply_capability_table() ],
                'group'   => __( 'Notifications and e-mail', 'iarf-network' ),
            ],
            'inc/integrations/class-webhook-event-store.php' => [
                'install' => 'iarf_install_webhook_event_schema',
                'option'  => 'iarf_webhook_event_db_version',
                'version' => static fn() => IARF_WEBHOOK_EVENT_DB_VERSION,
                'tables'  => static fn(): array => [ iarf_webhook_event_table() ],
                'group'   => __( 'Notifications and e-mail', 'iarf-network' ),
            ],
            'inc/media-core.php' => [
                'install' => 'iarf_network_media_ensure_schema',
                'option'  => 'iarf_network_media_db_version',
                'version' => static fn() => IARF_NETWORK_MEDIA_DB_VERSION,
                'tables'  => static fn(): array => iarf_network_media_tables(),
                'group'   => __( 'Media', 'iarf-network' ),
            ],
            'inc/meetings-core.php' => [
                'install' => 'iarf_group_meetings_install',
                'option'  => 'iarf_group_meetings_db_version',
                'version' => static fn() => IARF_GROUP_MEETINGS_DB_VERSION,
                'tables'  => static fn(): array => self::prefixed( 'iarf_group_meetings', 'iarf_group_meeting_artifacts', 'iarf_group_meeting_participants', 'iarf_group_meeting_types' ),
                'group'   => __( 'Group pages and meetings', 'iarf-network' ),
            ],
            'inc/notifications/delivery.php' => [
                'install' => 'iarf_notification_install_delivery_schema',
                'option'  => 'iarf_notification_delivery_db_version',
                'version' => static fn() => IARF_NOTIFICATION_DELIVERY_DB_VERSION,
                'tables'  => static fn(): array => [ iarf_notification_delivery_table() ],
                'group'   => __( 'Notifications and e-mail', 'iarf-network' ),
            ],
            'inc/polls-core.php' => [
                'install' => 'iarf_polls_install',
                'option'  => 'iarf_activity_polls_db_version',
                'version' => static fn() => IARF_ACTIVITY_POLLS_DB_VERSION,
                'tables'  => static fn(): array => self::prefixed( 'iarf_activity_polls', 'iarf_activity_poll_options', 'iarf_activity_poll_votes', 'iarf_activity_poll_tracking', 'iarf_poll_completion_outbox', 'iarf_poll_responses', 'iarf_polls', 'iarf_scheduling_poll_response_events' ),
                'group'   => __( 'Activity polls', 'iarf-network' ),
            ],
            'inc/services/class-meeting-creation-operation-store.php' => [
                'install' => [ 'IARF_Meeting_Creation_Operation_Store', 'install_schema' ],
                'option'  => 'iarf_meeting_creation_operations_db_version',
                'version' => static fn() => IARF_Meeting_Creation_Operation_Store::DB_VERSION,
                'tables'  => static fn(): array => [ IARF_Meeting_Creation_Operation_Store::table() ],
                'group'   => __( 'Group pages and meetings', 'iarf-network' ),
            ],
            'inc/services/class-meeting-draft-store.php' => [
                'install' => [ 'IARF_Meeting_Draft_Store', 'install_schema' ],
                'option'  => 'iarf_meeting_drafts_db_version',
                'version' => static fn() => IARF_Meeting_Draft_Store::DB_VERSION,
                'tables'  => static fn(): array => [ IARF_Meeting_Draft_Store::table() ],
                'group'   => __( 'Group pages and meetings', 'iarf-network' ),
            ],
            'inc/services/class-meeting-reminder-service.php' => [
                'install' => [ 'IARF_Meeting_Reminder_Service', 'install_schema' ],
                'option'  => 'iarf_meeting_reminder_db_version',
                'version' => static fn() => IARF_Meeting_Reminder_Service::DB_VERSION,
                'tables'  => static fn(): array => [ IARF_Meeting_Reminder_Service::table() ],
                'group'   => __( 'Group pages and meetings', 'iarf-network' ),
            ],
            'inc/services/class-personal-calendar-event-service.php' => [
                'install' => [ 'IARF_Personal_Calendar_Event_Service', 'install_schema' ],
                'option'  => 'iarf_personal_calendar_event_db_version',
                'version' => static fn() => IARF_Personal_Calendar_Event_Service::DB_VERSION,
                'tables'  => static fn(): array => [ IARF_Personal_Calendar_Event_Service::table() ],
                'group'   => __( 'Personal meetings and calendar', 'iarf-network' ),
            ],
            'inc/services/class-attendance-reply-store.php' => [
                'install' => [ 'IARF_Attendance_Reply_Store', 'install_schema' ],
                'option'  => 'iarf_attendance_replies_db_version',
                'version' => static fn() => IARF_Attendance_Reply_Store::DB_VERSION,
                'tables'  => static fn(): array => [ IARF_Attendance_Reply_Store::table() ],
                'group'   => __( 'Group pages and meetings', 'iarf-network' ),
            ],
            'inc/lms/register/class-session-register-store.php' => [
                'install' => [ 'IARF_LMS_Session_Register_Store', 'install_schema' ],
                'option'  => 'iarf_lms_session_register_db_version',
                'version' => static fn() => IARF_LMS_Session_Register_Store::DB_VERSION,
                'tables'  => static fn(): array => [ IARF_LMS_Session_Register_Store::registers_table(), IARF_LMS_Session_Register_Store::marks_table() ],
                'group'   => __( 'Learning', 'iarf-network' ),
            ],
            'inc/moderation/class-report-store.php' => [
                'install' => [ 'IARF_Report_Store', 'install_schema' ],
                'option'  => 'iarf_reports_db_version',
                'version' => static fn() => IARF_Report_Store::DB_VERSION,
                'tables'  => static fn(): array => [ IARF_Report_Store::table() ],
                'group'   => __( 'Reports and moderation', 'iarf-network' ),
            ],
            'inc/services/class-personal-calendar-reminder-service.php' => [
                'install' => [ 'IARF_Personal_Calendar_Reminder_Service', 'install_schema' ],
                'option'  => 'iarf_personal_calendar_reminder_db_version',
                'version' => static fn() => IARF_Personal_Calendar_Reminder_Service::DB_VERSION,
                'tables'  => static fn(): array => [ IARF_Personal_Calendar_Reminder_Service::table() ],
                'group'   => __( 'Personal meetings and calendar', 'iarf-network' ),
            ],
            'inc/services/class-request-idempotency-store.php' => [
                'install' => [ 'IARF_Request_Idempotency_Store', 'install_schema' ],
                'option'  => 'iarf_request_idempotency_db_version',
                'version' => static fn() => IARF_Request_Idempotency_Store::DB_VERSION,
                'tables'  => static fn(): array => [ IARF_Request_Idempotency_Store::table() ],
                'group'   => __( 'Sign-in and registration', 'iarf-network' ),
            ],
            'inc/topic-access-core.php' => [
                'install' => 'iarf_topic_access_ensure_schema',
                'option'  => 'iarf_topic_access_db_version',
                'version' => static fn() => IARF_TOPIC_ACCESS_DB_VERSION,
                'tables'  => static fn(): array => [ iarf_topic_access_get_table_name() ],
                'group'   => __( 'Group pages and meetings', 'iarf-network' ),
            ],
        ];
    }

    /**
     * One module of the registry. A row's `install` is the step; the rest of the row describes the module.
     *
     * @param string[] $triggers
     * @param array<string,mixed> $row
     */
    private static function entry( string $source, array $triggers, bool $manageable, array $row ): array {
        return [
            'source'     => $source,
            'triggers'   => $triggers,
            'manageable' => $manageable,
            'install'    => $row['install'],
            'tables'     => $row['tables'] ?? [],
            'option'     => $row['option'] ?? null,
            'version'    => $row['version'] ?? null,
            'current'    => $row['current'] ?? null,
            'blocking'   => (bool) ( $row['blocking'] ?? false ),
            'group'      => (string) ( $row['group'] ?? '' ),
        ];
    }

    /** @return string[] The site's tables with its prefix. */
    private static function prefixed( string ...$suffixes ): array {
        global $wpdb;
        return array_map( static fn( string $suffix ): string => (string) $wpdb->prefix . $suffix, $suffixes );
    }

    /** The course module's classes are not autoloaded; the schema runner loads them the first time it asks. */
    private static function load_lms_installer(): void {
        if ( ! class_exists( 'IARF_LMS_DB_Installer', false ) ) {
            require_once __DIR__ . '/lms/helpers/lms-db-installer.php';
        }
    }

    /** The command's class is loaded only for WP-CLI; the runner uses its install method on the web too. */
    private static function load_learner_note_command(): void {
        if ( ! class_exists( 'IARF_LMS_Learner_Note_Command', false ) ) {
            require_once __DIR__ . '/lms/class-lms-learner-note-command.php';
        }
    }

    private static function load_course_structure_schema(): void {
        if ( ! class_exists( 'IARF_LMS_Course_Structure_Schema', false ) ) {
            require_once __DIR__ . '/lms/services/class-course-structure-schema.php';
        }
    }
}
