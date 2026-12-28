<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Who may open a group's Documents: anyone with the link, or the group's members with a Google account.
 *
 * The site sets the rule and a group may override it. A site that has no answer yet decides once, when the
 * answer is first needed: a site that already has group folders keeps "anyone with the link", a site without
 * any starts with members only. The answer is stored, so later changes to the folders do not move it.
 * Changing the setting never touches files that are already shared.
 */
final class IARF_Group_Documents_Access {
    public const ANYONE = 'anyone';
    public const MEMBERS = 'members';
    public const SITE_OPTION = 'iarf_docs_open_to';
    public const GROUP_META = 'iarf_docs_open_to';

    /** The stored value when it names a setting, otherwise null (a group's blank value follows the site). */
    public static function valid( $value ): ?string {
        return in_array( $value, [ self::ANYONE, self::MEMBERS ], true ) ? (string) $value : null;
    }

    /** The site's setting. Fails closed: a value nobody can read means members only. */
    public static function site_setting(): string {
        $stored = self::valid( get_option( self::SITE_OPTION, '' ) );
        if ( null === $stored ) {
            add_option( self::SITE_OPTION, self::has_group_folders() ? self::ANYONE : self::MEMBERS, '', false );
            $stored = self::valid( get_option( self::SITE_OPTION, '' ) );
        }
        return $stored ?? self::MEMBERS;
    }

    /** The setting a group's Documents follow: its own choice, or the site's. */
    public static function for_group( $group_id ): string {
        return self::valid( groups_get_groupmeta( (int) $group_id, self::GROUP_META, true ) ) ?? self::site_setting();
    }

    /** The group's own choice, or '' when it follows the site. */
    public static function group_choice( int $group_id ): string {
        return self::valid( groups_get_groupmeta( $group_id, self::GROUP_META, true ) ) ?? '';
    }

    /** Whether the group's files are open to anyone with the link. */
    public static function grants_links( string $setting ): bool {
        return self::ANYONE === $setting;
    }

    public static function set_site_setting( string $value ): bool {
        $valid = self::valid( $value );
        if ( null === $valid ) return false;
        update_option( self::SITE_OPTION, $valid, false );
        return true;
    }

    /** A blank value makes the group follow the site again. */
    public static function set_group_setting( int $group_id, string $value ): bool {
        if ( '' !== $value && null === self::valid( $value ) ) return false;
        groups_update_groupmeta( $group_id, self::GROUP_META, $value );
        return true;
    }

    private static function has_group_folders(): bool {
        global $wpdb;
        $bp = buddypress();
        $count = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$bp->groups->table_name_groupmeta}
             WHERE meta_key IN (%s, %s) AND meta_value NOT IN (%s, %s, %s)",
            'iarf_gdrive_folders', 'iarf_gdrive_folder_id', '', 'a:0:{}', '0'
        ) );
        return (int) $count > 0;
    }
}
