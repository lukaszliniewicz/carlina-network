<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Answers "are these tables current?" from one stored version, without a query.
 *
 * A feature writes its version option only after its tables were inspected and
 * found complete: its installer on activation, or its migration command after
 * the audit. Ordinary requests trust that answer. The activation installers and
 * the repair commands inspect the tables themselves, so a missing table is never
 * hidden by a current version and still gets a clear answer from the feature.
 */
final class IARF_Schema_Version {
    /**
     * Version options that autoload, so that the answer costs no query on a site
     * without a persistent object cache. Installations written before autoload
     * was set are switched once, by the schema update (IARF_Schema_Installers).
     */
    const AUTOLOADED_OPTIONS = [
        'iarf_chat_db_version',
        'iarf_group_page_redirects_db_version',
        'iarf_external_identity_db_version',
        'iarf_network_rewrite_rules_version',
        'iarf_network_media_db_version',
        'iarf_notification_delivery_db_version',
        'iarf_webhook_event_db_version',
        'iarf_email_reply_capability_db_version',
        'iarf_lms_db_version',
        'iarf_lms_subtitle_drafts_schema_version',
        'iarf_lms_catalogue_image_schema_version',
        'iarf_lms_preview_access_schema_version',
        'iarf_lms_session_cover_schema_version',
        'iarf_lms_resource_reading_starts_schema_version',
        'iarf_lms_learner_note_schema_version',
        'iarf_notification_preferences_version',
        'iarf_personal_meetings_db_version',
    ];

    /** True when the stored version equals the version this code expects. */
    public static function is_current( string $option, string $expected ): bool {
        return '' !== $expected && (string) get_option( $option, '' ) === $expected;
    }

    /**
     * The upgrade path: switches each version option that exists to autoload.
     * Returns true so that the installer runner records it as installed.
     */
    public static function autoload_options(): bool {
        foreach ( self::AUTOLOADED_OPTIONS as $option ) {
            if ( null !== get_option( $option, null ) ) {
                wp_set_option_autoload( $option, true );
            }
        }
        return true;
    }
}
