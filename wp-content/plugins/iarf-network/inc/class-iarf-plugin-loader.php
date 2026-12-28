<?php
/**
 * Main Plugin Loader / Bootstrap
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Plugin_Loader {
    
    private static $instance = null;

    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->load_dependencies();
        $this->init_hooks();
    }

    private function load_dependencies() {
        $base = plugin_dir_path( dirname( __FILE__ ) );
        
        // Load Composer
        if ( file_exists( $base . 'vendor/autoload.php' ) ) {
            require_once $base . 'vendor/autoload.php';
        }
        if ( file_exists( $base . 'vendor/woocommerce/action-scheduler/action-scheduler.php' ) ) {
            require_once $base . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
        }

        // Setup Autoloader for SOA Classes
        spl_autoload_register(function ($class) use ($base) {
            if (strpos($class, 'IARF_') !== 0) return;
            
            $class_name = substr($class, 5);
            $class_name = strtolower(str_replace('_', '-', $class_name));
            
            $paths = [
                $base . 'inc/api/class-' . $class_name . '.php',
                $base . 'inc/services/class-' . $class_name . '.php',
                $base . 'inc/profiles/class-' . $class_name . '.php',
                $base . 'inc/directory/class-' . $class_name . '.php',
                $base . 'inc/contacts/class-' . $class_name . '.php',
                $base . 'inc/profiles/choices/class-' . $class_name . '.php',
                $base . 'inc/profiles/rules/class-' . $class_name . '.php',
                $base . 'inc/profiles/forms/class-' . $class_name . '.php',
                $base . 'inc/identity/class-' . $class_name . '.php',
                $base . 'inc/mcp/class-' . $class_name . '.php',
                $base . 'inc/localization/class-' . $class_name . '.php',
                $base . 'inc/moderation/class-' . $class_name . '.php',
                $base . 'inc/admin/class-' . $class_name . '.php',
                $base . 'inc/class-' . $class_name . '.php'
            ];
            
            foreach ($paths as $path) {
                if (file_exists($path)) {
                    require_once $path;
                    return;
                }
            }
        });

        // The group contacts provider contract: the interface and its
        // registry share one file, which a provider looks for from the
        // registration action, so it is loaded here, not by the autoloader.
        require_once $base . 'inc/contacts/class-group-contacts-provider.php';

        // Central policy primitives and final REST enforcement load before
        // route/service registration. Their repository adapters perform I/O;
        // the policy kernel itself remains deterministic.
        foreach ( [
            'class-policy-action.php',
            'class-access-context.php',
            'class-resource-reference.php',
            'class-policy-decision.php',
            'class-policy-kernel.php',
            'class-route-policy-inventory.php',
            'class-cache-classification-matrix.php',
            'class-service-authentication-context.php',
            'class-policy-repository.php',
            'class-projection-registry.php',
            'class-rest-policy-enforcer.php',
            'class-socket-policy-adapter.php',
            'class-frontend-capability-projection.php',
        ] as $policy_file ) {
            require_once $base . 'inc/security/' . $policy_file;
        }
        // Suspension gates sign-in, mail, push and posts, so it loads with the policy files, before any request is served.
        require_once $base . 'inc/security/class-account-suspension.php';

        foreach ( [
            'class-secret-provider.php',
            'class-replay-store.php',
            'class-signed-request-verifier.php',
            'class-integration-gateway.php',
            'class-safe-http-client.php',
            'class-email-reply-capability-store.php',
            'class-webhook-event-store.php',
            'class-signed-webhook-framework.php',
            'pandatask-activity.php',
            'class-pandatask-work-provider.php',
            'class-pandatask-calendar-provider.php',
            'class-pandrator-settings.php',
            'class-pandrator-client.php',
        ] as $integration_file ) {
            require_once $base . 'inc/integrations/' . $integration_file;
        }
        require_once $base . 'inc/admin/class-admin-command-bus.php';
        require_once $base . 'inc/admin/class-admin-command-registry.php';
        $GLOBALS['iarf_integration_gateway'] = IARF_Integration_Gateway::default_gateway();
        $GLOBALS['iarf_safe_http_client'] = new IARF_Safe_HTTP_Client();
        $GLOBALS['iarf_email_reply_capability_store'] = new IARF_Email_Reply_Capability_Store(
            new IARF_WordPress_Email_Reply_Capability_Repository()
        );
        $GLOBALS['iarf_webhook_event_store'] = new IARF_Webhook_Event_Store(
            new IARF_WordPress_Webhook_Event_Repository()
        );
        $GLOBALS['iarf_webhook_framework'] = IARF_Signed_Webhook_Framework::default_framework(
            $GLOBALS['iarf_integration_gateway']->secrets(),
            $GLOBALS['iarf_webhook_event_store']
        );
        $GLOBALS['iarf_admin_command_bus'] = new IARF_Admin_Command_Bus(
            $GLOBALS['iarf_webhook_event_store'],
            IARF_Admin_Command_Confirmation::wordpress_default(),
            new IARF_WordPress_Webhook_Transaction_Boundary()
        );
        IARF_Admin_Command_Registry::register_defaults( $GLOBALS['iarf_admin_command_bus'] );
        $GLOBALS['iarf_socket_policy_adapter'] = new IARF_Socket_Policy_Adapter();

        try {
            $GLOBALS['iarf_rest_policy_enforcer'] = IARF_REST_Policy_Enforcer::from_plugin_path( $base );
            $GLOBALS['iarf_rest_policy_enforcer']->register_hooks();
        } catch ( Throwable $policy_error ) {
            error_log( '[IARF security] REST policy bootstrap failed; managed routes will fail closed.' );
            add_filter( 'rest_dispatch_request', static function( $result, $request, $route ) {
                if (
                    preg_match( '#^/(?:iarf(?:-[a-z0-9]+)?|community-tour|free-library|pandatask|postlib25)/v\d+(?:/|$)#i', (string) $route )
                    || IARF_Route_Policy_Inventory::is_site_route( $route )
                ) {
                    return new WP_Error(
                        'rest_forbidden',
                        'Access to this resource is not available.',
                        [ 'status' => 503 ]
                    );
                }
                return $result;
            }, 1, 3 );
        }

        // Core Includes. Trust-boundary helpers load before routes/services.
        require_once $base . 'inc/security-core.php';
        require_once $base . 'inc/avatar-privacy.php';
        ( new IARF_Activity_Approval_Guard() )->register_hooks();
        IARF_Profile_Maintenance_Command::register_hooks();
        IARF_New_Member_Groups::register_hooks();
        IARF_Account_Suspension::register_hooks();
        require_once $base . 'inc/profiles/class-registration-privacy.php';
        IARF_Registration_Privacy::register_hooks();
        IARF_Translation_Run_Service::register_hooks();
        require_once $base . 'inc/safe-http-core.php';
        require_once $base . 'inc/helpers.php';
        require_once $base . 'inc/services/class-buddypress-front-door.php';
        IARF_BuddyPress_Front_Door::register_hooks();
        require_once $base . 'inc/services/class-member-upload-visibility.php';
        IARF_Member_Upload_Visibility::register_hooks();
        require_once $base . 'inc/plain-text.php';
        require_once $base . 'inc/network-identity.php';
        require_once $base . 'inc/site-values.php';
        require_once $base . 'inc/site-links.php';
        require_once $base . 'inc/seo-handler.php';
        require_once $base . 'inc/site-languages.php';
        require_once $base . 'inc/course-equivalents.php';
        require_once $base . 'inc/course-event-equivalents.php';
        require_once $base . 'inc/modules/events/class-events-module.php';
        IARF_Events_Module::bootstrap( $base . 'iarf-network.php' );
        require_once $base . 'inc/topic-index-core.php';
        require_once $base . 'inc/topic-access-core.php';
        require_once $base . 'inc/mermaid-core.php';
		require_once $base . 'inc/group-library-navigation.php';
        require_once $base . 'inc/group-access.php';
        require_once $base . 'inc/group-custom-pages.php';
        require_once $base . 'inc/group-page-redirects.php';
        IARF_Group_Page_Redirects::register_hooks();
        require_once $base . 'inc/gdrive-service.php';
        require_once $base . 'inc/services/class-group-documents-sharing.php';
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            require_once $base . 'inc/services/class-group-documents-audit.php';
        }
        require_once $base . 'inc/types-manager.php';
        require_once $base . 'inc/group-hierarchy-core.php';
        require_once $base . 'inc/chat-core.php';
        require_once $base . 'inc/notifications.php';
        require_once $base . 'inc/polls-core.php';
        require_once $base . 'inc/services/class-poll-completion-outbox.php';
        require_once $base . 'inc/services/class-scheduling-poll-notification-service.php';
        require_once $base . 'inc/media-core.php';
        require_once $base . 'inc/activity-uploads.php';
        IARF_Text_Picture_Service::register_hooks();
        IARF_Submitted_Article_Service::register_hooks();
        require_once $base . 'inc/activity-core.php';
        require_once $base . 'inc/activity-hooks.php';
        require_once $base . 'inc/meetings-core.php';
        require_once $base . 'inc/personal-meetings-core.php';
        if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
            WP_CLI::add_command( 'iarf-network doubled-indexes', 'IARF_Doubled_Index_Command' );
        }
        require_once $base . 'inc/analytics-core.php';
        require_once $base . 'inc/analytics-hooks.php';
        require_once $base . 'inc/privacy/class-personal-data-lifecycle.php';

        // LMS (Uses its own loader)
        if ( file_exists( $base . 'inc/lms/class-lms-loader.php' ) ) {
            require_once $base . 'inc/lms/class-lms-loader.php';
        }
        require_once $base . 'inc/lms/class-lms-catalogue-text-localiser.php';

        require_once $base . 'inc/audience/class-audience-schema-verifier.php';
        require_once $base . 'inc/audience/class-audience-schema.php';
        require_once $base . 'inc/audience/class-audience-store.php';
        require_once $base . 'inc/audience/class-audience-recorder.php';
        require_once $base . 'inc/audience/class-audience-report-queries.php';
        require_once $base . 'inc/audience/class-audience-report-trend.php';
        require_once $base . 'inc/audience/class-audience-report-items.php';
        require_once $base . 'inc/audience/class-audience-report.php';
        require_once $base . 'inc/audience/class-audience-controller.php';

    }

    private function init_hooks() {
        // Initialize Enrichment Filters
        IARF_Member_Query_Privacy_Service::instance();
        IARF_API_Enrichment::instance();
        IARF_Member_Identity_Search::register_hooks();
        IARF_Library_Fit::register_hooks();
        IARF_BP_REST_Date_Offsets::register_hooks();
        IARF_Group_Hierarchy_Service::instance();
        IARF_Group_Member_Count::register_hooks();
        IARF_Group_Avatar_Derivative_Service::register_hooks();
        IARF_User_Avatar_Media_Service::register_hooks();
        IARF_Profile_Cover::register_hooks();
        IARF_Media_Delivery_Service::register_hooks();
        IARF_Media_Attachment_Bridge::register_hooks();
        IARF_Media_Privacy::register_hooks();
        IARF_Media_Job_Dispatcher::register_hooks();
        IARF_Media_Picture_Limits::register_hooks();
        IARF_Media_Orphan_Sweep::register_hooks();
        IARF_Media_Site_Health::register_hooks();
        IARF_Update_Notice::register_hooks();
        if ( is_admin() ) {
            IARF_Setup_Page::register_hooks();
            IARF_First_Setup::register_hooks();
        }
        IARF_Image_Import_Controller::register_hooks();
        IARF_MCP_Server::register_hooks();
        IARF_Activity_Translation_Projection::register_hooks();
        IARF_Translation_Review_Provider::register_hooks();
        require_once __DIR__ . '/localization/routes.php';
        IARF_Audience_Schema::register_hooks();
        // First of the daily clean-ups: a long one after it cannot keep last month's key alive.
        add_action( 'iarf_analytics_prune_cron', [ IARF_Audience_Recorder::class, 'prune' ], 1 );
        IARF_Schema_Installers::register_hooks();
        add_action( 'init', [ IARF_Meeting_Draft_Store::class, 'install_schema' ], 5 );
        IARF_Meeting_Creation_Service::register_hooks();
        IARF_Personal_Data_Lifecycle::register_hooks();
        // Reports about content: their table, the mails about a case, and the closing of reports whose content goes.
        IARF_Report_Store::register_hooks();
        IARF_Report_Handlers::register_hooks();
        IARF_Report_Mail::register_hooks();
        IARF_Report_Lifecycle::register_hooks();
        IARF_Personal_Calendar_Event_Service::register_hooks();
        IARF_Request_Idempotency_Store::register_hooks();
        IARF_Group_Contacts_Schema::register_hooks();
        IARF_Group_Contacts_Lifecycle::register_hooks();
        IARF_Group_Member_Departure_Service::register_hooks();
        IARF_Group_Deletion_Service::register_hooks();
        IARF_Group_Deletion_Notice::register_hooks();
        IARF_Group_Documents_Sharing::register_hooks();
        IARF_Group_Contacts_Privacy::register_hooks();
        IARF_Group_Contacts_Calendar_Provider::register_hooks();
        IARF_Group_Contacts_Agent_Guard::register_hooks();
        IARF_Group_Contacts_Providers::register_hooks();
        IARF_Group_Contacts_Provider_Events::register_hooks();
        IARF_Group_Contacts_Reconcile::register_hooks();
        IARF_Group_Contacts_Provider_Reads::register_hooks();
        IARF_Group_Contacts_Official_Locks::register_hooks();
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            require_once __DIR__ . '/contacts/class-group-contacts-reconcile-command.php';
            require_once __DIR__ . '/services/class-image-import-idempotency-command.php';
            require_once __DIR__ . '/services/class-protected-media-attached-file-repair.php';
        }
        IARF_Registration_Access_Policy::register_hooks();
        IARF_Address_Confirmation_Page::register();
        IARF_Registration_Newsletter_Service::register_hooks();
        IARF_Profile_Presets::register_hooks();
        IARF_Profile_Label_Localiser::register_hooks();
        IARF_Profile_Visibility::register_hooks();
        IARF_Profile_Cover_Uploads::register_hooks();
        IARF_Profile_Public_Biography::register_hooks();
        IARF_LMS_Catalogue_Text_Localiser::register_hooks();
        IARF_Profile_Native_Choice_Guard::register_hooks();
        IARF_Profile_Native_Link_Guard::register_hooks();
        IARF_Profile_WordPress_Field_Cache::register_hooks();
        IARF_Profile_Completion_Gate::register_hooks();
        IARF_Google_Identity_Maintenance::register_hooks();
        IARF_Identity_Presentation::register_hooks();
        IARF_Account_Credentials_Guard::register_hooks();
        IARF_Identity_Privacy::register_hooks();
        IARF_Attendance_Reply_Store::register_hooks();
        IARF_Attendance_Reply_Cleanup::register_hooks();
        IARF_Personal_Calendar_Reminder_Service::register_hooks();
        IARF_Meeting_Reminder_Service::register_hooks();
        IARF_Personal_Meeting_Zoom_Cleanup_Service::register_hooks();
        IARF_Poll_Completion_Outbox::register_hooks();
        IARF_Scheduling_Poll_Notification_Service::register_hooks();
        IARF_Pandatask_Work_Provider::register_hooks();
        IARF_Pandatask_Calendar_Provider::register_hooks();

        // Initialize REST API Controllers
        add_action('rest_api_init', function() {
            // 1. System (Global Settings, Facets, PWA)
            $system = new IARF_System_Controller(new IARF_System_Service());
            $system->register_routes();

            // 2. Activity & Forum
            $activity = new IARF_Activity_Controller(new IARF_Activity_Service());
            $activity->register_routes();

            // 3. Groups
            $group = new IARF_Group_Controller(new IARF_Group_Service());
            $group->register_routes();

            // 4. Members
            $member = new IARF_Member_Controller(new IARF_Member_Service());
            $member->register_routes();

            // 5. Messaging
            $messaging = new IARF_Messaging_Controller(new IARF_Messaging_Service());
            $messaging->register_routes();

            // 6. Polls
            $polls = new IARF_Polls_Controller(new IARF_Polls_Service());
            $polls->register_routes();

            // 7. Analytics
            $analytics = new IARF_Analytics_Controller(new IARF_Analytics_Service());
            $analytics->register_routes();

            // 8. Types (Member/Group Types Admin)
            $types = new IARF_Types_Controller(new IARF_Types_Service());
            $types->register_routes();

            // 9. Group Meetings
            $meetings = new IARF_Meetings_Controller(new IARF_Meetings_Service());
            $meetings->register_routes();
            ( new IARF_Meeting_Drafts_Controller( new IARF_Meeting_Draft_Service(), new IARF_Meeting_Draft_Publication_Service() ) )->register_routes();

            $personal_meetings = new IARF_Personal_Meetings_Controller(new IARF_Personal_Meetings_Service());
            $personal_meetings->register_routes();

            ( new IARF_Attendance_Controller() )->register_routes();
            ( new IARF_First_Steps_Controller() )->register_routes();
            ( new IARF_Sign_Up_Review_Controller() )->register_routes();
            ( new IARF_Report_Controller() )->register_routes();

            // 10. Administrator-only standalone Zoom creation. This remains
            // independent of group, personal-meeting, poll and LMS records.
            $admin_zoom = new IARF_Admin_Zoom_Controller(new IARF_Standalone_Zoom_Service());
            $admin_zoom->register_routes();
            (new IARF_Admin_Zoom_Read_Controller())->register_routes();

            // 11. Global and in-group ecosystem search
            $search = new IARF_Search_REST(new IARF_Search_Service());
            $search->register_routes();

            // 12. Current actor's unified Network calendar
            $personal_calendar = new IARF_Personal_Calendar_Controller(new IARF_Personal_Calendar_Service());
            $personal_calendar->register_routes();

            // Profile management and the inactive registration-form endpoints.
            (new IARF_Profile_Manager_Controller())->register_routes();
            (new IARF_Directory_Controller())->register_routes();
            (new IARF_Group_Contacts_Controller())->register_routes();
            (new IARF_Group_Contacts_Admin_Controller())->register_routes();
            (new IARF_Registration_Settings_Controller())->register_routes();
            (new IARF_Google_Identity_Controller())->register_routes();
            (new IARF_Profile_Completion_Controller())->register_routes();
            (new IARF_Profile_Cover_Controller())->register_routes();
            (new IARF_Profile_Books_Controller())->register_routes();
            ( new IARF_Audience_Controller() )->register_routes();
        });

        // Analytics DB Update
        add_action('init', function() {
            if ( function_exists('iarf_analytics_ensure_schema') ) {
                iarf_analytics_ensure_schema();
            }
        });
    }
}
