<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_LMS_Loader {
    public static function init() {
        // Helpers
        require_once plugin_dir_path( __FILE__ ) . 'trait-iarf-lms-route-params.php';
        require_once plugin_dir_path( __FILE__ ) . 'helpers/lms-db-installer.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-recording-plan.php';

        // Learning Operations repositories are loaded before the policy so
        // course-scoped capability decisions can fail closed during migration.
        require_once plugin_dir_path( __FILE__ ) . 'staff/class-course-staff-repository.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-audit-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-profile-repository.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-assessment-rollup.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-repository.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-repository.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-attempt-repository.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-artifact-repository.php';
        require_once plugin_dir_path( __FILE__ ) . 'completion/class-completion-rule-repository.php';
        require_once plugin_dir_path( __FILE__ ) . 'certificates/class-certificate-repository.php';

        // Services
        require_once plugin_dir_path( __FILE__ ) . 'services/class-lms-connections.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-zoom-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-publication-notification-policy.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-notification-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-library-import-eligibility.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-library-upload-delegation.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-partner-learning-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-library-sync-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-permalink-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-access-policy.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-translation-access.php';
        require_once plugin_dir_path( __FILE__ ) . 'staff/class-course-staff-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-profile-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-progress-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-feature-gate.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-rollup-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-event-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-participant-cursor.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-query-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-placement-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-deadlines.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-attempt-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-artifact-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-grading-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-my-course-work-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-my-course-work-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-course-work-calendar-provider.php';
        require_once plugin_dir_path( __FILE__ ) . 'completion/class-completion-rule-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'register/class-session-register-store.php';
        require_once plugin_dir_path( __FILE__ ) . 'register/class-session-register-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'certificates/class-certificate-renderer.php';
        require_once plugin_dir_path( __FILE__ ) . 'certificates/class-certificate-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'certificates/class-certificate-verify-page.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-contributor-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-document-resource-resolver.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-resource-reading-start-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-syllabus-contract.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-draft-status.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-course-image-media-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-catalogue-header-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-course-image-import-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-cover-mutation-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-cover-upload-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-localization-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-translation-invitation-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-source-subtitle-revision-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-subtitle-workspace-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-pandrator-binding-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-metrics-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-publication-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-published-calendar-image-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-calendar-image-reconciliation-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-library-gateway.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-library-authoring-gateway.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-library-author-identity-gateway.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-course-structure-schema.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-hour-before-reminder-schema.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-session-header-layout-schema.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-share-link-schema.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-course-structure-gate.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-page-normalizer.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-page-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-page-figures.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-figure-upload-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-page-figure-media-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-page-translation-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-section-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-unit-progression.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-share-grant.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-share-access.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-share-link-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-course-projection-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-course-preview-grant-repository.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-course-preview-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-course-publication-integration-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-course-draft-write-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-resource-upload-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-course-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-enrollment-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-participant-adding-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-course-work-notice-text.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-course-work-notification-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'services/class-global-authorization-service.php';

        // API
        require_once plugin_dir_path( __FILE__ ) . 'api/class-syllabus-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-page-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-figure-upload-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-page-translation-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-structure-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-course-download-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-course-media-upload-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-course-media-track-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-course-cover-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-cover-upload-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-course-resource-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-course-resource-library-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-course-resource-workflow-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-session-delivery-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-lms-api-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-course-preview-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/class-share-link-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'staff/class-course-staff-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-profile-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-event-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'learning/class-learning-query-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-placement-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-attempt-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-artifact-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'assessments/class-assessment-grading-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'completion/class-completion-rule-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'register/class-session-register-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'certificates/class-certificate-controller.php';
        require_once plugin_dir_path( __FILE__ ) . 'api/routes.php';

        // Hooks
        require_once plugin_dir_path( __FILE__ ) . 'class-lms-hooks.php';

        // Init logic
        IARF_LMS_DB_Installer::check_version();
        IARF_LMS_Permalink_Service::register_hooks();
        IARF_LMS_Contributor_Service::register_hooks();
        IARF_LMS_Course_Image_Media_Service::register_hooks();
        IARF_LMS_Page_Figure_Media_Service::register_hooks();
        add_action( IARF_LMS_Figure_Upload_Service::CLEANUP_HOOK, static function( $upload_id ) {
            ( new IARF_LMS_Figure_Upload_Service() )->cleanup( $upload_id );
        } );
        add_action( IARF_LMS_Cover_Upload_Service::CLEANUP_HOOK, static function( $upload_id ) {
            ( new IARF_LMS_Cover_Upload_Service() )->cleanup( $upload_id );
        } );
        IARF_LMS_Publication_Service::register_hooks();
        IARF_LMS_Calendar_Image_Reconciliation_Service::boot();
        IARF_LMS_Course_Staff_Service::register_hooks();
        IARF_LMS_Participant_Adding_Service::register_hooks();
        IARF_LMS_Learning_Profile_Service::register_hooks();
        IARF_LMS_Learning_Progress_Service::register_hooks();
        IARF_LMS_Learning_Rollup_Service::register_hooks();
        IARF_LMS_Assessment_Service::register_hooks();
        IARF_LMS_Assessment_Deadlines::register_hooks();
        IARF_LMS_Course_Work_Calendar_Provider::register_hooks();
        IARF_LMS_Course_Work_Notification_Service::register_hooks();
        IARF_LMS_Completion_Rule_Service::register_hooks();
        IARF_LMS_Session_Register_Store::register_hooks();
        IARF_LMS_Certificate_Service::register_hooks();
        IARF_LMS_Certificate_Verify_Page::register_hooks();
        IARF_LMS_Hooks::init();

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-recording-plan-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-course-structure-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-cover-upgrade-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-translation-access-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-pandrator-schema-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-share-link-schema-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-hour-before-reminder-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-session-layout-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-learner-note-command.php';
			require_once plugin_dir_path( __FILE__ ) . 'class-lms-library-owned-marker-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-authoring-schema-migration-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-document-resources-migration-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-migration-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-state-migration-command.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-upgrade-list.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-lms-learning-migration-command.php';
        }
    }
}

// Run
add_action('plugins_loaded', ['IARF_LMS_Loader', 'init']);
