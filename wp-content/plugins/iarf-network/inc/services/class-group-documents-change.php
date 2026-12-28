<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Who may rename, move, delete or change the files of a group's folder.
 *
 * A group administrator chooses for each folder. Items follow the choice of the folder they lie in, and a
 * subfolder without a choice follows the nearest folder above it that has one. Without any choice the answer is
 * administrators only, which is how it worked before the choice existed. Group managers (administrators,
 * moderators and site administrators) may always change items inside the group's folders; this class decides
 * only for everyone else.
 *
 * A file may be changed by its uploader under "members, their own files". The uploader is a private Drive
 * property written when the Network creates the file; a file without one belongs to nobody in that sense.
 * Folders are changed by members only under "all members", because a folder's contents are not its
 * uploader's alone.
 */
final class IARF_Group_Documents_Change {
    public const ADMINS = 'admins';
    public const MEMBERS_OWN = 'members_own';
    public const ALL_MEMBERS = 'all_members';
    public const GROUP_META = 'iarf_docs_change_policy';
    public const UPLOADER = 'iarf_uploader';

    /** The stored value when it names a choice, otherwise null. */
    public static function valid( $value ): ?string {
        return in_array( $value, [ self::ADMINS, self::MEMBERS_OWN, self::ALL_MEMBERS ], true ) ? (string) $value : null;
    }

    /**
     * The group's explicit choices, folder ID => choice. Entries that do not name a choice are dropped.
     *
     * @return array<string, string>
     */
    public static function stored( int $group_id ): array {
        $map = groups_get_groupmeta( $group_id, self::GROUP_META, true );
        $choices = [];
        foreach ( is_array( $map ) ? $map : [] as $folder_id => $policy ) {
            $folder_id = (string) $folder_id;
            $valid = self::valid( $policy );
            if ( null !== $valid && preg_match( '/^[A-Za-z0-9_-]+$/', $folder_id ) ) $choices[ $folder_id ] = $valid;
        }
        return $choices;
    }

    /** Sets or, with null, removes the choice for one folder. */
    public static function set_folder( int $group_id, string $folder_id, ?string $policy ): bool {
        if ( ! preg_match( '/^[A-Za-z0-9_-]+$/', $folder_id ) ) return false;
        if ( null !== $policy && null === self::valid( $policy ) ) return false;

        $choices = self::stored( $group_id );
        if ( null === $policy ) {
            unset( $choices[ $folder_id ] );
        } else {
            $choices[ $folder_id ] = $policy;
        }
        groups_update_groupmeta( $group_id, self::GROUP_META, $choices );
        return true;
    }

    /**
     * The choice that applies to items in the first folder of the chain.
     *
     * @param string[]             $chain   Folder IDs from the folder itself up to the group's root.
     * @param array<string,string> $choices Explicit choices from stored().
     */
    public static function effective( array $chain, array $choices ): string {
        foreach ( $chain as $folder_id ) {
            if ( isset( $choices[ $folder_id ] ) ) return $choices[ $folder_id ];
        }
        return self::ADMINS;
    }

    /**
     * Whether a member may change an item, given the choice of the folder it lies in. Managers are decided
     * before this is asked.
     */
    public static function may_change( string $policy, bool $is_folder, ?string $uploader, int $user_id ): bool {
        if ( self::ALL_MEMBERS === $policy ) return true;
        if ( self::MEMBERS_OWN !== $policy || $is_folder ) return false;
        return $user_id > 0 && null !== $uploader && $uploader === (string) $user_id;
    }

    /** The uploader recorded on a Drive file's private properties, or null when there is none. */
    public static function uploader_of( $app_properties ): ?string {
        if ( ! is_array( $app_properties ) || ! isset( $app_properties[ self::UPLOADER ] ) ) return null;
        $value = (string) $app_properties[ self::UPLOADER ];
        return '' === $value ? null : $value;
    }

    /** The private properties to write on a file a member creates or uploads. */
    public static function app_properties( int $uploader ): array {
        return $uploader > 0 ? [ self::UPLOADER => (string) $uploader ] : [];
    }
}
