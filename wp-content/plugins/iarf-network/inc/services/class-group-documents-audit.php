<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Counts the public links Google holds on the files and folders of the groups' Documents. With --apply it takes
 * them off, but only in groups open to their members: a group open to anyone with the link keeps its links.
 *
 * Counting only reads Drive. Removing a link is what the coordinator runs after the owner has agreed.
 */
final class IARF_Group_Documents_Audit {
    private const FOLDER = 'application/vnd.google-apps.folder';
    private const SHORTCUT = 'application/vnd.google-apps.shortcut';
    private const MAX_FOLDERS = 2000;

    /** The groups that have Drive folders connected. */
    public static function groups_with_folders(): array {
        global $wpdb;
        $bp = buddypress();
        $rows = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT group_id FROM {$bp->groups->table_name_groupmeta}
             WHERE meta_key IN (%s, %s) AND meta_value NOT IN (%s, %s, %s)",
            'iarf_gdrive_folders', 'iarf_gdrive_folder_id', '', 'a:0:{}', '0'
        ) );
        return array_map( 'intval', (array) $rows );
    }

    /**
     * Walks each group's folders from their roots and checks every item once.
     *
     * @param int[] $group_ids
     * @return array{applied: bool, totals: array<string,int>, groups: list<array<string,mixed>>}
     */
    public static function run( IARF_GDrive_Service $service, array $group_ids, bool $apply, int $max_folders = self::MAX_FOLDERS ): array {
        $totals = [ 'items' => 0, 'public_links' => 0, 'removed' => 0, 'failed' => 0, 'folders_unreadable' => 0, 'truncated' => false ];
        $groups = [];
        foreach ( $group_ids as $group_id ) {
            $group_id = (int) $group_id;
            $setting = IARF_Group_Documents_Access::for_group( $group_id );
            $may_remove = $apply && ! IARF_Group_Documents_Access::grants_links( $setting );
            $row = [ 'group_id' => $group_id, 'setting' => $setting, 'items' => 0, 'public_links' => 0, 'removed' => 0, 'failed' => 0, 'folders_unreadable' => 0, 'truncated' => false ];

            $roots = $service->group_root_ids( $group_id );
            $checked = [];
            foreach ( $roots as $root ) {
                self::check_item( $service, $root, $may_remove, $row, $checked );
            }

            $queue = $roots;
            $listed = [];
            while ( $queue !== [] && count( $listed ) < $max_folders ) {
                $folder = array_shift( $queue );
                if ( isset( $listed[ $folder ] ) ) continue;
                $listed[ $folder ] = true;
                $children = $service->list_files( $folder );
                if ( is_wp_error( $children ) ) {
                    $row['folders_unreadable']++;
                    continue;
                }
                foreach ( $children as $child ) {
                    $child_id = (string) $child->id;
                    if ( (string) $child->mimeType === self::SHORTCUT || isset( $checked[ $child_id ] ) ) continue;
                    self::check_item( $service, $child_id, $may_remove, $row, $checked );
                    if ( (string) $child->mimeType === self::FOLDER ) $queue[] = $child_id;
                }
            }

            // A walk that stops at the folder limit says so: the folders still waiting were not counted.
            $row['truncated'] = array_diff( $queue, array_keys( $listed ) ) !== [];
            if ( $row['truncated'] ) $totals['truncated'] = true;

            foreach ( [ 'items', 'public_links', 'removed', 'failed', 'folders_unreadable' ] as $key ) {
                $totals[ $key ] += $row[ $key ];
            }
            $groups[] = $row;
        }
        return [ 'applied' => $apply, 'totals' => $totals, 'groups' => $groups ];
    }

    /** One item: whether Google holds a public link on it, and if so whether it is taken off. */
    private static function check_item( IARF_GDrive_Service $service, string $item_id, bool $may_remove, array &$row, array &$checked ): void {
        $checked[ $item_id ] = true;
        $row['items']++;
        if ( defined( 'WP_CLI' ) && WP_CLI ) usleep( 100000 );

        $state = $service->has_public_link( $item_id );
        if ( is_wp_error( $state ) ) {
            $row['failed']++;
            return;
        }
        if ( false === $state ) return;

        $row['public_links']++;
        if ( ! $may_remove ) return;
        $removed = $service->revoke_public_link( $item_id );
        if ( is_wp_error( $removed ) ) {
            $row['failed']++;
            return;
        }
        $row['removed']++;
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'iarf-network-docs audit-public-links', static function ( $args, $assoc_args ) {
        unset( $args );
        $service = new IARF_GDrive_Service();
        if ( ! $service->is_active() ) WP_CLI::error( 'Google Drive is not connected.' );
        $group = isset( $assoc_args['group'] ) ? (int) $assoc_args['group'] : 0;
        $group_ids = $group > 0 ? [ $group ] : IARF_Group_Documents_Audit::groups_with_folders();
        $report = IARF_Group_Documents_Audit::run( $service, $group_ids, ! empty( $assoc_args['apply'] ) );
        WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT ) );
    } );
}
