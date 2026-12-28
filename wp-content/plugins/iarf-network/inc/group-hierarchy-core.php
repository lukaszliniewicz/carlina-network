<?php
if ( ! defined( 'ABSPATH' ) ) exit;

function iarf_group_hierarchy_grants_table() {
    global $wpdb;
    return $wpdb->prefix . 'iarf_group_membership_grants';
}

function iarf_group_hierarchy_edges_table() {
    global $wpdb;
    return $wpdb->prefix . 'iarf_group_hierarchy_edges';
}

const IARF_GROUP_HIERARCHY_DB_VERSION = '2.0.0';

/** Installs the tables when the stored version is not the code's. The version is stored only once both tables are there. */
function iarf_group_hierarchy_ensure_schema() {
    if ( get_option( 'iarf_group_hierarchy_db_version' ) === IARF_GROUP_HIERARCHY_DB_VERSION ) {
        return true;
    }
    iarf_group_hierarchy_install();
    if ( ! IARF_Schema_Migrator::tables_exist( iarf_group_hierarchy_grants_table(), iarf_group_hierarchy_edges_table() ) ) {
        error_log( 'iarf-network: group hierarchy tables could not be created.' );
        return false;
    }
    update_option( 'iarf_group_hierarchy_db_version', IARF_GROUP_HIERARCHY_DB_VERSION );
    return true;
}

function iarf_group_hierarchy_install() {
    global $wpdb;

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $grants_table = iarf_group_hierarchy_grants_table();
    $edges_table = iarf_group_hierarchy_edges_table();
    $charset_collate = $wpdb->get_charset_collate();

    $grants_sql = "CREATE TABLE $grants_table (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        group_id bigint(20) NOT NULL,
        user_id bigint(20) NOT NULL,
        source_type varchar(20) NOT NULL,
        source_group_id bigint(20) NOT NULL DEFAULT 0,
        created_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY unique_grant (group_id, user_id, source_type, source_group_id),
        KEY group_user (group_id, user_id),
        KEY source_group (source_group_id, user_id),
        KEY user_id (user_id)
    ) $charset_collate;";

    $edges_sql = "CREATE TABLE $edges_table (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        parent_group_id bigint(20) NOT NULL,
        child_group_id bigint(20) NOT NULL,
        status varchar(20) NOT NULL DEFAULT 'pending',
        is_primary tinyint(1) NOT NULL DEFAULT 0,
        requested_by bigint(20) NOT NULL DEFAULT 0,
        approved_by bigint(20) NOT NULL DEFAULT 0,
        created_at datetime NOT NULL,
        activated_at datetime DEFAULT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY unique_relationship (parent_group_id, child_group_id),
        KEY child_status (child_group_id, status),
        KEY parent_status (parent_group_id, status),
        KEY status (status)
    ) $charset_collate;";

    dbDelta( $grants_sql );
    dbDelta( $edges_sql );
}

function iarf_group_hierarchy_migrate_legacy_parents() {
    global $wpdb;

    if ( get_option( 'iarf_group_hierarchy_edges_migrated' ) === '1' ) return;
    if ( ! function_exists( 'buddypress' ) ) return;

    $bp = buddypress();
    if ( empty( $bp->groups->table_name ) ) return;
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $bp->groups->table_name ) ) !== $bp->groups->table_name ) return;

    $edges_table = iarf_group_hierarchy_edges_table();
    $now = current_time( 'mysql', true );
    $relationships = $wpdb->get_results(
        "SELECT id AS child_group_id, parent_id AS parent_group_id
         FROM {$bp->groups->table_name}
         WHERE parent_id > 0"
    );

    foreach ( $relationships as $relationship ) {
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$edges_table}
                (parent_group_id, child_group_id, status, is_primary, requested_by, approved_by, created_at, activated_at, updated_at)
             VALUES (%d, %d, 'active', 1, 0, 0, %s, %s, %s)
             ON DUPLICATE KEY UPDATE
                status = 'active',
                is_primary = 1,
                activated_at = COALESCE(activated_at, VALUES(activated_at)),
                updated_at = VALUES(updated_at)",
            (int) $relationship->parent_group_id,
            (int) $relationship->child_group_id,
            $now,
            $now,
            $now
        ) );
    }

    update_option( 'iarf_group_hierarchy_edges_migrated', '1' );
}

add_action( 'init', function() {
    // The legacy migration reads the edges table, so it waits until the tables are there.
    if ( iarf_group_hierarchy_ensure_schema() ) {
        iarf_group_hierarchy_migrate_legacy_parents();
    }
}, 10 );
