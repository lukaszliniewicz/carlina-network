<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../../class-schema-migrator.php';
require_once __DIR__ . '/../services/class-share-link-schema.php';

class IARF_LMS_DB_Installer {
    private const DB_VERSION = '1.14.0';
    private const FRESH_INSTALL_OPTION = 'iarf_lms_fresh_install_started';
    private const SUBTITLE_DRAFTS_SCHEMA_VERSION = '1.13.8';
    /**
     * Independent catalogue-card image scope. DB_VERSION stays pinned at
     * 1.14.0 (the narrow document-resources migration refuses any other
     * installer scope), so this additive scope carries its own marker,
     * mirroring the subtitle-drafts precedent.
     */
    private const CATALOGUE_IMAGE_SCHEMA_VERSION = '1.14.0';
    private const CATALOGUE_IMAGE_SCHEMA_OPTION = 'iarf_lms_catalogue_image_schema_version';
    /**
     * Read-only draft-preview grants. Owned by the preview agent; the table
     * is installed here so the single controlled migration owns all LMS DDL.
     * DB_VERSION stays pinned, so this scope carries its own marker too.
     */
    private const PREVIEW_ACCESS_SCHEMA_VERSION = '1.14.0';
    private const PREVIEW_ACCESS_SCHEMA_OPTION = 'iarf_lms_preview_access_schema_version';
    private const SESSION_COVER_SCHEMA_VERSION = '1.14.3';
    private const SESSION_COVER_SCHEMA_OPTION = 'iarf_lms_session_cover_schema_version';
    private const RESOURCE_READING_STARTS_SCHEMA_VERSION = '1.14.4';
    private const RESOURCE_READING_STARTS_SCHEMA_OPTION = 'iarf_lms_resource_reading_starts_schema_version';

    private const RECORDING_PLAN_SCHEMA_VERSION = '1.14.5';
    private const RECORDING_PLAN_SCHEMA_OPTION = 'iarf_lms_recording_plan_schema_version';

    /**
     * Translation access scope: a named recipient and an access end date on
     * invitations, and how a localization's approval came about. Owned here
     * because this installer owns both tables; the course-structure schema
     * owns only its optional text/section tables. DB_VERSION stays pinned.
     */
    private const TRANSLATION_ACCESS_SCHEMA_VERSION = '1.14.6';
    private const TRANSLATION_ACCESS_SCHEMA_OPTION = 'iarf_lms_translation_access_schema_version';

    /**
     * Pandrator bindings scope (TR-63a1): which course recordings are bound
     * to which Pandrator translation project and branches. Additive, with
     * its own marker; DB_VERSION stays pinned.
     */
    private const PANDRATOR_BINDINGS_SCHEMA_VERSION = '1.14.7';
    private const PANDRATOR_BINDINGS_SCHEMA_OPTION = 'iarf_lms_pandrator_bindings_schema_version';

    /**
     * Pandrator subtitle review scope (TR-63a2): snapshot rows, the passage
     * cache, the version history and the outbox behind the `subtitle`
     * review kind. Additive, with its own marker; DB_VERSION stays pinned.
     */
    private const PANDRATOR_REVIEW_SCHEMA_VERSION = '1.14.8';
    private const PANDRATOR_REVIEW_SCHEMA_OPTION = 'iarf_lms_pandrator_review_schema_version';

    /**
     * Pandrator subtitle import scope (TR-63a3): one queued import per
     * applied Pandrator head, carrying the export operation and the
     * Library version it became. Additive, with its own marker.
     */
    private const PANDRATOR_IMPORT_SCHEMA_VERSION = '1.14.9';
    private const PANDRATOR_IMPORT_SCHEMA_OPTION = 'iarf_lms_pandrator_import_schema_version';
    private const LEARNER_NOTE_SCHEMA_OPTION = 'iarf_lms_learner_note_schema_version';
    private const LEARNER_NOTE_SCHEMA_VERSION = '1.14.10';

    /** @var array<string,bool> Per-request column probes, keyed by prefix|suffix|column. */
    private static $translation_access_columns = array();

    public static function db_version() {
        return self::DB_VERSION;
    }

    public static function install() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

        $table_courses = $wpdb->prefix . 'iarf_lms_courses';
        $sql_courses = "CREATE TABLE $table_courses (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            slug varchar(191) DEFAULT NULL,
            title text NOT NULL,
            description longtext,
            type varchar(20) DEFAULT 'self-paced' NOT NULL,
            status varchar(20) DEFAULT 'draft' NOT NULL,
            recording_plan varchar(20) NOT NULL DEFAULT 'unspecified',
            cover_mode varchar(20) DEFAULT 'fixed' NOT NULL,
            header_layout varchar(20) DEFAULT 'immersive' NOT NULL,
            header_image_fit varchar(20) DEFAULT 'contain' NOT NULL,
            instructor_id bigint(20) NOT NULL,
            manager_user_id bigint(20) DEFAULT 0 NOT NULL,
            bp_group_id bigint(20) DEFAULT 0,
            requires_enrollment tinyint(1) DEFAULT 0,
            access_mode varchar(20) DEFAULT 'members' NOT NULL,
            image_url text,
            image_attachment_id bigint(20) DEFAULT 0,
            image_thumbnail_path text,
            image_position_x decimal(5,2) DEFAULT 50.00 NOT NULL,
            image_position_y decimal(5,2) DEFAULT 50.00 NOT NULL,
            catalogue_image_url text,
            catalogue_image_attachment_id bigint(20) DEFAULT 0,
            catalogue_image_thumbnail_path text,
            catalogue_image_position_x decimal(5,2) DEFAULT 50.00 NOT NULL,
            catalogue_image_position_y decimal(5,2) DEFAULT 50.00 NOT NULL,
            instructor_name_override varchar(255),
            instructor_bio_override longtext,
            instructor_image_override text,
            instructor_image_attachment_id bigint(20) DEFAULT 0,
            instructor_photo_path text,
            timezone varchar(50) DEFAULT 'UTC',
            library_item_id bigint(20) DEFAULT 0,
            library_sync_mode varchar(20) DEFAULT 'owned',
            library_sync_error text,
            show_in_library tinyint(1) DEFAULT 0,
            public_preview tinyint(1) DEFAULT 0,
            content_locking tinyint(1) DEFAULT 0,
            units_open varchar(16) NOT NULL DEFAULT 'all',
            enable_reminders tinyint(1) DEFAULT 0,
            hour_before_reminder tinyint(1) DEFAULT 0,
            is_completed tinyint(1) DEFAULT 0,
            max_enrollment int(11) DEFAULT 0,
            notify_participants tinyint(1) DEFAULT 1,
            source_language varchar(35) DEFAULT 'en' NOT NULL,
            content_revision bigint(20) DEFAULT 1 NOT NULL,
            published_revision_id bigint(20) DEFAULT 0 NOT NULL,
            publication_state varchar(20) DEFAULT 'draft' NOT NULL,
            sync_state varchar(20) DEFAULT 'idle' NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY slug (slug),
            KEY status_created (status, created_at),
            KEY instructor_created (instructor_id, created_at),
            KEY manager_created (manager_user_id, created_at),
            KEY group_status (bp_group_id, status),
            KEY status_access (status, access_mode),
            KEY library_item_id (library_item_id),
            KEY publication_state (publication_state, sync_state)
        ) $charset_collate;";
        dbDelta( $sql_courses );

        $table_contributors = $wpdb->prefix . 'iarf_lms_course_contributors';
        $sql_contributors = "CREATE TABLE $table_contributors (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            library_author_id bigint(20) NOT NULL,
            role varchar(30) DEFAULT 'instructor' NOT NULL,
            display_name varchar(255) DEFAULT NULL,
            sort_order int(11) DEFAULT 0,
            grant_access tinyint(1) DEFAULT 0,
            receive_notifications tinyint(1) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY course_author_role (course_id, library_author_id, role),
            KEY course_sort (course_id, sort_order, id),
            KEY author_courses (library_author_id, course_id)
        ) $charset_collate;";
        dbDelta( $sql_contributors );

        $table_syllabus = $wpdb->prefix . 'iarf_lms_syllabus';
        $sql_syllabus = "CREATE TABLE $table_syllabus (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            parent_id bigint(20) DEFAULT 0,
            slug varchar(191) DEFAULT NULL,
            library_item_id bigint(20) DEFAULT 0,
            title text NOT NULL,
            image_attachment_id bigint(20) DEFAULT 0 NOT NULL,
            image_position_x decimal(5,2) DEFAULT 50.00 NOT NULL,
            image_position_y decimal(5,2) DEFAULT 50.00 NOT NULL,
            image_fit varchar(20) DEFAULT NULL,
            header_layout varchar(20) DEFAULT NULL,
            sort_order int(11) DEFAULT 0,
            calendar_event_id bigint(20) DEFAULT 0,
            library_sync_mode varchar(20) DEFAULT 'owned',
            file_version_id bigint(20) DEFAULT 0,
            subtitle_version_id bigint(20) DEFAULT 0,
            gdrive_file_id varchar(255),
            subtitle_gdrive_id varchar(255) DEFAULT '',
            subtitle_language varchar(35) DEFAULT 'en',
            is_encrypted tinyint(1) DEFAULT 0, 
            original_filename text,
            youtube_id varchar(50),
            zoom_mode varchar(20) DEFAULT 'none' NOT NULL,
            zoom_meeting_id varchar(50),
            zoom_join_url text,
            zoom_passcode varchar(50),
            recording_url text,
            recording_plan varchar(20) NOT NULL DEFAULT 'inherit',
            description longtext,
            duration_minutes int(11) DEFAULT 60,
            publish_to_calendar tinyint(1) DEFAULT 0,
            reminder_sent tinyint(1) DEFAULT 0,
            start_date datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY course_slug (course_id, slug),
            KEY course_id (course_id),
            KEY course_sort (course_id, sort_order),
            KEY course_start (course_id, start_date),
            KEY reminders_due (reminder_sent, start_date),
            KEY parent_sort (parent_id, sort_order),
            KEY calendar_event_id (calendar_event_id),
            KEY zoom_meeting_id (zoom_meeting_id)
        ) $charset_collate;";
        dbDelta( $sql_syllabus );

        $table_syllabus_contributors = $wpdb->prefix . 'iarf_lms_syllabus_contributors';
        $sql_syllabus_contributors = "CREATE TABLE $table_syllabus_contributors (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            syllabus_id bigint(20) NOT NULL,
            library_author_id bigint(20) NOT NULL,
            role varchar(30) DEFAULT 'instructor' NOT NULL,
            display_name varchar(255) DEFAULT NULL,
            sort_order int(11) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY syllabus_author_role (syllabus_id, library_author_id, role),
            KEY course_syllabus_sort (course_id, syllabus_id, sort_order, id),
            KEY author_syllabus (library_author_id, syllabus_id)
        ) $charset_collate;";
        dbDelta( $sql_syllabus_contributors );

        $table_enrollment = $wpdb->prefix . 'iarf_lms_enrollment';
        $sql_enrollment = "CREATE TABLE $table_enrollment (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            user_id bigint(20) NOT NULL,
            course_id bigint(20) NOT NULL,
            status varchar(20) DEFAULT 'pending',
            progress text,
            date_enrolled datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY user_course (user_id,course_id),
            KEY course_status (course_id,status),
            KEY course_enrolled (course_id,date_enrolled)
        ) $charset_collate;";
        dbDelta( $sql_enrollment );

        $table_attachments = $wpdb->prefix . 'iarf_lms_attachments';
        $sql_attachments = "CREATE TABLE $table_attachments (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL DEFAULT 0,
            syllabus_id bigint(20) NOT NULL DEFAULT 0,
            library_item_id bigint(20) NOT NULL,
            library_sync_mode varchar(20) DEFAULT 'owned',
            file_version_id bigint(20) DEFAULT 0,
            sort_order int(11) DEFAULT 0,
            gdrive_file_id varchar(255) DEFAULT '',
            is_encrypted tinyint(1) DEFAULT 0,
            original_filename text,
            url text,
            context varchar(20) DEFAULT 'reading',
            custom_title text,
            description text,
            document_options longtext,
            reading_starts longtext,
            PRIMARY KEY  (id),
            KEY syllabus_id (syllabus_id),
            KEY course_id (course_id),
            KEY course_syllabus (course_id, syllabus_id),
            KEY course_syllabus_sort (course_id, syllabus_id, sort_order, id),
            KEY file_version_id (file_version_id),
            KEY library_item_id (library_item_id)
        ) $charset_collate;";
        dbDelta( $sql_attachments );

        // This registry is intentionally shared with the Library plugin. Both
        // plugins use the same BCP 47 identity instead of maintaining subtly
        // different, two-letter-only lists.
        $table_languages = $wpdb->prefix . 'iarf_content_languages';
        dbDelta( "CREATE TABLE $table_languages (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            language_code varchar(35) NOT NULL,
            english_name varchar(100) NOT NULL,
            native_name varchar(100) NOT NULL,
            text_direction varchar(3) DEFAULT 'ltr' NOT NULL,
            youtube_code varchar(10) NOT NULL DEFAULT '',
            enabled tinyint(1) DEFAULT 1 NOT NULL,
            is_default tinyint(1) DEFAULT 0 NOT NULL,
            sort_order int(11) DEFAULT 0 NOT NULL,
            date_created datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            date_modified datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY language_code (language_code),
            KEY enabled_sort (enabled, sort_order, language_code)
        ) $charset_collate;" );

        $table_course_languages = $wpdb->prefix . 'iarf_lms_course_languages';
        dbDelta( "CREATE TABLE $table_course_languages (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            language_code varchar(35) NOT NULL,
            delivery_level varchar(20) DEFAULT 'text' NOT NULL,
            workflow_status varchar(20) DEFAULT 'draft' NOT NULL,
            completion_percent tinyint(3) DEFAULT 0 NOT NULL,
            translator_user_id bigint(20) DEFAULT 0 NOT NULL,
            reviewer_user_id bigint(20) DEFAULT 0 NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY course_language (course_id, language_code),
            KEY language_status (language_code, workflow_status),
            KEY translator_status (translator_user_id, workflow_status)
        ) $charset_collate;" );

        // Bearer-token invitations never store the raw token. A claimed grant
        // is deliberately separate from the legacy singular translator field:
        // one language may have its assigned translator plus any number of
        // invite-derived, revocable translators.
        $table_translation_invites = $wpdb->prefix . 'iarf_lms_translation_invites';
        dbDelta( "CREATE TABLE $table_translation_invites (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            language_code varchar(35) NOT NULL,
            token_hash char(64) NOT NULL,
            idempotency_key_hash char(64) DEFAULT NULL,
            request_hash char(64) NOT NULL,
            capabilities_json longtext NOT NULL,
            status varchar(20) DEFAULT 'pending' NOT NULL,
            expires_at datetime NOT NULL,
            recipient_user_id bigint(20) DEFAULT NULL,
            access_until datetime DEFAULT NULL,
            created_by_user_id bigint(20) NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            claimed_by_user_id bigint(20) DEFAULT 0 NOT NULL,
            claimed_at datetime DEFAULT NULL,
            revoked_by_user_id bigint(20) DEFAULT 0 NOT NULL,
            revoked_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY token_hash (token_hash),
            UNIQUE KEY creator_idempotency (created_by_user_id, idempotency_key_hash),
            KEY course_language_status (course_id, language_code, status),
            KEY expires_status (expires_at, status),
            KEY claimant (claimed_by_user_id, course_id)
        ) ENGINE=InnoDB $charset_collate;" );

        $table_translation_grants = $wpdb->prefix . 'iarf_lms_translation_grants';
        dbDelta( "CREATE TABLE $table_translation_grants (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            invite_id bigint(20) NOT NULL,
            course_id bigint(20) NOT NULL,
            language_code varchar(35) NOT NULL,
            user_id bigint(20) NOT NULL,
            capabilities_json longtext NOT NULL,
            granted_by_user_id bigint(20) NOT NULL,
            granted_at datetime DEFAULT CURRENT_TIMESTAMP,
            revoked_by_user_id bigint(20) DEFAULT 0 NOT NULL,
            revoked_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY invite_grant (invite_id),
            KEY course_language_user (course_id, language_code, user_id),
            KEY active_user_course (user_id, course_id, revoked_at)
        ) ENGINE=InnoDB $charset_collate;" );

        $table_localizations = $wpdb->prefix . 'iarf_lms_localizations';
        dbDelta( "CREATE TABLE $table_localizations (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            entity_type varchar(20) NOT NULL,
            entity_id bigint(20) NOT NULL,
            language_code varchar(35) NOT NULL,
            title text,
            description longtext,
            workflow_status varchar(20) DEFAULT 'draft' NOT NULL,
            source_hash char(64) NOT NULL,
            is_stale tinyint(1) DEFAULT 0 NOT NULL,
            provenance varchar(20) DEFAULT 'manual' NOT NULL,
            reviewed_via varchar(20) DEFAULT NULL,
            revision bigint(20) DEFAULT 1 NOT NULL,
            translator_user_id bigint(20) DEFAULT 0 NOT NULL,
            reviewer_user_id bigint(20) DEFAULT 0 NOT NULL,
            review_notes text,
            reviewed_at datetime DEFAULT NULL,
            published_at datetime DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY entity_language (course_id, entity_type, entity_id, language_code),
            KEY course_language_status (course_id, language_code, workflow_status),
            KEY stale_translations (course_id, is_stale)
        ) $charset_collate;" );

        $table_tracks = $wpdb->prefix . 'iarf_lms_media_tracks';
        dbDelta( "CREATE TABLE $table_tracks (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            entity_type varchar(20) NOT NULL,
            entity_id bigint(20) NOT NULL,
            role varchar(24) NOT NULL,
            dub_mode varchar(24) DEFAULT '' NOT NULL,
            language_code varchar(35) DEFAULT 'und' NOT NULL,
            timeline_group varchar(64) NOT NULL,
            label varchar(191) DEFAULT '' NOT NULL,
            readiness_status varchar(20) DEFAULT 'draft' NOT NULL,
            is_default tinyint(1) DEFAULT 0 NOT NULL,
            sort_order int(11) DEFAULT 0 NOT NULL,
            announce_on_publish tinyint(1) DEFAULT 1 NOT NULL,
            source_hash char(64) DEFAULT '' NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY entity_tracks (course_id, entity_type, entity_id, sort_order, id),
            KEY timeline_role (course_id, timeline_group, role, language_code),
            KEY ready_tracks (course_id, readiness_status)
        ) $charset_collate;" );

        $table_sources = $wpdb->prefix . 'iarf_lms_media_sources';
        dbDelta( "CREATE TABLE $table_sources (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            track_id bigint(20) NOT NULL,
            provider varchar(20) NOT NULL,
            provider_ref varchar(255) DEFAULT '' NOT NULL,
            library_version_id bigint(20) DEFAULT 0 NOT NULL,
            source_url text,
            readiness_status varchar(20) DEFAULT 'draft' NOT NULL,
            source_hash char(64) DEFAULT '' NOT NULL,
            provider_managed tinyint(1) DEFAULT 0 NOT NULL,
            is_default tinyint(1) DEFAULT 0 NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY track_sources (track_id, is_default, id),
            KEY library_version_id (library_version_id),
            KEY source_fence (track_id, library_version_id, source_hash),
            KEY provider_ref (provider, provider_ref(100))
        ) $charset_collate;" );

        // Durable, append-only hand-off records for the narrow Network ->
        // The Library source-subtitle revision primitive. A source is first
        // fenced into processing, then its Library receipt is reconciled into
        // the exact LMS source row. This avoids ever serving a Network row
        // that still points to a Library predecessor quarantined by a
        // cross-plugin commit.
        $table_source_subtitle_revisions = $wpdb->prefix . 'iarf_lms_source_subtitle_revisions';
        dbDelta( "CREATE TABLE $table_source_subtitle_revisions (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            track_id bigint(20) NOT NULL,
            media_source_id bigint(20) NOT NULL,
            target_language_code varchar(35) NOT NULL,
            source_language_code varchar(35) NOT NULL,
            timeline_group varchar(64) NOT NULL,
            library_item_id bigint(20) NOT NULL,
            predecessor_version_id bigint(20) NOT NULL,
            successor_version_id bigint(20) DEFAULT 0 NOT NULL,
            expected_source_hash char(64) NOT NULL,
            new_source_hash char(64) DEFAULT '' NOT NULL,
            expected_content_revision bigint(20) NOT NULL,
            resulting_content_revision bigint(20) DEFAULT 0 NOT NULL,
            idempotency_key_hash char(64) NOT NULL,
            request_hash char(64) NOT NULL,
            library_revision_key varchar(191) NOT NULL,
            actor_user_id bigint(20) NOT NULL,
            grant_id bigint(20) DEFAULT 0 NOT NULL,
            invite_id bigint(20) DEFAULT 0 NOT NULL,
            state varchar(24) DEFAULT 'prepared' NOT NULL,
            failure_code varchar(100) DEFAULT '' NOT NULL,
            prepared_at datetime DEFAULT CURRENT_TIMESTAMP,
            library_committed_at datetime DEFAULT NULL,
            committed_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY actor_idempotency (actor_user_id, idempotency_key_hash),
            KEY source_state (media_source_id, state),
            KEY course_track_created (course_id, track_id, prepared_at),
            KEY library_revision_key (library_revision_key)
        ) ENGINE=InnoDB $charset_collate;" );

        // Subtitle cue drafts are a separate LMS workspace projection. They
        // never mutate canonical media tracks, Library versions, or course
        // publication revisions.
        $table_subtitle_drafts = $wpdb->prefix . 'iarf_lms_subtitle_drafts';
        dbDelta( "CREATE TABLE $table_subtitle_drafts (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            entity_type varchar(16) NOT NULL,
            entity_id bigint(20) NOT NULL,
            language_code varchar(35) NOT NULL,
            timeline_group varchar(64) NOT NULL,
            source_hash char(64) NOT NULL,
            cues_json longtext NOT NULL,
            revision bigint(20) DEFAULT 1 NOT NULL,
            updated_by bigint(20) DEFAULT 0 NOT NULL,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY identity (course_id, entity_type, entity_id, language_code, timeline_group),
            KEY course_language (course_id, language_code),
            KEY source_hash (course_id, source_hash)
        ) ENGINE=InnoDB $charset_collate;" );

        // Read-only draft-preview grants. Grant lifecycle (issue/revoke/
        // expiry checks) belongs to the preview agent; this installer owns
        // only the additive table so all LMS DDL stays in one controlled
        // migration. No course read joins this table without an explicit
        // preview grant check.
        $table_preview_grants = $wpdb->prefix . 'iarf_lms_course_preview_grants';
        dbDelta( "CREATE TABLE $table_preview_grants (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            course_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            granted_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            expires_at datetime NOT NULL,
            revoked_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY course_user (course_id, user_id),
            KEY user_expiry (user_id, expires_at),
            KEY course_expiry (course_id, expires_at)
        ) ENGINE=InnoDB $charset_collate;" );

        // Share links table: additive and off by default. The narrow CLI
        // command owns installation on existing sites; fresh installs create
        // and stamp it here.
        dbDelta( IARF_LMS_Share_Link_Schema::table_sql() );

        // Pandrator tables (TR-63a1 bindings, TR-63a2 subtitle review,
        // TR-63a3 subtitle imports): one additive DDL source, shared with
        // the per-scope ensure steps the pandrator-schema operator
        // command drives.
        foreach ( self::pandrator_table_sqls() as $pandrator_sql ) {
            dbDelta( $pandrator_sql );
        }

        $table_revisions = $wpdb->prefix . 'iarf_lms_course_revisions';
        dbDelta( "CREATE TABLE $table_revisions (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            content_revision bigint(20) NOT NULL,
            revision_state varchar(20) DEFAULT 'candidate' NOT NULL,
            payload longtext NOT NULL,
            checksum char(64) NOT NULL,
            author_user_id bigint(20) DEFAULT 0 NOT NULL,
            failure_code varchar(100) DEFAULT '' NOT NULL,
            failure_message text,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            published_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY course_content_revision (course_id, content_revision),
            KEY course_state (course_id, revision_state, id)
        ) $charset_collate;" );

        $table_jobs = $wpdb->prefix . 'iarf_lms_sync_jobs';
        dbDelta( "CREATE TABLE $table_jobs (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            revision_id bigint(20) NOT NULL,
            job_type varchar(40) NOT NULL,
            job_order int(11) DEFAULT 0 NOT NULL,
            job_status varchar(20) DEFAULT 'queued' NOT NULL,
            idempotency_key varchar(191) NOT NULL,
            payload longtext,
            before_state longtext,
            attempts int(11) DEFAULT 0 NOT NULL,
            next_attempt_at datetime DEFAULT NULL,
            locked_at datetime DEFAULT NULL,
            lease_token char(64) DEFAULT NULL,
            started_at datetime DEFAULT NULL,
            last_error text,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            completed_at datetime DEFAULT NULL,
            duration_ms bigint(20) DEFAULT 0 NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY runnable (job_status, next_attempt_at, job_order),
            KEY revision_jobs (revision_id, job_order, id)
        ) $charset_collate;" );

        $table_metrics = $wpdb->prefix . 'iarf_lms_metrics';
        dbDelta( "CREATE TABLE $table_metrics (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) DEFAULT 0 NOT NULL,
            metric_name varchar(64) NOT NULL,
            duration_ms bigint(20) DEFAULT 0 NOT NULL,
            context longtext,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY metric_created (metric_name, created_at),
            KEY course_metric (course_id, metric_name, created_at)
        ) $charset_collate;" );

        // Learning Operations is an additive bounded context. All learner-
        // facing features remain disabled until a course manager explicitly
        // configures and publishes a learning profile.
        $table_course_staff = $wpdb->prefix . 'iarf_lms_course_staff';
        dbDelta( "CREATE TABLE $table_course_staff (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            user_id bigint(20) NOT NULL,
            role varchar(32) DEFAULT 'instructor' NOT NULL,
            status varchar(20) DEFAULT 'active' NOT NULL,
            can_edit_course_content tinyint(1) DEFAULT 0 NOT NULL,
            can_manage_course_staff tinyint(1) DEFAULT 0 NOT NULL,
            can_manage_assessments tinyint(1) DEFAULT 0 NOT NULL,
            can_view_learning_analytics tinyint(1) DEFAULT 0 NOT NULL,
            can_view_participant_identity tinyint(1) DEFAULT 0 NOT NULL,
            can_grade_assessments tinyint(1) DEFAULT 0 NOT NULL,
            can_manage_completion_rules tinyint(1) DEFAULT 0 NOT NULL,
            can_manage_certificates tinyint(1) DEFAULT 0 NOT NULL,
            can_export_learning_data tinyint(1) DEFAULT 0 NOT NULL,
            receive_notifications tinyint(1) DEFAULT 1 NOT NULL,
            created_by bigint(20) DEFAULT 0 NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY course_user (course_id, user_id),
            KEY user_status (user_id, status, course_id),
            KEY course_role (course_id, role, status)
        ) $charset_collate;" );

        $table_learning_profiles = $wpdb->prefix . 'iarf_lms_learning_profiles';
        dbDelta( "CREATE TABLE $table_learning_profiles (
            course_id bigint(20) NOT NULL,
            progress_mode varchar(20) DEFAULT 'off' NOT NULL,
            quizzes_enabled tinyint(1) DEFAULT 0 NOT NULL,
            assignments_enabled tinyint(1) DEFAULT 0 NOT NULL,
            credential_mode varchar(20) DEFAULT 'none' NOT NULL,
            certificate_template_id bigint(20) DEFAULT 0 NOT NULL,
            config_revision bigint(20) DEFAULT 1 NOT NULL,
            updated_by bigint(20) DEFAULT 0 NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (course_id),
            KEY profile_features (progress_mode, quizzes_enabled, assignments_enabled, credential_mode)
        ) $charset_collate;" );

        $table_learning_events = $wpdb->prefix . 'iarf_lms_learning_events';
        dbDelta( "CREATE TABLE $table_learning_events (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            event_uuid char(36) NOT NULL,
            event_version smallint(5) DEFAULT 1 NOT NULL,
            event_type varchar(40) NOT NULL,
            course_id bigint(20) NOT NULL,
            enrollment_id bigint(20) NOT NULL,
            user_id bigint(20) NOT NULL,
            syllabus_id bigint(20) DEFAULT 0 NOT NULL,
            logical_media_key varchar(128) DEFAULT '' NOT NULL,
            media_track_id bigint(20) DEFAULT 0 NOT NULL,
            assessment_id bigint(20) DEFAULT 0 NOT NULL,
            assessment_placement_id bigint(20) DEFAULT 0 NOT NULL,
            attempt_id bigint(20) DEFAULT 0 NOT NULL,
            session_uuid char(36) NOT NULL,
            sequence_no int(11) NOT NULL,
            occurred_at datetime NOT NULL,
            received_at datetime DEFAULT CURRENT_TIMESTAMP,
            wall_active_ms bigint(20) DEFAULT 0 NOT NULL,
            media_delta_ms bigint(20) DEFAULT 0 NOT NULL,
            position_ms bigint(20) DEFAULT 0 NOT NULL,
            duration_ms bigint(20) DEFAULT 0 NOT NULL,
            range_start_ms bigint(20) DEFAULT 0 NOT NULL,
            range_end_ms bigint(20) DEFAULT 0 NOT NULL,
            payload longtext,
            voided_at datetime DEFAULT NULL,
            voided_by bigint(20) DEFAULT 0 NOT NULL,
            void_reason varchar(255) DEFAULT '' NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY event_uuid (event_uuid),
            UNIQUE KEY session_sequence (session_uuid, sequence_no),
            KEY course_time (course_id, occurred_at, id),
            KEY learner_course_time (user_id, course_id, occurred_at, id),
            KEY enrollment_item (enrollment_id, syllabus_id, event_type, occurred_at),
            KEY attempt_events (attempt_id, event_type, id)
        ) $charset_collate;" );

        $table_item_progress = $wpdb->prefix . 'iarf_lms_learner_item_progress';
        dbDelta( "CREATE TABLE $table_item_progress (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            enrollment_id bigint(20) NOT NULL,
            course_id bigint(20) NOT NULL,
            user_id bigint(20) NOT NULL,
            syllabus_id bigint(20) NOT NULL,
            status varchar(20) DEFAULT 'not_started' NOT NULL,
            progress_percent decimal(7,4) DEFAULT 0.0000 NOT NULL,
            completion_source varchar(20) DEFAULT 'manual' NOT NULL,
            started_at datetime DEFAULT NULL,
            completed_at datetime DEFAULT NULL,
            last_activity_at datetime DEFAULT NULL,
            evidence_version bigint(20) DEFAULT 1 NOT NULL,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY enrollment_item (enrollment_id, syllabus_id),
            KEY course_status (course_id, status, updated_at),
            KEY learner_course (user_id, course_id, updated_at)
        ) $charset_collate;" );

        $table_media_progress = $wpdb->prefix . 'iarf_lms_learner_media_progress';
        dbDelta( "CREATE TABLE $table_media_progress (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            enrollment_id bigint(20) NOT NULL,
            course_id bigint(20) NOT NULL,
            user_id bigint(20) NOT NULL,
            syllabus_id bigint(20) DEFAULT 0 NOT NULL,
            logical_media_key varchar(128) NOT NULL,
            active_seconds bigint(20) DEFAULT 0 NOT NULL,
            media_elapsed_seconds bigint(20) DEFAULT 0 NOT NULL,
            unique_covered_seconds bigint(20) DEFAULT 0 NOT NULL,
            duration_seconds bigint(20) DEFAULT 0 NOT NULL,
            coverage_percent decimal(7,4) DEFAULT 0.0000 NOT NULL,
            last_position_seconds bigint(20) DEFAULT 0 NOT NULL,
            coverage_bits longblob,
            coverage_bucket_seconds smallint(5) DEFAULT 5 NOT NULL,
            first_played_at datetime DEFAULT NULL,
            last_played_at datetime DEFAULT NULL,
            calculation_version int(11) DEFAULT 1 NOT NULL,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY learner_media (enrollment_id, logical_media_key),
            KEY course_media (course_id, logical_media_key, coverage_percent),
            KEY learner_updated (user_id, updated_at)
        ) $charset_collate;" );

        $table_participant_rollups = $wpdb->prefix . 'iarf_lms_participant_rollups';
        dbDelta( "CREATE TABLE $table_participant_rollups (
            enrollment_id bigint(20) NOT NULL,
            course_id bigint(20) NOT NULL,
            user_id bigint(20) NOT NULL,
            required_items int(11) DEFAULT 0 NOT NULL,
            completed_required_items int(11) DEFAULT 0 NOT NULL,
            progress_percent decimal(7,4) DEFAULT 0.0000 NOT NULL,
            active_learning_seconds bigint(20) DEFAULT 0 NOT NULL,
            video_active_seconds bigint(20) DEFAULT 0 NOT NULL,
            video_unique_seconds bigint(20) DEFAULT 0 NOT NULL,
            video_required_seconds bigint(20) DEFAULT 0 NOT NULL,
            assessments_required int(11) DEFAULT 0 NOT NULL,
            assessments_passed int(11) DEFAULT 0 NOT NULL,
            assessment_points_earned decimal(12,4) DEFAULT 0.0000 NOT NULL,
            assessment_points_possible decimal(12,4) DEFAULT 0.0000 NOT NULL,
            assignments_due int(11) DEFAULT 0 NOT NULL,
            assignments_submitted int(11) DEFAULT 0 NOT NULL,
            assignments_graded int(11) DEFAULT 0 NOT NULL,
            live_minutes_attended int(11) DEFAULT 0 NOT NULL,
            completion_status varchar(20) DEFAULT 'not_started' NOT NULL,
            completion_decided_at datetime DEFAULT NULL,
            certificate_status varchar(20) DEFAULT 'none' NOT NULL,
            last_activity_at datetime DEFAULT NULL,
            risk_code varchar(40) DEFAULT '' NOT NULL,
            calculation_version int(11) DEFAULT 1 NOT NULL,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (enrollment_id),
            KEY course_activity (course_id, last_activity_at, enrollment_id),
            KEY course_progress (course_id, progress_percent, enrollment_id),
            KEY course_completion (course_id, completion_status, enrollment_id),
            KEY course_certificate (course_id, certificate_status, enrollment_id),
            KEY learner_course (user_id, course_id)
        ) $charset_collate;" );

        $table_daily_rollups = $wpdb->prefix . 'iarf_lms_course_daily_rollups';
        dbDelta( "CREATE TABLE $table_daily_rollups (
            course_id bigint(20) NOT NULL,
            rollup_date date NOT NULL,
            enrolled_total int(11) DEFAULT 0 NOT NULL,
            active_learners int(11) DEFAULT 0 NOT NULL,
            active_seconds bigint(20) DEFAULT 0 NOT NULL,
            items_completed int(11) DEFAULT 0 NOT NULL,
            attempts_submitted int(11) DEFAULT 0 NOT NULL,
            assignments_submitted int(11) DEFAULT 0 NOT NULL,
            completions int(11) DEFAULT 0 NOT NULL,
            certificates_issued int(11) DEFAULT 0 NOT NULL,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (course_id, rollup_date)
        ) $charset_collate;" );

        $table_assessments = $wpdb->prefix . 'iarf_lms_assessments';
        dbDelta( "CREATE TABLE $table_assessments (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            assessment_type varchar(20) NOT NULL,
            title text NOT NULL,
            instructions longtext,
            settings longtext,
            status varchar(20) DEFAULT 'draft' NOT NULL,
            draft_revision bigint(20) DEFAULT 1 NOT NULL,
            published_revision_id bigint(20) DEFAULT 0 NOT NULL,
            sort_order int(11) DEFAULT 0 NOT NULL,
            created_by bigint(20) DEFAULT 0 NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY course_status (course_id, status, sort_order)
        ) $charset_collate;" );

        $table_assessment_items = $wpdb->prefix . 'iarf_lms_assessment_items';
        dbDelta( "CREATE TABLE $table_assessment_items (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            item_uuid char(36) NOT NULL,
            assessment_id bigint(20) NOT NULL,
            item_type varchar(24) NOT NULL,
            prompt longtext NOT NULL,
            guidance longtext,
            points decimal(12,4) DEFAULT 0.0000 NOT NULL,
            sort_order int(11) DEFAULT 0 NOT NULL,
            settings longtext,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY item_uuid (item_uuid),
            KEY assessment_order (assessment_id, sort_order, id)
        ) $charset_collate;" );

        $table_assessment_options = $wpdb->prefix . 'iarf_lms_assessment_item_options';
        dbDelta( "CREATE TABLE $table_assessment_options (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            option_uuid char(36) NOT NULL,
            item_id bigint(20) NOT NULL,
            option_text longtext NOT NULL,
            sort_order int(11) DEFAULT 0 NOT NULL,
            is_correct tinyint(1) DEFAULT 0 NOT NULL,
            score_value decimal(12,4) DEFAULT 0.0000 NOT NULL,
            feedback longtext,
            PRIMARY KEY (id),
            UNIQUE KEY option_uuid (option_uuid),
            KEY item_order (item_id, sort_order, id)
        ) $charset_collate;" );

        $table_assessment_revisions = $wpdb->prefix . 'iarf_lms_assessment_revisions';
        dbDelta( "CREATE TABLE $table_assessment_revisions (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            assessment_id bigint(20) NOT NULL,
            revision_number bigint(20) NOT NULL,
            revision_state varchar(20) DEFAULT 'candidate' NOT NULL,
            payload longtext NOT NULL,
            checksum char(64) NOT NULL,
            author_user_id bigint(20) DEFAULT 0 NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            published_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY assessment_revision (assessment_id, revision_number),
            KEY assessment_state (assessment_id, revision_state, id)
        ) $charset_collate;" );

        $table_placements = $wpdb->prefix . 'iarf_lms_assessment_placements';
        dbDelta( "CREATE TABLE $table_placements (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            placement_uuid char(36) NOT NULL,
            course_id bigint(20) NOT NULL,
            assessment_id bigint(20) NOT NULL,
            status varchar(20) DEFAULT 'draft' NOT NULL,
            scope_type varchar(24) DEFAULT 'course' NOT NULL,
            scope_id bigint(20) DEFAULT 0 NOT NULL,
            required tinyint(1) DEFAULT 0 NOT NULL,
            sort_order int(11) DEFAULT 0 NOT NULL,
            availability_mode varchar(20) DEFAULT 'inherited' NOT NULL,
            available_at datetime DEFAULT NULL,
            due_at datetime DEFAULT NULL,
            attempt_policy_override longtext,
            completion_contribution varchar(24) DEFAULT 'none' NOT NULL,
            config_revision bigint(20) DEFAULT 1 NOT NULL,
            created_by bigint(20) DEFAULT 0 NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY placement_uuid (placement_uuid),
            KEY course_scope (course_id, scope_type, scope_id, sort_order, id),
            KEY course_status (course_id, status, sort_order, id),
            KEY assessment_placements (assessment_id, course_id, id),
            KEY course_availability (course_id, available_at, due_at, id)
        ) $charset_collate;" );

        $table_attempts = $wpdb->prefix . 'iarf_lms_assessment_attempts';
        dbDelta( "CREATE TABLE $table_attempts (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            assessment_id bigint(20) NOT NULL,
            assessment_revision_id bigint(20) NOT NULL,
            assessment_placement_id bigint(20) NOT NULL,
            course_id bigint(20) NOT NULL,
            course_revision_id bigint(20) DEFAULT 0 NOT NULL,
            placement_config_revision bigint(20) NOT NULL,
            placement_checksum char(64) NOT NULL,
            enrollment_id bigint(20) NOT NULL,
            user_id bigint(20) NOT NULL,
            attempt_number int(11) NOT NULL,
            attempt_revision bigint(20) DEFAULT 1 NOT NULL,
            status varchar(20) DEFAULT 'in_progress' NOT NULL,
            started_at datetime DEFAULT CURRENT_TIMESTAMP,
            server_deadline_at datetime DEFAULT NULL,
            submitted_at datetime DEFAULT NULL,
            graded_at datetime DEFAULT NULL,
            returned_at datetime DEFAULT NULL,
            grader_user_id bigint(20) DEFAULT 0 NOT NULL,
            points_earned decimal(12,4) DEFAULT 0.0000 NOT NULL,
            points_possible decimal(12,4) DEFAULT 0.0000 NOT NULL,
            passed tinyint(1) DEFAULT NULL,
            learner_note text DEFAULT NULL,
            attempt_snapshot longtext NOT NULL,
            idempotency_key varchar(191) NOT NULL,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY learner_attempt (assessment_placement_id, user_id, attempt_number),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY grading_queue (course_id, status, submitted_at, id),
            KEY learner_course (user_id, course_id, updated_at),
            KEY placement_results (assessment_placement_id, status, passed)
        ) $charset_collate;" );

        $table_responses = $wpdb->prefix . 'iarf_lms_assessment_responses';
        dbDelta( "CREATE TABLE $table_responses (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            attempt_id bigint(20) NOT NULL,
            item_uuid char(36) NOT NULL,
            response longtext,
            response_hash char(64) NOT NULL,
            auto_points decimal(12,4) DEFAULT 0.0000 NOT NULL,
            manual_points decimal(12,4) DEFAULT 0.0000 NOT NULL,
            grading_status varchar(20) DEFAULT 'ungraded' NOT NULL,
            grader_feedback longtext,
            graded_by bigint(20) DEFAULT 0 NOT NULL,
            first_saved_at datetime DEFAULT CURRENT_TIMESTAMP,
            last_saved_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY attempt_item (attempt_id, item_uuid),
            KEY grading_status (grading_status, last_saved_at)
        ) $charset_collate;" );

        $table_artifacts = $wpdb->prefix . 'iarf_lms_assessment_artifacts';
        dbDelta( "CREATE TABLE $table_artifacts (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            attempt_id bigint(20) NOT NULL,
            response_id bigint(20) NOT NULL,
            item_uuid char(36) NOT NULL,
            media_object_id bigint(20) NOT NULL,
            original_filename varchar(255) NOT NULL,
            detected_mime varchar(100) NOT NULL,
            byte_size bigint(20) DEFAULT 0 NOT NULL,
            sha256 char(64) NOT NULL,
            scan_status varchar(20) DEFAULT 'pending' NOT NULL,
            uploaded_at datetime DEFAULT CURRENT_TIMESTAMP,
            removed_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY attempt_artifacts (attempt_id, id),
            KEY attempt_item_artifacts (attempt_id, item_uuid, removed_at),
            KEY scan_queue (scan_status, uploaded_at),
            KEY content_hash (attempt_id, sha256)
        ) $charset_collate;" );

        $table_rubric_scores = $wpdb->prefix . 'iarf_lms_assessment_rubric_scores';
        dbDelta( "CREATE TABLE $table_rubric_scores (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            attempt_id bigint(20) NOT NULL,
            item_uuid char(36) NOT NULL,
            criterion_uuid char(36) NOT NULL,
            level_uuid char(36) DEFAULT '' NOT NULL,
            points decimal(12,4) DEFAULT 0.0000 NOT NULL,
            feedback longtext,
            grader_user_id bigint(20) DEFAULT 0 NOT NULL,
            graded_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY attempt_criterion (attempt_id, item_uuid, criterion_uuid),
            KEY grader_time (grader_user_id, graded_at)
        ) $charset_collate;" );

        $table_completion_rules = $wpdb->prefix . 'iarf_lms_completion_rule_sets';
        dbDelta( "CREATE TABLE $table_completion_rules (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            revision_number bigint(20) NOT NULL,
            state varchar(20) DEFAULT 'draft' NOT NULL,
            rules longtext NOT NULL,
            checksum char(64) NOT NULL,
            created_by bigint(20) DEFAULT 0 NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            published_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY course_revision (course_id, revision_number),
            KEY course_state (course_id, state, id)
        ) $charset_collate;" );

        $table_certificate_templates = $wpdb->prefix . 'iarf_lms_certificate_templates';
        dbDelta( "CREATE TABLE $table_certificate_templates (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            title varchar(255) NOT NULL,
            status varchar(20) DEFAULT 'draft' NOT NULL,
            revision_number bigint(20) DEFAULT 1 NOT NULL,
            template_html longtext NOT NULL,
            template_styles longtext,
            locale varchar(35) DEFAULT 'en' NOT NULL,
            issuer_snapshot longtext NOT NULL,
            created_by bigint(20) DEFAULT 0 NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            published_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY template_status (status, locale, id)
        ) $charset_collate;" );

        $table_certificate_awards = $wpdb->prefix . 'iarf_lms_certificate_awards';
        dbDelta( "CREATE TABLE $table_certificate_awards (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            award_uuid char(36) NOT NULL,
            public_code varchar(64) NOT NULL,
            course_id bigint(20) NOT NULL,
            enrollment_id bigint(20) NOT NULL,
            user_id bigint(20) NOT NULL,
            course_revision_id bigint(20) DEFAULT 0 NOT NULL,
            completion_rule_set_id bigint(20) NOT NULL,
            certificate_template_id bigint(20) NOT NULL,
            credential_mode varchar(20) NOT NULL,
            recipient_name_snapshot varchar(255) NOT NULL,
            course_title_snapshot text NOT NULL,
            evidence_snapshot longtext NOT NULL,
            status varchar(20) DEFAULT 'issued' NOT NULL,
            issued_at datetime DEFAULT CURRENT_TIMESTAMP,
            expires_at datetime DEFAULT NULL,
            revoked_at datetime DEFAULT NULL,
            revoked_by bigint(20) DEFAULT 0 NOT NULL,
            revocation_reason text,
            artifact_media_object_id bigint(20) DEFAULT 0 NOT NULL,
            idempotency_key varchar(191) NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY award_uuid (award_uuid),
            UNIQUE KEY public_code (public_code),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY learner_awards (user_id, issued_at),
            KEY course_status (course_id, status, issued_at)
        ) $charset_collate;" );

        $table_audit_events = $wpdb->prefix . 'iarf_lms_learning_audit_events';
        dbDelta( "CREATE TABLE $table_audit_events (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            event_uuid char(36) NOT NULL,
            event_type varchar(50) NOT NULL,
            course_id bigint(20) NOT NULL,
            actor_user_id bigint(20) DEFAULT 0 NOT NULL,
            target_type varchar(40) NOT NULL,
            target_id bigint(20) DEFAULT 0 NOT NULL,
            reason varchar(500) DEFAULT '' NOT NULL,
            before_checksum char(64) DEFAULT '' NOT NULL,
            after_checksum char(64) DEFAULT '' NOT NULL,
            context longtext,
            correlation_id varchar(64) DEFAULT '' NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY event_uuid (event_uuid),
            KEY course_time (course_id, created_at, id),
            KEY actor_time (actor_user_id, created_at, id),
            KEY target_events (target_type, target_id, id)
        ) $charset_collate;" );

        // A table that a failed statement left out is reported here, so no version is stored for it.
        $missing_tables = array_values( array_filter( self::table_names(), static fn( string $table ): bool => ! IARF_Schema_Migrator::tables_exist( $table ) ) );
        if ( [] !== $missing_tables ) {
            return new WP_Error( 'lms_tables_missing', 'The course tables could not be created: ' . implode( ', ', $missing_tables ) . '.', [ 'status' => 500 ] );
        }

        // This scope is independent of the pinned base schema marker. Never
        // claim it until both physical columns are verified after dbDelta.
        $recording_plan_schema = self::ensure_recording_plan_schema();
        if ( is_wp_error( $recording_plan_schema ) ) return $recording_plan_schema;
        $wpdb->last_error = '';
        update_option( self::RECORDING_PLAN_SCHEMA_OPTION, self::RECORDING_PLAN_SCHEMA_VERSION, false );
        if ( ! empty( $wpdb->last_error ) || self::RECORDING_PLAN_SCHEMA_VERSION !== get_option( self::RECORDING_PLAN_SCHEMA_OPTION, null ) ) {
            return new WP_Error( 'recording_plan_schema_incomplete', 'Could not persist the verified recording plan schema marker.' );
        }
        return true;
    }

    /** Called only by the controlled `iarf-lms migration apply` command. */
    public static function seed_content_languages() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_content_languages';
        $languages = [
            [ 'en', 'English', 'English', 'ltr', 'en', 1 ],
            [ 'pl', 'Polish', 'Polski', 'ltr', 'pl', 0 ],
            [ 'de', 'German', 'Deutsch', 'ltr', 'de', 0 ],
            [ 'nl', 'Dutch', 'Nederlands', 'ltr', 'nl', 0 ],
            [ 'fr', 'French', 'Français', 'ltr', 'fr', 0 ],
            [ 'es', 'Spanish', 'Español', 'ltr', 'es', 0 ],
            [ 'it', 'Italian', 'Italiano', 'ltr', 'it', 0 ],
            [ 'pt', 'Portuguese', 'Português', 'ltr', 'pt', 0 ],
            [ 'hu', 'Hungarian', 'Magyar', 'ltr', 'hu', 0 ],
            [ 'uk', 'Ukrainian', 'Українська', 'ltr', 'uk', 0 ],
            [ 'ar', 'Arabic', 'العربية', 'rtl', 'ar', 0 ],
        ];
        foreach ( $languages as $index => $language ) {
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE language_code = %s", $language[0] ) );
            if ( $exists ) continue;
            $wpdb->insert( $table, [
                'language_code' => $language[0],
                'english_name' => $language[1],
                'native_name' => $language[2],
                'text_direction' => $language[3],
                'youtube_code' => $language[4],
                'enabled' => 1,
                'is_default' => $language[5],
                'sort_order' => $index * 10,
                'date_created' => gmdate( 'Y-m-d H:i:s' ),
                'date_modified' => gmdate( 'Y-m-d H:i:s' ),
            ] );
        }
    }

    /** True when every stamp the checks below compare is at this code's version. Those checks only close gates while a stamp is behind. */
    private static function stamps_current(): bool {
        return IARF_Schema_Version::is_current( 'iarf_lms_db_version', self::DB_VERSION )
            && IARF_Schema_Version::is_current( 'iarf_lms_subtitle_drafts_schema_version', self::SUBTITLE_DRAFTS_SCHEMA_VERSION )
            && IARF_Schema_Version::is_current( self::CATALOGUE_IMAGE_SCHEMA_OPTION, self::CATALOGUE_IMAGE_SCHEMA_VERSION )
            && IARF_Schema_Version::is_current( self::PREVIEW_ACCESS_SCHEMA_OPTION, self::PREVIEW_ACCESS_SCHEMA_VERSION )
            && IARF_Schema_Version::is_current( self::SESSION_COVER_SCHEMA_OPTION, self::SESSION_COVER_SCHEMA_VERSION )
            && IARF_Schema_Version::is_current( self::RESOURCE_READING_STARTS_SCHEMA_OPTION, self::RESOURCE_READING_STARTS_SCHEMA_VERSION )
            && IARF_Schema_Version::is_current( self::LEARNER_NOTE_SCHEMA_OPTION, self::LEARNER_NOTE_SCHEMA_VERSION );
    }

    /**
     * The LMS as the schema runner sees it: every stamp matches this code and no gate is still pending.
     * A gate set by a failed command keeps the module waiting, so the runner never reports a half-done LMS as current.
     */
    public static function schema_current(): bool {
        if ( ! self::stamps_current() ) {
            return false;
        }
        foreach ( [
            'iarf_lms_localization_migration_pending',
            'iarf_lms_state_migration_pending',
            'iarf_lms_learning_migration_pending',
            'iarf_lms_authoring_schema_migration_pending',
        ] as $gate ) {
            if ( '1' === (string) get_option( $gate, '0' ) ) {
                return false;
            }
        }
        return true;
    }

    /** Flags, allowlists and markers that start off. Written by an install or upgrade, and before a stamp is stored, never on an ordinary request. */
    private static function ensure_defaults() {
        foreach ( [
            'iarf_lms_async_publication_enabled',
            'iarf_lms_localization_editor_enabled',
            'iarf_lms_localized_public_reads_enabled',
            'iarf_lms_course_staff_enabled',
            'iarf_lms_learning_profiles_enabled',
            'iarf_lms_learning_events_enabled',
            'iarf_lms_learning_rollups_enabled',
            'iarf_lms_management_workspace_enabled',
            'iarf_lms_assessments_enabled',
            'iarf_lms_assessment_placements_enabled',
            'iarf_lms_learner_course_work_enabled',
            'iarf_lms_assignments_enabled',
            'iarf_lms_completion_engine_enabled',
            'iarf_lms_certificates_enabled',
        ] as $flag ) add_option( $flag, '0', '', false );
        foreach ( [
            'iarf_lms_async_publication_canary_course_ids',
            'iarf_lms_localization_canary_course_ids',
            'iarf_lms_localized_public_canary_course_ids',
            'iarf_lms_course_staff_canary_course_ids',
            'iarf_lms_learning_profiles_canary_course_ids',
            'iarf_lms_learning_events_canary_course_ids',
            'iarf_lms_learning_rollups_canary_course_ids',
            'iarf_lms_management_workspace_canary_course_ids',
            'iarf_lms_assessments_canary_course_ids',
            'iarf_lms_assessment_placements_canary_course_ids',
            'iarf_lms_learner_course_work_canary_course_ids',
            'iarf_lms_assignments_canary_course_ids',
            'iarf_lms_completion_engine_canary_course_ids',
            'iarf_lms_certificates_canary_course_ids',
        ] as $allowlist ) add_option( $allowlist, [], '', false );
        add_option( 'iarf_lms_state_migration_pending', '0', '', false );
        add_option( 'iarf_lms_learning_migration_pending', '0', '', false );
    }

    /** @return true|WP_Error|null The error of a failed new-site install; true when it finished; null when nothing needed doing. */
    public static function check_version() {
        global $wpdb;
        // Both stamps are autoloaded and match this code, so the tables, defaults and markers are in place.
        // An ordinary request stops here; an install or upgrade runs the rest.
        if ( self::stamps_current() ) {
            return;
        }
        $current_version = get_option( 'iarf_lms_db_version', '1.0.0' );
        self::ensure_defaults();
        $courses_table = $wpdb->prefix . 'iarf_lms_courses';
        $install_started = $current_version === self::DB_VERSION ? 0 : (int) get_option( self::FRESH_INSTALL_OPTION, 0 );
        $fresh_install = $install_started > 0
            || $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $courses_table ) ) !== $courses_table;

        if ( $fresh_install ) {
            // The first requests to a new site arrive together. One of them installs; the others
            // leave the course tables alone until a later request finds them ready. An install
            // that stopped half-way is tried again after a minute, not on every request.
            if ( time() - $install_started < MINUTE_IN_SECONDS ) return;
            $lock = 'iarf_lms_install_' . substr( hash( 'sha256', $wpdb->dbname . '|' . $wpdb->prefix ), 0, 40 );
            if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) !== '1' ) return;
            try {
                return self::install_new_site();
            } finally {
                $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
            }
        }

        // Existing installations are deliberately not changed on a web
        // request. Deployment runs `wp iarf-lms migration apply --yes` after
        // backup/preflight and that command completes the additive DDL.
        if ( version_compare( $current_version, '1.11.1', '<' ) ) {
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
        }
        if ( version_compare( $current_version, '1.12.0', '<' ) ) {
            update_option( 'iarf_lms_state_migration_pending', '1', false );
        }
        if ( version_compare( $current_version, '1.13.2', '<' ) ) {
            update_option( 'iarf_lms_learning_migration_pending', '1', false );
        }
        if ( version_compare( $current_version, '1.13.4', '<' ) ) {
            // Invitation/grant DDL is additive and is installed only by the
            // existing controlled learning-migration command, never on a web
            // request.
            update_option( 'iarf_lms_learning_migration_pending', '1', false );
        }
        if ( version_compare( $current_version, '1.13.7', '<' ) ) {
            // Localized-media track semantics changed additively. Keep the
            // editor/public-read gates blocked until the controlled migration
            // has added dub_mode to the canonical track table.
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
        }
        if ( version_compare( get_option( 'iarf_lms_subtitle_drafts_schema_version', '0.0.0' ), self::SUBTITLE_DRAFTS_SCHEMA_VERSION, '<' ) ) {
            // Subtitle cue drafts are additive and are installed only by the
            // existing controlled localization migration command.
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
        }
        if ( version_compare( $current_version, '1.13.9', '<' ) ) {
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
        }
        if ( version_compare( get_option( self::CATALOGUE_IMAGE_SCHEMA_OPTION, '0.0.0' ), self::CATALOGUE_IMAGE_SCHEMA_VERSION, '<' ) ) {
            // Independent catalogue-image columns are additive and are
            // installed only by the existing controlled migration command,
            // never on a web request.
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
        }
        if ( version_compare( get_option( self::PREVIEW_ACCESS_SCHEMA_OPTION, '0.0.0' ), self::PREVIEW_ACCESS_SCHEMA_VERSION, '<' ) ) {
            // Draft-preview grants are additive and are installed only by
            // the existing controlled migration command, never on a web
            // request.
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
        }
        if ( version_compare( get_option( self::SESSION_COVER_SCHEMA_OPTION, '0.0.0' ), self::SESSION_COVER_SCHEMA_VERSION, '<' ) ) {
            // Boot only closes the gate; the narrow authoring command owns DDL.
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
        }
        if ( version_compare( get_option( self::RESOURCE_READING_STARTS_SCHEMA_OPTION, '0.0.0' ), self::RESOURCE_READING_STARTS_SCHEMA_VERSION, '<' ) ) {
            // Boot only closes the gate; the bounded authoring-schema command owns DDL.
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
        }
        if ( version_compare( $current_version, '1.14.0', '<' ) ) {
            // Curated alternative document translations/editions per material
            // are additive and installed only by the controlled migration
            // command, never on a web request.
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
        }
        // Deliberately no gate for the translation-access columns: unlike
        // the scopes above, no feature depends on them existing (code reads
        // recipient/access_until/reviewed_via only when present), and the
        // step's own apply cannot clear a shared pending flag owned by the
        // older localization migration. Gating here would switch the LMS
        // translation features off from deploy until that older command ran.
        // The same reasoning applies to the Pandrator binding tables: the
        // connection is off by default and nothing existing reads them, and
        // the binding service fails closed while they are absent.
        // It applies to the grader's note column as well: grading works
        // without it, and only a note is refused until
        // `wp iarf-lms learner-note-schema apply --yes` has added it.
    }

    /**
     * The core course tables, with the site's prefix. install() checks each one before it reports success; the
     * share-link and Pandrator tables are optional and their own steps verify them.
     *
     * @return string[]
     */
    public static function table_names(): array {
        global $wpdb;
        $names = [
            'iarf_lms_assessment_artifacts',
            'iarf_lms_assessment_items',
            'iarf_lms_assessment_item_options',
            'iarf_lms_assessment_revisions',
            'iarf_lms_assessments',
            'iarf_lms_attachments',
            'iarf_lms_assessment_attempts',
            'iarf_lms_learning_audit_events',
            'iarf_lms_certificate_awards',
            'iarf_lms_certificate_templates',
            'iarf_lms_completion_rule_sets',
            'iarf_lms_course_contributors',
            'iarf_lms_course_languages',
            'iarf_lms_courses',
            'iarf_lms_course_staff',
            'iarf_lms_course_daily_rollups',
            'iarf_lms_enrollment',
            'iarf_lms_learner_item_progress',
            'iarf_lms_sync_jobs',
            'iarf_content_languages',
            'iarf_lms_learning_events',
            'iarf_lms_learning_profiles',
            'iarf_lms_localizations',
            'iarf_lms_learner_media_progress',
            'iarf_lms_metrics',
            'iarf_lms_participant_rollups',
            'iarf_lms_assessment_placements',
            'iarf_lms_course_preview_grants',
            'iarf_lms_assessment_responses',
            'iarf_lms_course_revisions',
            'iarf_lms_assessment_rubric_scores',
            'iarf_lms_media_sources',
            'iarf_lms_source_subtitle_revisions',
            'iarf_lms_subtitle_drafts',
            'iarf_lms_syllabus_contributors',
            'iarf_lms_syllabus',
            'iarf_lms_media_tracks',
            'iarf_lms_translation_grants',
            'iarf_lms_translation_invites',
        ];
        return array_map( static fn( string $name ): string => $wpdb->prefix . $name, $names );
    }

    /**
     * Create every course table of a new site. The start time stays stored until all of them
     * exist, so that an interrupted install is resumed and not taken for an old installation.
     */
    private static function install_new_site() {
        global $wpdb;
        // Another request may have finished between this one's first look and the lock.
        $installed_version = $wpdb->get_var( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            'iarf_lms_db_version'
        ) );
        if ( $installed_version === self::DB_VERSION ) return true;
        update_option( self::FRESH_INSTALL_OPTION, time(), false );

        $installed = self::install();
        if ( is_wp_error( $installed ) ) return $installed;
        $cover_schema = self::ensure_cover_position_schema();
        if ( is_wp_error( $cover_schema ) ) {
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
            return $cover_schema;
        }
        $session_cover_schema = self::ensure_session_cover_schema();
        if ( is_wp_error( $session_cover_schema ) ) {
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
            return $session_cover_schema;
        }
        $reading_starts_schema = self::ensure_resource_reading_starts_schema();
        if ( is_wp_error( $reading_starts_schema ) ) {
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
            return $reading_starts_schema;
        }
        $subtitle_schema = self::ensure_subtitle_drafts_schema();
        if ( is_wp_error( $subtitle_schema ) ) {
            // Keep the feature gate closed and leave both schema markers
            // untouched so a later controlled retry can finish safely.
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
            return $subtitle_schema;
        }
        $pandrator_schema = self::ensure_pandrator_bindings_schema();
        if ( is_wp_error( $pandrator_schema ) ) {
            // No localisation gate: the binding tables are additive, the
            // connection is off by default, and the binding service
            // fails closed while they are absent.
            return $pandrator_schema;
        }
        $pandrator_review_schema = self::ensure_pandrator_review_schema();
        if ( is_wp_error( $pandrator_review_schema ) ) {
            // Likewise additive and off by default; the subtitle store
            // fails closed while its tables are absent.
            return $pandrator_review_schema;
        }
        $pandrator_import_schema = self::ensure_pandrator_import_schema();
        if ( is_wp_error( $pandrator_import_schema ) ) {
            // Likewise additive and off by default; the import store
            // fails closed while its table is absent.
            return $pandrator_import_schema;
        }
        $share_link_schema = IARF_LMS_Share_Link_Schema::install();
        if ( is_wp_error( $share_link_schema ) ) {
            // Additive and off by default; the setting stays unavailable
            // until the share links table verifies.
            return $share_link_schema;
        }
        self::seed_content_languages();
        self::ensure_defaults();
        update_option( 'iarf_lms_db_version', self::DB_VERSION, true );
        update_option( 'iarf_lms_subtitle_drafts_schema_version', self::SUBTITLE_DRAFTS_SCHEMA_VERSION, true );
        update_option( self::CATALOGUE_IMAGE_SCHEMA_OPTION, self::CATALOGUE_IMAGE_SCHEMA_VERSION, true );
        update_option( self::PREVIEW_ACCESS_SCHEMA_OPTION, self::PREVIEW_ACCESS_SCHEMA_VERSION, true );
        update_option( self::SESSION_COVER_SCHEMA_OPTION, self::SESSION_COVER_SCHEMA_VERSION, true );
        update_option( self::RESOURCE_READING_STARTS_SCHEMA_OPTION, self::RESOURCE_READING_STARTS_SCHEMA_VERSION, true );
        update_option( self::TRANSLATION_ACCESS_SCHEMA_OPTION, self::TRANSLATION_ACCESS_SCHEMA_VERSION, false );
        update_option( self::PANDRATOR_BINDINGS_SCHEMA_OPTION, self::PANDRATOR_BINDINGS_SCHEMA_VERSION, false );
        update_option( self::PANDRATOR_REVIEW_SCHEMA_OPTION, self::PANDRATOR_REVIEW_SCHEMA_VERSION, false );
        update_option( self::PANDRATOR_IMPORT_SCHEMA_OPTION, self::PANDRATOR_IMPORT_SCHEMA_VERSION, false );
        update_option( self::LEARNER_NOTE_SCHEMA_OPTION, self::LEARNER_NOTE_SCHEMA_VERSION, true );
        update_option( 'iarf_lms_localization_migration_pending', '0', false );
        update_option( 'iarf_lms_state_migration_pending', '0', false );
        update_option( 'iarf_lms_learning_migration_pending', '0', false );
        update_option( 'iarf_lms_legacy_assessment_opt_out', [
            'completed' => true,
            'completed_at' => gmdate( 'c' ),
            'courses' => 0,
            'enabled_before' => 0,
            'profiles_changed' => 0,
            'enabled_after' => 0,
            'fresh_install' => true,
        ], false );
        self::apply_new_install_defaults();
        delete_option( self::FRESH_INSTALL_OPTION );
        return true;
    }

    /**
     * The switches a new installation starts with: publishing, the learning features and the course texts are on, so a
     * new site can publish and use them without a command. Zoom meetings start with a waiting room and without joining
     * before the host, and the site's languages are its own (the stamp in site-languages.php). Called when a new
     * installation completes; an existing site keeps the values it has.
     */
    public static function apply_new_install_defaults() {
        require_once __DIR__ . '/../../site-languages.php';
        if ( ! class_exists( 'IARF_LMS_Learning_Feature_Gate', false ) ) require_once __DIR__ . '/../learning/class-learning-feature-gate.php';
        if ( ! class_exists( 'IARF_LMS_Course_Structure_Gate', false ) ) require_once __DIR__ . '/../services/class-course-structure-gate.php';
        $switches = [ 'iarf_lms_async_publication_enabled', IARF_LMS_Course_Structure_Gate::ENABLED_OPTION ];
        foreach ( IARF_LMS_Learning_Feature_Gate::features() as $feature ) {
            $switches[] = "iarf_lms_{$feature}_enabled";
        }
        foreach ( $switches as $switch ) {
            update_option( $switch, '1', false );
        }
        update_option( 'iarf_zoom_waiting_room', '1', false );
        update_option( 'iarf_zoom_join_before_host', '0', false );
    }

    public static function complete_controlled_upgrade() {
        $current_version = get_option( 'iarf_lms_db_version', '1.0.0' );
        if ( version_compare( $current_version, '1.12.0', '<' ) ) {
            $enrollment_migration = self::migrate_enrollment_uniqueness();
            if ( is_wp_error( $enrollment_migration ) ) return $enrollment_migration;
        }
        $installed = self::install();
        if ( is_wp_error( $installed ) ) return $installed;
        $cover_schema = self::ensure_cover_position_schema();
        if ( is_wp_error( $cover_schema ) ) {
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
            return $cover_schema;
        }
        $subtitle_schema = self::ensure_subtitle_drafts_schema();
        if ( is_wp_error( $subtitle_schema ) ) {
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
            return $subtitle_schema;
        }
        $catalogue_schema = self::ensure_catalogue_image_schema();
        if ( is_wp_error( $catalogue_schema ) ) {
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
            return $catalogue_schema;
        }
        // One-time additive backfill: existing catalogue crops start from the
        // legacy shared cover crop, then diverge independently. The scope
        // marker stamps immediately after backfill success (not at the end
        // of the upgrade) so an interrupted later step can never rerun the
        // backfill and clobber explicit crops on retry.
        if ( version_compare( get_option( self::CATALOGUE_IMAGE_SCHEMA_OPTION, '0.0.0' ), self::CATALOGUE_IMAGE_SCHEMA_VERSION, '<' ) ) {
            $catalogue_backfill = self::backfill_catalogue_image_positions();
            if ( is_wp_error( $catalogue_backfill ) ) {
                update_option( 'iarf_lms_localization_migration_pending', '1', false );
                return $catalogue_backfill;
            }
            update_option( self::CATALOGUE_IMAGE_SCHEMA_OPTION, self::CATALOGUE_IMAGE_SCHEMA_VERSION, true );
        }
        $preview_schema = self::ensure_preview_access_schema();
        if ( is_wp_error( $preview_schema ) ) {
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
            return $preview_schema;
        }
        update_option( self::PREVIEW_ACCESS_SCHEMA_OPTION, self::PREVIEW_ACCESS_SCHEMA_VERSION, true );
        $unique_index = self::ensure_enrollment_unique_index();
        if ( is_wp_error( $unique_index ) ) return $unique_index;
        $artifact_index = self::ensure_assessment_artifact_content_index();
        if ( is_wp_error( $artifact_index ) ) return $artifact_index;
        $learner_note_schema = self::ensure_learner_note_schema();
        if ( is_wp_error( $learner_note_schema ) ) return $learner_note_schema;
        update_option( self::LEARNER_NOTE_SCHEMA_OPTION, self::LEARNER_NOTE_SCHEMA_VERSION, true );
        if ( version_compare( $current_version, '1.4.0', '<' ) ) self::migrate_legacy_files_to_versions();
        if ( version_compare( $current_version, '1.6.0', '<' ) ) self::migrate_course_access_modes();
        if ( version_compare( $current_version, '1.9.0', '<' ) && class_exists( 'IARF_LMS_Permalink_Service' ) ) {
            $slug_migration = IARF_LMS_Permalink_Service::backfill_missing_slugs();
            if ( is_wp_error( $slug_migration ) ) return $slug_migration;
        }
        $session_cover_schema = self::ensure_session_cover_schema();
        if ( is_wp_error( $session_cover_schema ) ) return $session_cover_schema;
        $reading_starts_schema = self::ensure_resource_reading_starts_schema();
        if ( is_wp_error( $reading_starts_schema ) ) return $reading_starts_schema;
        $translation_access_schema = self::ensure_translation_access_schema();
        if ( is_wp_error( $translation_access_schema ) ) {
            update_option( 'iarf_lms_localization_migration_pending', '1', false );
            return $translation_access_schema;
        }
        update_option( self::TRANSLATION_ACCESS_SCHEMA_OPTION, self::TRANSLATION_ACCESS_SCHEMA_VERSION, false );
        $pandrator_schema = self::ensure_pandrator_bindings_schema();
        if ( is_wp_error( $pandrator_schema ) ) {
            // Return the error without closing localisation, as the
            // session-cover and reading-starts steps do.
            return $pandrator_schema;
        }
        update_option( self::PANDRATOR_BINDINGS_SCHEMA_OPTION, self::PANDRATOR_BINDINGS_SCHEMA_VERSION, false );
        $pandrator_review_schema = self::ensure_pandrator_review_schema();
        if ( is_wp_error( $pandrator_review_schema ) ) {
            return $pandrator_review_schema;
        }
        update_option( self::PANDRATOR_REVIEW_SCHEMA_OPTION, self::PANDRATOR_REVIEW_SCHEMA_VERSION, false );
        $pandrator_import_schema = self::ensure_pandrator_import_schema();
        if ( is_wp_error( $pandrator_import_schema ) ) {
            return $pandrator_import_schema;
        }
        update_option( self::PANDRATOR_IMPORT_SCHEMA_OPTION, self::PANDRATOR_IMPORT_SCHEMA_VERSION, false );
        self::ensure_defaults();
        update_option( 'iarf_lms_db_version', self::DB_VERSION, true );
        update_option( 'iarf_lms_subtitle_drafts_schema_version', self::SUBTITLE_DRAFTS_SCHEMA_VERSION, true );
        update_option( self::CATALOGUE_IMAGE_SCHEMA_OPTION, self::CATALOGUE_IMAGE_SCHEMA_VERSION, true );
        update_option( self::PREVIEW_ACCESS_SCHEMA_OPTION, self::PREVIEW_ACCESS_SCHEMA_VERSION, true );
        update_option( self::SESSION_COVER_SCHEMA_OPTION, self::SESSION_COVER_SCHEMA_VERSION, true );
        update_option( self::RESOURCE_READING_STARTS_SCHEMA_OPTION, self::RESOURCE_READING_STARTS_SCHEMA_VERSION, true );
        return true;
    }

    /**
     * Whether one translation-access column exists. Cached per request.
     * Code must read the translation-access columns only when present, so a
     * site that has not run the migration step keeps working as before.
     *
     * @param string $suffix Table suffix without prefix.
     * @param string $column Column name.
     * @return bool
     */
    public static function translation_access_column_ready( $suffix, $column ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! is_string( $wpdb->prefix ) ) return false;
        if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', (string) $suffix ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', (string) $column ) ) return false;
        $key = $wpdb->prefix . '|' . $suffix . '|' . $column;
        if ( array_key_exists( $key, self::$translation_access_columns ) ) return self::$translation_access_columns[$key];
        $table = $wpdb->prefix . $suffix;
        $ready = false;
        $previous_error = (string) ( $wpdb->last_error ?? '' );
        try {
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Schema presence probe, cached per request; suffix and column are fixed literals validated above.
            $found = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column ) );
            $ready = $column === $found && '' === (string) ( $wpdb->last_error ?? '' );
            $wpdb->last_error = $previous_error;
        } catch ( Throwable $error ) {
            $wpdb->last_error = $previous_error;
            $ready = false;
        }
        self::$translation_access_columns[$key] = $ready;
        return $ready;
    }

    /** Whether all three translation-access columns exist. */
    public static function translation_access_ready() {
        return self::translation_access_column_ready( 'iarf_lms_translation_invites', 'recipient_user_id' )
            && self::translation_access_column_ready( 'iarf_lms_translation_invites', 'access_until' )
            && self::translation_access_column_ready( 'iarf_lms_localizations', 'reviewed_via' );
    }

    /** Forget cached translation-access probes (after apply, and in tests). */
    public static function reset_translation_access_cache() {
        self::$translation_access_columns = array();
    }

    /**
     * Verify the translation-access columns before publishing their marker.
     * DDL remains owned by the controlled migration commands via
     * install()/dbDelta or `wp iarf-lms translation-access apply`; this
     * check never attempts to create columns during normal boot.
     *
     * @return bool|WP_Error
     */
    public static function ensure_translation_access_schema() {
        global $wpdb;
        foreach ( [
            'iarf_lms_translation_invites' => [
                'recipient_user_id' => [ 'bigint(20)', 'YES' ],
                'access_until' => [ 'datetime', 'YES' ],
            ],
            'iarf_lms_localizations' => [
                'reviewed_via' => [ 'varchar(20)', 'YES' ],
            ],
        ] as $suffix => $required ) {
            $table = $wpdb->prefix . $suffix;
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed table suffixes.
            $rows = (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
            if ( ! empty( $wpdb->last_error ) ) {
                return new WP_Error( 'translation_access_schema_incomplete', 'Translation access columns could not be verified in ' . $suffix . '.' );
            }
            $columns = array();
            foreach ( $rows as $row ) {
                $row = (array) $row;
                $columns[(string) ( $row['Field'] ?? '' )] = $row;
            }
            foreach ( $required as $column => [ $type, $nullable ] ) {
                $row = $columns[$column] ?? null;
                $actual_type = strtolower( (string) ( $row['Type'] ?? '' ) );
                $type_ok = 'bigint(20)' === $type
                    ? (bool) preg_match( '/^bigint(?:\(20\))?$/', $actual_type )
                    : $actual_type === $type;
                if ( ! is_array( $row )
                    || ! $type_ok
                    || 'YES' !== strtoupper( (string) ( $row['Null'] ?? '' ) )
                    || null !== ( $row['Default'] ?? null ) ) {
                    return new WP_Error( 'translation_access_schema_incomplete', 'Translation access column ' . $column . ' in ' . $suffix . ' is missing or has an unexpected shape.' );
                }
            }
        }
        return true;
    }

    /** Read-only physical verification; never used to repair schema at boot. */
    public static function ensure_recording_plan_schema() {
        global $wpdb;
        if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', (string) $wpdb->prefix ) ) {
            return new WP_Error( 'recording_plan_schema_incomplete', 'Invalid LMS table prefix.' );
        }
        foreach ( [ 'courses' => 'unspecified', 'syllabus' => 'inherit' ] as $suffix => $default ) {
            $table = $wpdb->prefix . 'iarf_lms_' . $suffix;
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed table suffix.
            $rows = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
            if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
                return new WP_Error( 'recording_plan_schema_incomplete', 'Recording plan columns could not be verified.' );
            }
            $found = false;
            foreach ( $rows as $row ) {
                $row = (array) $row;
                if ( 'recording_plan' !== ( $row['Field'] ?? null ) ) continue;
                $found = true;
                if ( 'varchar(20)' !== strtolower( (string) ( $row['Type'] ?? '' ) )
                    || 'NO' !== ( $row['Null'] ?? null ) || $default !== ( $row['Default'] ?? null )
                    || '' !== ( $row['Extra'] ?? '' ) ) {
                    return new WP_Error( 'recording_plan_schema_incomplete', 'Unexpected recording plan column shape in ' . $suffix . '.' );
                }
            }
            if ( ! $found ) return new WP_Error( 'recording_plan_schema_incomplete', 'Missing recording plan column in ' . $suffix . '.' );
        }
        return true;
    }

    public static function ensure_session_cover_schema() {
        global $wpdb;
        foreach ( [
            'iarf_lms_courses' => [
                'cover_mode' => [ 'varchar(20)', 'NO', 'fixed' ],
                'header_layout' => [ 'varchar(20)', 'NO', 'immersive' ],
                'header_image_fit' => [ 'varchar(20)', 'NO', 'contain' ],
            ],
            'iarf_lms_syllabus' => [
                'image_attachment_id' => [ 'bigint(20)', 'NO', '0' ],
                'image_position_x' => [ 'decimal(5,2)', 'NO', '50.00' ],
                'image_position_y' => [ 'decimal(5,2)', 'NO', '50.00' ],
                'image_fit' => [ 'varchar(20)', 'YES', null ],
                'header_layout' => [ 'varchar(20)', 'YES', null ],
            ],
        ] as $suffix => $required ) {
            $wpdb->last_error = '';
            $rows = (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$wpdb->prefix}{$suffix}`", ARRAY_A );
            if ( ! empty( $wpdb->last_error ) ) return new WP_Error( 'session_cover_schema_incomplete', 'Session cover columns could not be verified.' );
            $columns = [];
            foreach ( $rows as $row ) {
                $row = (array) $row;
                $columns[(string) ( $row['Field'] ?? '' )] = $row;
            }
            foreach ( $required as $column => [ $type, $nullable, $default ] ) {
                $row = $columns[$column] ?? null;
                $actual_type = strtolower( (string) ( $row['Type'] ?? '' ) );
                $type_ok = 'image_attachment_id' === $column
                    ? (bool) preg_match( '/^bigint(?:\(20\))?$/', $actual_type )
                    : $actual_type === $type;
                $actual_default = $row['Default'] ?? null;
                $default_ok = ( 'image_fit' === $column || ( 'iarf_lms_syllabus' === $suffix && 'header_layout' === $column ) )
                    ? null === $actual_default
                    : ( null !== $actual_default && ( in_array( $column, [ 'cover_mode', 'header_layout', 'header_image_fit' ], true )
                        ? (string) $actual_default === $default
                        : ( is_numeric( $actual_default ) && round( (float) $actual_default, 2 ) === (float) $default ) ) );
                if ( ! is_array( $row ) || ! $type_ok
                    || strtoupper( (string) ( $row['Null'] ?? '' ) ) !== $nullable
                    || ! $default_ok ) {
                    return new WP_Error( 'session_cover_schema_incomplete', 'Session cover column ' . $column . ' has an unexpected physical shape.' );
                }
            }
        }
        return true;
    }

    /** Verify the additive attachment column before publishing its marker. */
    public static function ensure_resource_reading_starts_schema() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_attachments';
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The fixed WordPress prefix and attachment table suffix contain no request input.
        $rows = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
        if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
            return new WP_Error( 'resource_reading_starts_schema_incomplete', 'Resource reading-start columns could not be verified after the controlled LMS schema upgrade.' );
        }
        foreach ( $rows as $row ) {
            $row = (array) $row;
            if ( 'reading_starts' !== ( $row['Field'] ?? null ) ) continue;
            if ( ! array_key_exists( 'Type', $row ) || ! array_key_exists( 'Null', $row ) || ! array_key_exists( 'Default', $row )
                || 'longtext' !== strtolower( (string) $row['Type'] )
                || 'YES' !== strtoupper( (string) ( $row['Null'] ?? '' ) )
                || null !== $row['Default'] ) {
                return new WP_Error( 'resource_reading_starts_schema_incomplete', 'The resource reading-start column has an unexpected physical shape.' );
            }
            return true;
        }
        return new WP_Error( 'resource_reading_starts_schema_incomplete', 'The resource reading-start column is missing after the controlled LMS schema upgrade.' );
    }

    public static function ensure_cover_position_schema() {
        global $wpdb;
        $wpdb->last_error = '';
        $columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$wpdb->prefix}iarf_lms_courses`", 0 );
        if ( ! empty( $wpdb->last_error ) || array_diff( [ 'image_position_x', 'image_position_y' ], $columns ) ) {
            return new WP_Error( 'cover_position_schema_incomplete', 'Course cover position columns are missing after the controlled LMS schema upgrade.' );
        }
        return true;
    }

    /**
     * Verify the additive catalogue-image columns before publishing their
     * marker. DDL remains owned by the controlled migration command via
     * install()/dbDelta; this check never attempts to create or repair
     * columns during normal boot.
     */
    /**
     * The grader's note on an attempt is an additive column. The controlled
     * upgrade adds it; this check never creates or repairs it on a web request.
     */
    public static function ensure_learner_note_schema() {
        global $wpdb;
        $wpdb->last_error = '';
        $columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$wpdb->prefix}iarf_lms_assessment_attempts`", 0 );
        if ( ! empty( $wpdb->last_error ) || ! in_array( 'learner_note', $columns, true ) ) {
            return new WP_Error( 'learner_note_schema_incomplete', 'The learner note column is missing after the controlled LMS schema upgrade.' );
        }
        return true;
    }

    public static function ensure_catalogue_image_schema() {
        global $wpdb;
        $wpdb->last_error = '';
        $columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$wpdb->prefix}iarf_lms_courses`", 0 );
        if ( ! empty( $wpdb->last_error ) || array_diff(
            [ 'catalogue_image_url', 'catalogue_image_attachment_id', 'catalogue_image_thumbnail_path', 'catalogue_image_position_x', 'catalogue_image_position_y' ],
            $columns
        ) ) {
            return new WP_Error( 'catalogue_image_schema_incomplete', 'Course catalogue image columns are missing after the controlled LMS schema upgrade.' );
        }
        return true;
    }

    /**
     * Initialize catalogue crops from the legacy shared cover crop. Runs once
     * per scope marker; afterwards the two crops are fully independent.
     */
    public static function backfill_catalogue_image_positions() {
        global $wpdb;
        $updated = $wpdb->query(
            "UPDATE {$wpdb->prefix}iarf_lms_courses
              SET updated_at = CASE WHEN catalogue_image_position_x = image_position_x AND catalogue_image_position_y = image_position_y THEN updated_at ELSE UTC_TIMESTAMP() END, catalogue_image_position_x = image_position_x,
                  catalogue_image_position_y = image_position_y"
        );
        if ( false === $updated ) {
            return new WP_Error(
                'catalogue_image_backfill_failed',
                $wpdb->last_error ? (string) $wpdb->last_error : 'Could not initialize catalogue image positions.'
            );
        }
        return true;
    }

    /**
     * Verify the additive draft-preview grant table before publishing its
     * marker. DDL remains owned by the controlled migration command; this
     * check never attempts to create or repair the table during normal boot.
     * It fails closed on a missing table, column, or unique grant key.
     */
    public static function ensure_preview_access_schema() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_course_preview_grants';
        $wpdb->last_error = '';
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $found !== $table || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'preview_access_schema_incomplete', 'The draft-preview grant table is missing after the controlled LMS schema upgrade.' );
        }
        $wpdb->last_error = '';
        $columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
        if ( ! empty( $wpdb->last_error ) || array_diff(
            [ 'id', 'course_id', 'user_id', 'granted_by', 'created_at', 'expires_at', 'revoked_at' ],
            $columns
        ) ) {
            return new WP_Error( 'preview_access_schema_incomplete', 'Draft-preview grant columns are missing after the controlled LMS schema upgrade.' );
        }
        $wpdb->last_error = '';
        $indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
        if ( ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'preview_access_schema_incomplete', 'Draft-preview grant indexes could not be verified after the controlled LMS schema upgrade.' );
        }
        $key_names = [];
        foreach ( $indexes as $index ) {
            $index = (array) $index;
            if ( isset( $index['Key_name'] ) ) $key_names[] = (string) $index['Key_name'];
        }
        if ( ! in_array( 'course_user', array_unique( $key_names ), true ) ) {
            return new WP_Error( 'preview_access_schema_incomplete', 'The draft-preview grant uniqueness key is missing after the controlled LMS schema upgrade.' );
        }
        return true;
    }

    /**
     * Verify the additive subtitle-draft table before publishing its marker.
     * DDL remains owned by the controlled migration command; this check never
     * attempts to create or repair the table during normal boot.
     */
    public static function ensure_subtitle_drafts_schema() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_subtitle_drafts';
        $wpdb->last_error = '';
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $found !== $table || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'subtitle_drafts_schema_incomplete', 'The subtitle draft table is missing after the controlled LMS schema upgrade.' );
        }
        return true;
    }

    /**
     * The seven Pandrator tables' CREATE statements (TR-63a1 bindings,
     * TR-63a2 subtitle review and TR-63a3 subtitle imports), keyed by
     * table suffix. install() and the per-scope ensure steps share this
     * single DDL source.
     *
     * @return array<string,string>
     */
    private static function pandrator_table_sqls() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $sqls = [];
        $table = $wpdb->prefix . 'iarf_lms_pandrator_bindings';
        $sqls['iarf_lms_pandrator_bindings'] = "CREATE TABLE $table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            course_id bigint(20) NOT NULL,
            entity_type varchar(16) NOT NULL,
            entity_id bigint(20) NOT NULL,
            timeline_group varchar(64) NOT NULL,
            source_track_id bigint(20) NOT NULL,
            source_hash char(64) NOT NULL,
            main_track_id bigint(20) DEFAULT 0 NOT NULL,
            main_source_id bigint(20) DEFAULT 0 NOT NULL,
            main_library_version_id bigint(20) DEFAULT 0 NOT NULL,
            main_source_hash char(64) DEFAULT '' NOT NULL,
            pandrator_project_id char(36) NOT NULL,
            translation_project_id char(36) NOT NULL,
            translation_project_revision bigint(20) NOT NULL,
            source_content_hash char(64) NOT NULL,
            bound_by bigint(20) DEFAULT 0 NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY binding_identity (course_id, entity_type, entity_id, timeline_group),
            KEY translation_project (translation_project_id),
            KEY course_timeline (course_id, entity_type, entity_id, timeline_group)
        ) ENGINE=InnoDB $charset_collate;";
        $table = $wpdb->prefix . 'iarf_lms_pandrator_binding_languages';
        $sqls['iarf_lms_pandrator_binding_languages'] = "CREATE TABLE $table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            binding_id bigint(20) NOT NULL,
            language_code varchar(35) NOT NULL,
            pandrator_target_language varchar(35) NOT NULL,
            branch_id char(36) NOT NULL,
            branch_session_id char(36) NOT NULL,
            last_import_json longtext DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY binding_language (binding_id, language_code),
            UNIQUE KEY branch (branch_id),
            KEY binding_branch (binding_id, branch_id)
        ) ENGINE=InnoDB $charset_collate;";
        $table = $wpdb->prefix . 'iarf_lms_pandrator_items';
        $sqls['iarf_lms_pandrator_items'] = "CREATE TABLE $table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            binding_id bigint(20) NOT NULL,
            language_code varchar(35) NOT NULL,
            network_language varchar(35) NOT NULL DEFAULT '',
            branch_id char(36) NOT NULL,
            source_track_id bigint(20) NOT NULL,
            course_id bigint(20) NOT NULL,
            entity_type varchar(16) NOT NULL,
            entity_id bigint(20) NOT NULL,
            timeline_group varchar(64) NOT NULL,
            session_id bigint(20) DEFAULT 0 NOT NULL,
            source_title varchar(191) DEFAULT '' NOT NULL,
            course_title varchar(191) DEFAULT '' NOT NULL,
            session_title varchar(191) DEFAULT '' NOT NULL,
            live_mode varchar(6) DEFAULT NULL,
            live_version_id bigint(20) DEFAULT NULL,
            live_artifact_id char(36) DEFAULT NULL,
            live_revision_id char(36) DEFAULT NULL,
            live_pandrator_revision int(11) DEFAULT NULL,
            live_content_hash char(64) DEFAULT '' NOT NULL,
            withdrawn_artifact_id char(36) DEFAULT NULL,
            branch_trashed tinyint(1) DEFAULT 0 NOT NULL,
            source_repinned tinyint(1) DEFAULT 0 NOT NULL,
            source_hash char(64) DEFAULT '' NOT NULL,
            source_changed_flag tinyint(1) DEFAULT 0 NOT NULL,
            working_json longtext DEFAULT NULL,
            revision bigint(20) DEFAULT 0 NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY item_identity (binding_id, language_code),
            KEY branch (branch_id),
            KEY course_language (course_id, language_code),
            KEY source_track (source_track_id)
        ) ENGINE=InnoDB $charset_collate;";
        $table = $wpdb->prefix . 'iarf_lms_pandrator_passage_cache';
        $sqls['iarf_lms_pandrator_passage_cache'] = "CREATE TABLE $table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            item_id bigint(20) NOT NULL,
            branch_id char(36) NOT NULL,
            head_artifact_id char(36) DEFAULT NULL,
            head_revision_id char(36) DEFAULT NULL,
            head_revision int(11) DEFAULT NULL,
            head_content_hash char(64) DEFAULT '' NOT NULL,
            head_composition_hash char(64) DEFAULT NULL,
            head_created_at datetime DEFAULT NULL,
            head_attribution_json longtext DEFAULT NULL,
            source_artifact_id char(36) DEFAULT NULL,
            source_content_hash char(64) DEFAULT '' NOT NULL,
            passages_json longtext NOT NULL,
            read_at datetime DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY item_cache (item_id),
            KEY branch_head (branch_id, head_artifact_id)
        ) ENGINE=InnoDB $charset_collate;";
        $table = $wpdb->prefix . 'iarf_lms_pandrator_versions';
        $sqls['iarf_lms_pandrator_versions'] = "CREATE TABLE $table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            item_id bigint(20) NOT NULL,
            binding_id bigint(20) NOT NULL,
            language_code varchar(35) NOT NULL,
            branch_id char(36) NOT NULL,
            source_track_id bigint(20) NOT NULL,
            mode varchar(10) NOT NULL,
            written_by bigint(20) DEFAULT NULL,
            accepted_by bigint(20) DEFAULT NULL,
            accepted_at datetime DEFAULT NULL,
            accepted_via varchar(6) DEFAULT NULL,
            published_by bigint(20) DEFAULT NULL,
            worker varchar(80) DEFAULT NULL,
            machine_check_json longtext DEFAULT NULL,
            source_hash char(64) DEFAULT '' NOT NULL,
            head_artifact_id char(36) DEFAULT NULL,
            head_revision_id char(36) DEFAULT NULL,
            pandrator_revision int(11) DEFAULT NULL,
            passages_json longtext DEFAULT NULL,
            english_hashes_json longtext DEFAULT NULL,
            attribution_json longtext DEFAULT NULL,
            published_at datetime NOT NULL,
            replaced_at datetime DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY item_history (item_id, id),
            KEY branch_head (branch_id, head_artifact_id)
        ) ENGINE=InnoDB $charset_collate;";
        $table = $wpdb->prefix . 'iarf_lms_pandrator_outbox';
        $sqls['iarf_lms_pandrator_outbox'] = "CREATE TABLE $table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            item_id bigint(20) NOT NULL,
            binding_id bigint(20) NOT NULL,
            language_code varchar(35) NOT NULL,
            branch_id char(36) NOT NULL,
            item_ref varchar(64) NOT NULL,
            entry_kind varchar(16) DEFAULT 'apply' NOT NULL,
            intent varchar(16) NOT NULL,
            idempotency_key char(36) NOT NULL,
            state varchar(12) DEFAULT 'waiting' NOT NULL,
            attempts int(11) DEFAULT 0 NOT NULL,
            next_attempt_at datetime DEFAULT NULL,
            last_error_code varchar(64) DEFAULT '' NOT NULL,
            base_head_artifact_id char(36) DEFAULT NULL,
            base_head_revision int(11) DEFAULT NULL,
            body_json longtext NOT NULL,
            meta_json longtext DEFAULT NULL,
            request_hash char(64) NOT NULL,
            actor_user_id bigint(20) NOT NULL,
            written_by bigint(20) DEFAULT NULL,
            accepted_by bigint(20) DEFAULT NULL,
            accepted_via varchar(6) DEFAULT NULL,
            written_as varchar(10) DEFAULT '' NOT NULL,
            via varchar(6) DEFAULT '' NOT NULL,
            worker varchar(80) DEFAULT NULL,
            note varchar(2000) DEFAULT '' NOT NULL,
            source_hash char(64) NOT NULL,
            revision_before bigint(20) DEFAULT 0 NOT NULL,
            mode varchar(10) DEFAULT '' NOT NULL,
            check_json longtext DEFAULT NULL,
            result_json longtext DEFAULT NULL,
            error_json longtext DEFAULT NULL,
            sent_at datetime DEFAULT NULL,
            finished_at datetime DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY branch_order (branch_id, state, id),
            KEY item_state (item_id, state, id),
            KEY due (state, next_attempt_at, id)
        ) ENGINE=InnoDB $charset_collate;";
        $table = $wpdb->prefix . 'iarf_lms_pandrator_imports';
        $sqls['iarf_lms_pandrator_imports'] = "CREATE TABLE $table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            binding_id bigint(20) NOT NULL,
            item_id bigint(20) DEFAULT NULL,
            language_code varchar(35) NOT NULL,
            branch_id char(36) NOT NULL,
            translation_project_id char(36) NOT NULL DEFAULT '',
            expected_head_artifact_id char(36) NOT NULL,
            expected_head_revision int(11) DEFAULT NULL,
            origin varchar(16) DEFAULT 'application' NOT NULL,
            outbox_entry_id bigint(20) DEFAULT NULL,
            actor_user_id bigint(20) DEFAULT 0 NOT NULL,
            state varchar(12) DEFAULT 'waiting' NOT NULL,
            attempts int(11) DEFAULT 0 NOT NULL,
            next_attempt_at datetime DEFAULT NULL,
            error_code varchar(64) DEFAULT '' NOT NULL,
            last_error_code varchar(64) DEFAULT '' NOT NULL,
            error_json longtext DEFAULT NULL,
            preview_key char(36) DEFAULT NULL,
            execute_key char(36) DEFAULT NULL,
            operation_id char(36) DEFAULT NULL,
            preview_digest char(64) DEFAULT NULL,
            artifact_id char(36) DEFAULT NULL,
            artifact_sha256 char(64) DEFAULT '' NOT NULL,
            source_translation_revision int(11) DEFAULT NULL,
            library_version_id bigint(20) DEFAULT NULL,
            library_hash char(64) DEFAULT '' NOT NULL,
            track_id bigint(20) DEFAULT NULL,
            content_revision bigint(20) DEFAULT NULL,
            result_json longtext DEFAULT NULL,
            imported_at datetime DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY binding_branch_head (binding_id, language_code, branch_id, expected_head_artifact_id),
            KEY state_due (state, next_attempt_at, id),
            KEY binding_language (binding_id, language_code)
        ) ENGINE=InnoDB $charset_collate;";
        return $sqls;
    }

    /** Create any missing Pandrator tables from the shared DDL (controlled contexts only: the upgrade and the pandrator-schema command). */
    private static function pandrator_create_missing( array $suffixes ) {
        global $wpdb;
        $sqls = self::pandrator_table_sqls();
        foreach ( $suffixes as $suffix ) {
            $table = $wpdb->prefix . $suffix;
            $wpdb->last_error = '';
            $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
            if ( $found === $table ) continue;
            if ( ! function_exists( 'dbDelta' ) ) {
                $upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
                if ( is_file( $upgrade ) ) require_once $upgrade;
            }
            if ( function_exists( 'dbDelta' ) && isset( $sqls[ $suffix ] ) ) dbDelta( $sqls[ $suffix ] );
        }
    }

    /**
     * Create any missing Pandrator binding tables and verify them before
     * publishing their marker. Only the controlled upgrade and the
     * pandrator-schema operator command call this; normal boot never does.
     */
    public static function ensure_pandrator_bindings_schema() {
        self::pandrator_create_missing( [ 'iarf_lms_pandrator_bindings', 'iarf_lms_pandrator_binding_languages' ] );
        global $wpdb;
        $expected = [
            'iarf_lms_pandrator_bindings' => [
                'columns' => [ 'id', 'course_id', 'entity_type', 'entity_id', 'timeline_group', 'source_track_id', 'source_hash', 'main_track_id', 'main_source_id', 'main_library_version_id', 'main_source_hash', 'pandrator_project_id', 'translation_project_id', 'translation_project_revision', 'source_content_hash', 'bound_by', 'created_at', 'updated_at' ],
                'keys' => [ 'binding_identity' ],
            ],
            'iarf_lms_pandrator_binding_languages' => [
                'columns' => [ 'id', 'binding_id', 'language_code', 'pandrator_target_language', 'branch_id', 'branch_session_id', 'last_import_json', 'created_at', 'updated_at' ],
                'keys' => [ 'binding_language', 'branch' ],
            ],
        ];
        foreach ( $expected as $suffix => $shape ) {
            $table = $wpdb->prefix . $suffix;
            $wpdb->last_error = '';
            $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
            if ( $found !== $table || ! empty( $wpdb->last_error ) ) {
                return new WP_Error( 'pandrator_bindings_schema_incomplete', 'The Pandrator binding table ' . $suffix . ' is missing after the controlled LMS schema upgrade.' );
            }
            $wpdb->last_error = '';
            $columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
            if ( ! empty( $wpdb->last_error ) || array_diff( $shape['columns'], $columns ) ) {
                return new WP_Error( 'pandrator_bindings_schema_incomplete', 'Pandrator binding columns are missing in ' . $suffix . '.' );
            }
            $wpdb->last_error = '';
            $indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
            if ( ! empty( $wpdb->last_error ) ) {
                return new WP_Error( 'pandrator_bindings_schema_incomplete', 'Pandrator binding indexes could not be verified in ' . $suffix . '.' );
            }
            $key_names = [];
            foreach ( $indexes as $index ) {
                $index = (array) $index;
                if ( isset( $index['Key_name'] ) ) $key_names[] = (string) $index['Key_name'];
            }
            if ( array_diff( $shape['keys'], array_unique( $key_names ) ) ) {
                return new WP_Error( 'pandrator_bindings_schema_incomplete', 'A Pandrator binding uniqueness key is missing in ' . $suffix . '.' );
            }
        }
        return true;
    }

    /**
     * Create any missing Pandrator subtitle review tables and verify them
     * before publishing their marker. Only the controlled upgrade and the
     * pandrator-schema operator command call this; normal boot never does.
     *
     * @return bool|WP_Error
     */
    public static function ensure_pandrator_review_schema() {
        self::pandrator_create_missing( [ 'iarf_lms_pandrator_items', 'iarf_lms_pandrator_passage_cache', 'iarf_lms_pandrator_versions', 'iarf_lms_pandrator_outbox' ] );
        global $wpdb;
        $expected = [
            'iarf_lms_pandrator_items' => [
                'columns' => [ 'id', 'binding_id', 'language_code', 'network_language', 'branch_id', 'source_track_id', 'course_id', 'entity_type', 'entity_id', 'timeline_group', 'session_id', 'source_title', 'course_title', 'session_title', 'live_mode', 'live_version_id', 'live_artifact_id', 'live_revision_id', 'live_pandrator_revision', 'live_content_hash', 'withdrawn_artifact_id', 'branch_trashed', 'source_repinned', 'source_hash', 'source_changed_flag', 'working_json', 'revision', 'created_at', 'updated_at' ],
                'keys' => [ 'item_identity', 'branch' ],
            ],
            'iarf_lms_pandrator_passage_cache' => [
                'columns' => [ 'id', 'item_id', 'branch_id', 'head_artifact_id', 'head_revision_id', 'head_revision', 'head_content_hash', 'head_composition_hash', 'head_created_at', 'head_attribution_json', 'source_artifact_id', 'source_content_hash', 'passages_json', 'read_at', 'created_at', 'updated_at' ],
                'keys' => [ 'item_cache' ],
            ],
            'iarf_lms_pandrator_versions' => [
                'columns' => [ 'id', 'item_id', 'binding_id', 'language_code', 'branch_id', 'source_track_id', 'mode', 'written_by', 'accepted_by', 'accepted_at', 'accepted_via', 'published_by', 'worker', 'machine_check_json', 'source_hash', 'head_artifact_id', 'head_revision_id', 'pandrator_revision', 'passages_json', 'english_hashes_json', 'attribution_json', 'published_at', 'replaced_at', 'created_at', 'updated_at' ],
                'keys' => [ 'item_history' ],
            ],
            'iarf_lms_pandrator_outbox' => [
                'columns' => [ 'id', 'item_id', 'binding_id', 'language_code', 'branch_id', 'item_ref', 'entry_kind', 'intent', 'idempotency_key', 'state', 'attempts', 'next_attempt_at', 'last_error_code', 'base_head_artifact_id', 'base_head_revision', 'body_json', 'meta_json', 'request_hash', 'actor_user_id', 'written_by', 'accepted_by', 'accepted_via', 'written_as', 'via', 'worker', 'note', 'source_hash', 'revision_before', 'mode', 'check_json', 'result_json', 'error_json', 'sent_at', 'finished_at', 'created_at', 'updated_at' ],
                'keys' => [ 'idempotency_key', 'branch_order' ],
            ],
        ];
        foreach ( $expected as $suffix => $shape ) {
            $table = $wpdb->prefix . $suffix;
            $wpdb->last_error = '';
            $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
            if ( $found !== $table || ! empty( $wpdb->last_error ) ) {
                return new WP_Error( 'pandrator_review_schema_incomplete', 'The Pandrator review table ' . $suffix . ' is missing after the controlled LMS schema upgrade.' );
            }
            $wpdb->last_error = '';
            $columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
            if ( ! empty( $wpdb->last_error ) || array_diff( $shape['columns'], $columns ) ) {
                return new WP_Error( 'pandrator_review_schema_incomplete', 'Pandrator review columns are missing in ' . $suffix . '.' );
            }
            $wpdb->last_error = '';
            $indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
            if ( ! empty( $wpdb->last_error ) ) {
                return new WP_Error( 'pandrator_review_schema_incomplete', 'Pandrator review indexes could not be verified in ' . $suffix . '.' );
            }
            $key_names = [];
            foreach ( $indexes as $index ) {
                $index = (array) $index;
                if ( isset( $index['Key_name'] ) ) $key_names[] = (string) $index['Key_name'];
            }
            if ( array_diff( $shape['keys'], array_unique( $key_names ) ) ) {
                return new WP_Error( 'pandrator_review_schema_incomplete', 'A Pandrator review uniqueness key is missing in ' . $suffix . '.' );
            }
        }
        return true;
    }

    /**
     * Create the Pandrator subtitle import table when missing and verify
     * it before publishing its marker. Only the controlled upgrade and
     * the pandrator-schema operator command call this; normal boot never
     * does.
     *
     * @return bool|WP_Error
     */
    public static function ensure_pandrator_import_schema() {
        self::pandrator_create_missing( [ 'iarf_lms_pandrator_imports' ] );
        global $wpdb;
        $expected = [
            'iarf_lms_pandrator_imports' => [
                'columns' => [ 'id', 'binding_id', 'item_id', 'language_code', 'branch_id', 'translation_project_id', 'expected_head_artifact_id', 'expected_head_revision', 'origin', 'outbox_entry_id', 'actor_user_id', 'state', 'attempts', 'next_attempt_at', 'error_code', 'last_error_code', 'error_json', 'preview_key', 'execute_key', 'operation_id', 'preview_digest', 'artifact_id', 'artifact_sha256', 'source_translation_revision', 'library_version_id', 'library_hash', 'track_id', 'content_revision', 'result_json', 'imported_at', 'created_at', 'updated_at' ],
                'keys' => [ 'binding_branch_head' ],
            ],
        ];
        foreach ( $expected as $suffix => $shape ) {
            $table = $wpdb->prefix . $suffix;
            $wpdb->last_error = '';
            $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
            if ( $found !== $table || ! empty( $wpdb->last_error ) ) {
                return new WP_Error( 'pandrator_import_schema_incomplete', 'The Pandrator import table ' . $suffix . ' is missing after the controlled LMS schema upgrade.' );
            }
            $wpdb->last_error = '';
            $columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
            if ( ! empty( $wpdb->last_error ) || array_diff( $shape['columns'], $columns ) ) {
                return new WP_Error( 'pandrator_import_schema_incomplete', 'Pandrator import columns are missing in ' . $suffix . '.' );
            }
            $wpdb->last_error = '';
            $indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
            if ( ! empty( $wpdb->last_error ) ) {
                return new WP_Error( 'pandrator_import_schema_incomplete', 'Pandrator import indexes could not be verified in ' . $suffix . '.' );
            }
            $key_names = [];
            foreach ( $indexes as $index ) {
                $index = (array) $index;
                if ( isset( $index['Key_name'] ) ) $key_names[] = (string) $index['Key_name'];
            }
            if ( array_diff( $shape['keys'], array_unique( $key_names ) ) ) {
                return new WP_Error( 'pandrator_import_schema_incomplete', 'A Pandrator import uniqueness key is missing in ' . $suffix . '.' );
            }
        }
        return true;
    }

    /**
     * dbDelta compares index names but does not reliably change an existing
     * non-unique index into a unique index. Make that controlled transition
     * explicit after duplicate rows have been consolidated.
     */
    public static function ensure_enrollment_unique_index() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_enrollment';
        $indexes = $wpdb->get_results( "SHOW INDEX FROM {$table}" );
        $has_named_index = false;
        foreach ( $indexes as $index ) {
            if ( $index->Key_name !== 'user_course' ) continue;
            $has_named_index = true;
            if ( (int) $index->Non_unique === 0 ) return true;
        }

        if ( $has_named_index && false === $wpdb->query( "ALTER TABLE {$table} DROP INDEX user_course" ) ) {
            return new WP_Error( 'enrollment_index_migration_failed', 'Could not remove the legacy enrolment index.' );
        }
        if ( false === $wpdb->query(
            "ALTER TABLE {$table} ADD UNIQUE KEY user_course (user_id, course_id)"
        ) ) {
            // Preserve query performance if uniqueness could not be applied.
            $wpdb->query( "ALTER TABLE {$table} ADD KEY user_course (user_id, course_id)" );
            return new WP_Error( 'enrollment_index_migration_failed', 'Could not create the unique enrolment index.' );
        }
        return true;
    }

    /**
     * Artifact rows are retained after removal for auditability. The content
     * hash therefore cannot remain unique: a learner must be able to remove a
     * file and later upload the same bytes again. Uploads are serialized by the
     * locked attempt row and perform an active-row duplicate check.
     */
    public static function ensure_assessment_artifact_content_index() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_assessment_artifacts';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) return true;

        $indexes = (array) $wpdb->get_results( "SHOW INDEX FROM {$table}" );
        $named = array_values( array_filter( $indexes, static function( $index ) {
            return isset( $index->Key_name ) && 'content_hash' === (string) $index->Key_name;
        } ) );
        if ( $named ) {
            usort( $named, static function( $left, $right ) { return (int) $left->Seq_in_index <=> (int) $right->Seq_in_index; } );
            $columns = array_map( static function( $index ) { return (string) $index->Column_name; }, $named );
            $has_unique_part = (bool) array_filter( $named, static function( $index ) { return (int) $index->Non_unique === 0; } );
            if ( ! $has_unique_part && [ 'attempt_id', 'sha256' ] === $columns ) return true;
        }
        if ( $named && false === $wpdb->query( "ALTER TABLE {$table} DROP INDEX content_hash" ) ) {
            return new WP_Error( 'assessment_artifact_index_migration_failed', 'Could not remove the legacy unique artifact hash index.' );
        }
        if ( false === $wpdb->query( "ALTER TABLE {$table} ADD KEY content_hash (attempt_id, sha256)" ) ) {
            return new WP_Error( 'assessment_artifact_index_migration_failed', 'Could not create the artifact hash lookup index.' );
        }
        return true;
    }

    /**
     * Consolidate legacy duplicates before dbDelta adds the authoritative
     * `(user_id, course_id)` unique key.
     */
    public static function migrate_enrollment_uniqueness() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_enrollment';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return true;
        }

        $duplicates = $wpdb->get_results(
            "SELECT user_id, course_id
             FROM {$table}
             GROUP BY user_id, course_id
             HAVING COUNT(*) > 1
             ORDER BY user_id, course_id"
        );
        foreach ( $duplicates as $duplicate ) {
            if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
                return new WP_Error( 'enrollment_migration_unavailable', 'Could not begin the enrolment migration.' );
            }

            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$table}
                 WHERE user_id = %d AND course_id = %d
                 ORDER BY id ASC
                 FOR UPDATE",
                (int) $duplicate->user_id,
                (int) $duplicate->course_id
            ), ARRAY_A );
            if ( count( $rows ) < 2 ) {
                $wpdb->query( 'COMMIT' );
                continue;
            }

            $survivor = array_shift( $rows );
            $status_priority = [ 'pending' => 0, 'cancelled' => 1, 'active' => 2, 'completed' => 3 ];
            $status = (string) ( $survivor['status'] ?? 'pending' );
            $progress = self::decode_progress( $survivor['progress'] ?? '' );
            $date_enrolled = (string) ( $survivor['date_enrolled'] ?? '' );
            $delete_ids = [];
            foreach ( $rows as $row ) {
                $candidate_status = (string) ( $row['status'] ?? 'pending' );
                if ( ( $status_priority[ $candidate_status ] ?? -1 ) > ( $status_priority[ $status ] ?? -1 ) ) {
                    $status = $candidate_status;
                }
                $progress = array_values( array_unique( array_merge(
                    $progress,
                    self::decode_progress( $row['progress'] ?? '' )
                ) ) );
                $candidate_date = (string) ( $row['date_enrolled'] ?? '' );
                if ( $candidate_date !== '' && ( $date_enrolled === '' || $candidate_date < $date_enrolled ) ) {
                    $date_enrolled = $candidate_date;
                }
                $delete_ids[] = (int) $row['id'];
            }

            $updated = $wpdb->update(
                $table,
                [
                    'status'        => $status,
                    'progress'      => wp_json_encode( $progress ),
                    'date_enrolled' => $date_enrolled,
                ],
                [ 'id' => (int) $survivor['id'] ],
                [ '%s', '%s', '%s' ],
                [ '%d' ]
            );
            if ( false === $updated ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'enrollment_migration_failed', 'Could not consolidate an enrolment row.' );
            }

            $placeholders = implode( ',', array_fill( 0, count( $delete_ids ), '%d' ) );
            if ( false === $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$table} WHERE id IN ({$placeholders})",
                ...$delete_ids
            ) ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'enrollment_migration_failed', 'Could not remove duplicate enrolment rows.' );
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'enrollment_migration_failed', 'Could not commit the enrolment migration.' );
            }
        }

        return true;
    }

    private static function decode_progress( $value ) {
        $decoded = json_decode( (string) $value, true );
        if ( ! is_array( $decoded ) ) return [];
        return array_values( array_unique( array_filter( array_map( 'intval', $decoded ) ) ) );
    }

    /**
     * Preserve legacy intent without making any existing course public.
     */
    private static function migrate_course_access_modes() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_courses';

        $wpdb->query(
            "UPDATE {$table}
             SET updated_at = CASE WHEN access_mode <=> (CASE WHEN requires_enrollment = 1 THEN 'enrollment' ELSE 'members' END) THEN updated_at ELSE UTC_TIMESTAMP() END, access_mode = CASE WHEN requires_enrollment = 1 THEN 'enrollment' ELSE 'members' END"
        );
    }

    /**
     * MIGRATION: Converts raw GDrive IDs into Library Version IDs
     */
    private static function migrate_legacy_files_to_versions() {
        global $wpdb;
        $versions_table = $wpdb->prefix . 'free_library_item_versions';
        
        // Ensure Library table exists before migrating
        if ($wpdb->get_var("SHOW TABLES LIKE '$versions_table'") !== $versions_table) {
            return; 
        }

        // 1. Migrate Syllabus (Videos & Subtitles)
        $legacy_syllabus = $wpdb->get_results("SELECT id, gdrive_file_id, original_filename, is_encrypted, subtitle_gdrive_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE file_version_id = 0 AND (gdrive_file_id != '' OR subtitle_gdrive_id != '')");
        
        foreach ($legacy_syllabus as $syl) {
            $updates = [];

            // Main Video
            if (!empty($syl->gdrive_file_id)) {
                $wpdb->insert($versions_table, [
                    'item_id' => 0, // Will be claimed on next sync
                    'source_type' => 'google_drive',
                    'source_value' => $syl->gdrive_file_id,
                    'original_filename' => $syl->original_filename,
                    'is_encrypted' => $syl->is_encrypted,
                    'file_type' => 'video',
                    'version_role' => 'main',
                    'is_primary' => 1,
                    'date_created' => current_time('mysql')
                ]);
                $updates['file_version_id'] = $wpdb->insert_id;
            }

            // Subtitles
            if (!empty($syl->subtitle_gdrive_id)) {
                $wpdb->insert($versions_table, [
                    'item_id' => 0,
                    'source_type' => 'google_drive',
                    'source_value' => $syl->subtitle_gdrive_id,
                    'original_filename' => 'captions.vtt',
                    'is_encrypted' => 0,
                    'file_type' => 'subtitle',
                    'version_role' => 'subtitle',
                    'date_created' => current_time('mysql')
                ]);
                $updates['subtitle_version_id'] = $wpdb->insert_id;
            }

            if (!empty($updates)) {
                $wpdb->update("{$wpdb->prefix}iarf_lms_syllabus", $updates, ['id' => $syl->id]);
            }
        }

        // 2. Migrate Attachments (PDFs, Docs)
        $legacy_atts = $wpdb->get_results("SELECT id, gdrive_file_id, original_filename, is_encrypted FROM {$wpdb->prefix}iarf_lms_attachments WHERE file_version_id = 0 AND gdrive_file_id != ''");
        
        foreach ($legacy_atts as $att) {
            $wpdb->insert($versions_table, [
                'item_id' => 0,
                'source_type' => 'google_drive',
                'source_value' => $att->gdrive_file_id,
                'original_filename' => $att->original_filename,
                'is_encrypted' => $att->is_encrypted,
                'file_type' => 'document',
                'version_role' => 'main',
                'is_primary' => 1,
                'date_created' => current_time('mysql')
            ]);
            
            $wpdb->update("{$wpdb->prefix}iarf_lms_attachments", ['file_version_id' => $wpdb->insert_id], ['id' => $att->id]);
        }
    }
}
