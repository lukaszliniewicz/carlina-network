<?php
if ( ! defined( 'ABSPATH' ) ) exit;

const IARF_NETWORK_MEDIA_DB_VERSION = '1.0.0';

function iarf_network_media_install() {
    global $wpdb;

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $charset_collate = $wpdb->get_charset_collate();

    $objects = $wpdb->prefix . 'iarf_media_objects';
    $sql_objects = "CREATE TABLE $objects (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        uuid char(36) NOT NULL,
        legacy_attachment_id bigint(20) DEFAULT 0,
        owner_user_id bigint(20) DEFAULT 0,
        kind varchar(40) NOT NULL,
        original_name text,
        mime_type varchar(191) DEFAULT '',
        bytes bigint(20) DEFAULT 0,
        checksum_sha256 char(64) DEFAULT '',
        storage_driver varchar(40) DEFAULT '',
        storage_key varchar(512) DEFAULT '',
        encryption_key_id varchar(80) DEFAULT '',
        state varchar(30) DEFAULT 'pending',
        source_generation bigint(20) DEFAULT 1,
        policy_generation bigint(20) DEFAULT 1,
        metadata longtext,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        UNIQUE KEY uuid (uuid),
        KEY legacy_attachment_id (legacy_attachment_id),
        KEY owner_state (owner_user_id, state),
        KEY kind_state (kind, state)
    ) $charset_collate;";
    dbDelta( $sql_objects );

    $variants = $wpdb->prefix . 'iarf_media_variants';
    $sql_variants = "CREATE TABLE $variants (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        object_id bigint(20) NOT NULL,
        profile varchar(80) NOT NULL,
        source_generation bigint(20) DEFAULT 1,
        mime_type varchar(191) DEFAULT '',
        width int(11) DEFAULT 0,
        height int(11) DEFAULT 0,
        bytes bigint(20) DEFAULT 0,
        checksum_sha256 char(64) DEFAULT '',
        storage_driver varchar(40) DEFAULT '',
        storage_key varchar(512) DEFAULT '',
        encryption_key_id varchar(80) DEFAULT '',
        state varchar(30) DEFAULT 'pending',
        error text,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        UNIQUE KEY object_profile (object_id, profile),
        KEY state (state),
        KEY source_generation (object_id, source_generation)
    ) $charset_collate;";
    dbDelta( $sql_variants );

    $references = $wpdb->prefix . 'iarf_media_references';
    $sql_references = "CREATE TABLE $references (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        object_id bigint(20) NOT NULL,
        reference_type varchar(40) NOT NULL,
        reference_id bigint(20) DEFAULT 0,
        reference_sub_id bigint(20) DEFAULT 0,
        role varchar(30) DEFAULT 'attachment',
        visibility varchar(30) DEFAULT 'user_private',
        owner_user_id bigint(20) DEFAULT 0,
        group_id bigint(20) DEFAULT 0,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        UNIQUE KEY object_reference (object_id, reference_type, reference_id, reference_sub_id, role),
        KEY context (reference_type, reference_id),
        KEY group_visibility (group_id, visibility),
        KEY owner_user_id (owner_user_id)
    ) $charset_collate;";
    dbDelta( $sql_references );
}

/** @return string[] */
function iarf_network_media_tables() {
    global $wpdb;
    return [ $wpdb->prefix . 'iarf_media_objects', $wpdb->prefix . 'iarf_media_variants', $wpdb->prefix . 'iarf_media_references' ];
}

/** Installs the tables when the stored version is not the code's. The version is stored only once every table is there. */
function iarf_network_media_ensure_schema() {
    if ( IARF_Schema_Version::is_current( 'iarf_network_media_db_version', IARF_NETWORK_MEDIA_DB_VERSION ) ) {
        return true;
    }

    iarf_network_media_install();
    if ( ! IARF_Schema_Migrator::tables_exist( ...iarf_network_media_tables() ) ) {
        error_log( 'iarf-network: media tables could not be created.' );
        return false;
    }
    update_option( 'iarf_network_media_db_version', IARF_NETWORK_MEDIA_DB_VERSION, true );
    return true;
}
add_action( 'init', 'iarf_network_media_ensure_schema', 5 );
