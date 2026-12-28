<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Switches, defaults and stored settings of the group contacts directory.
 *
 * The software decides no policy: every value here is a default a site or a
 * group may change. Only the on/off switch is group meta. The settings live
 * in their own table and are read and written only through the contacts
 * settings route, never with the general group settings, which every member
 * of a group can read.
 */
final class IARF_Group_Contacts_Settings {
    public const SITE_OPTION = 'iarf_group_contacts_available';
    public const SUPPRESSION_OPTION = 'iarf_group_contacts_suppression';
    public const AGENTS_SITE_ROUTES_OPTION = 'iarf_group_contacts_agents_site_routes';
    public const FEATURE_META = 'iarf_contacts_enabled';
    // Not `contacts`: another plugin registers that slug on every group.
    public const TAB_SLUG = 'address-book';
    public const GUIDANCE_MAX_LENGTH = 4000;
    public const STATEMENT_MAX_LENGTH = 4000;
    // The feature name under which members accept this directory's statement.
    public const STATEMENT_FEATURE = 'contacts';
    // Ranks 1 to 4 are sensitivity levels; 0 is an ordinary label.
    public const MAX_RANK = 4;

    public const RESTRICT_BY = [ 'editors', 'managers' ];
    public const ENTRY_EDITING = [ 'authors', 'editors' ];
    // `full`: everything the member may do, for a period or for good.
    public const API_ACCESS = [ 'off', 'read', 'read_write', 'full' ];
    public const API_FULL_FOR = [ 'hour', 'day', 'always' ];
    public const CALENDAR = [ 'off', 'neutral' ];
    public const ROLES = [ 'members', 'moderators' ];
    public const KINDS = [ 'person', 'organisation' ];
    public const ENTRY_KINDS = [ 'meeting', 'call', 'email', 'message', 'event', 'note' ];
    public const STAGES = [ 'identified', 'contacted', 'in_conversation', 'working_together', 'dormant', 'not_pursuing' ];

    /** @var array<int,array<string,mixed>> Settings read during this request. */
    private static $loaded = [];

    /** Whether the site offers contacts to its groups at all. Off until switched on. */
    public static function site_available(): bool {
        return '1' === (string) get_option( self::SITE_OPTION, '0' );
    }

    /** Whether erased and objecting people are kept from being recorded again. On unless switched off. */
    public static function suppression_enabled(): bool {
        return '0' !== (string) get_option( self::SUPPRESSION_OPTION, '1' );
    }

    /**
     * Whether a site administrator's agents and API clients may also change
     * what official groups hold. Off unless switched on in the app.
     */
    public static function agents_site_routes(): bool {
        return '1' === (string) get_option( self::AGENTS_SITE_ROUTES_OPTION, '0' );
    }

    public static function group_enabled( int $group_id ): bool {
        return $group_id > 0
            && function_exists( 'groups_get_groupmeta' )
            && '1' === (string) groups_get_groupmeta( $group_id, self::FEATURE_META, true );
    }

    /**
     * Both switches: the site offers contacts and this group has turned them
     * on. Never while the tables are not at this version: contacts stay
     * closed rather than read through columns that may be missing.
     */
    public static function available( int $group_id ): bool {
        return self::site_available() && IARF_Group_Contacts_Schema::is_current() && self::group_enabled( $group_id );
    }

    /** @return array<string,mixed> */
    public static function defaults(): array {
        return [
            'revision'           => 0,
            'configured'         => false,
            'restrict_by'        => 'editors',
            'entry_editing'      => 'authors',
            'include_inherited'  => false,
            'api_access'         => 'read_write',
            'api_full_until'     => null,
            'calendar'           => 'neutral',
            'guidance'           => '',
            'statement'          => '',
            'statement_required' => false,
            'statement_version'  => 0,
        ];
    }

    /**
     * The agent setting in force: `full` given for a period that has passed
     * reads as `read_write`, today's default.
     *
     * @param array<string,mixed> $settings As get() returns them.
     */
    public static function effective_api_access( array $settings ): string {
        $access = (string) ( $settings['api_access'] ?? 'read_write' );
        $until = $settings['api_full_until'] ?? null;
        if ( 'full' === $access && is_string( $until ) && '' !== $until && $until <= IARF_Group_Contacts_Store::now() ) {
            return 'read_write';
        }
        return $access;
    }

    /** @return array{view:array,edit:array,manage:array} Audiences of a group that never saved its settings. */
    public static function default_audiences(): array {
        return [
            'view'   => [ 'roles' => [ 'members' ], 'users' => [] ],
            'edit'   => [ 'roles' => [ 'moderators' ], 'users' => [] ],
            'manage' => [ 'roles' => [], 'users' => [] ],
        ];
    }

    /** @return array<string,mixed> The group's settings, with defaults for anything unset or invalid. */
    public static function get( int $group_id ): array {
        global $wpdb;
        if ( isset( self::$loaded[ $group_id ] ) ) return self::$loaded[ $group_id ];
        $settings = self::defaults();
        if ( $group_id <= 0 || ! IARF_Group_Contacts_Schema::is_current() ) return $settings;

        $table = IARF_Group_Contacts_Schema::table( 'settings' );
        $stored = $wpdb->get_row( $wpdb->prepare(
            "SELECT revision, restrict_by, entry_editing, include_inherited, api_access, api_full_until, calendar, guidance, statement, statement_required, statement_version FROM %i WHERE group_id = %d",
            $table,
            $group_id
        ), ARRAY_A );
        // Revision 0 is the placeholder a label save locks on (see lock()): never saved.
        if ( is_array( $stored ) && (int) $stored['revision'] > 0 ) {
            $settings['configured'] = true;
            $settings['revision'] = max( 1, (int) $stored['revision'] );
            foreach ( [
                'restrict_by'   => self::RESTRICT_BY,
                'entry_editing' => self::ENTRY_EDITING,
                'api_access'    => self::API_ACCESS,
                'calendar'      => self::CALENDAR,
            ] as $key => $allowed ) {
                if ( in_array( $stored[ $key ], $allowed, true ) ) $settings[ $key ] = $stored[ $key ];
            }
            $settings['include_inherited'] = ! empty( $stored['include_inherited'] );
            $settings['guidance'] = (string) $stored['guidance'];
            $until = is_string( $stored['api_full_until'] ) ? trim( $stored['api_full_until'] ) : '';
            $settings['api_full_until'] = 'full' === $settings['api_access'] && '' !== $until && 0 !== strpos( $until, '0000-00-00' ) ? $until : null;
            $settings['statement'] = (string) $stored['statement'];
            $settings['statement_required'] = ! empty( $stored['statement_required'] );
            $settings['statement_version'] = max( 0, (int) $stored['statement_version'] );
        }
        return self::$loaded[ $group_id ] = $settings;
    }

    /**
     * Store the scalar settings if nobody saved them since the caller read
     * them. The caller has validated the values and writes the audiences in
     * the same transaction.
     *
     * @param array<string,mixed> $settings          Values as returned by get().
     * @param int                 $expected_revision The revision the caller read; 0 for a group that never saved.
     * @return int The new revision, or 0 when the settings changed in the meantime.
     */
    public static function store( int $group_id, array $settings, int $expected_revision, int $user_id ): int {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'settings' );
        $until = $settings['api_full_until'] ?? null;
        $values = [
            'restrict_by'        => (string) $settings['restrict_by'],
            'entry_editing'      => (string) $settings['entry_editing'],
            'include_inherited'  => empty( $settings['include_inherited'] ) ? 0 : 1,
            'api_access'         => (string) $settings['api_access'],
            // A period belongs to `full` only; any other value has none.
            'api_full_until'     => 'full' === $settings['api_access'] && is_string( $until ) && '' !== $until ? $until : null,
            'calendar'           => (string) $settings['calendar'],
            'guidance'           => (string) $settings['guidance'],
            'statement'          => (string) ( $settings['statement'] ?? '' ),
            'statement_required' => empty( $settings['statement_required'] ) ? 0 : 1,
            'statement_version'  => max( 0, (int) ( $settings['statement_version'] ?? 0 ) ),
            'updated_by'         => max( 0, $user_id ),
            'updated_at'         => IARF_Group_Contacts_Store::now(),
        ];
        unset( self::$loaded[ $group_id ] );
        $expected_revision = max( 0, $expected_revision );
        // A NULL has to be written as NULL: prepare() would make it an empty string.
        $until_sql = null === $values['api_full_until'] ? 'NULL' : '%s';
        $args = [ $table, $values['restrict_by'], $values['entry_editing'], $values['include_inherited'], $values['api_access'] ];
        if ( null !== $values['api_full_until'] ) $args[] = $values['api_full_until'];
        array_push( $args, $values['calendar'], $values['guidance'], $values['statement'], $values['statement_required'], $values['statement_version'], $values['updated_by'], $values['updated_at'], $group_id, $expected_revision );
        // A first save fills in a placeholder row when there is one.
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The values are in $args, whose length depends on whether api_full_until is NULL.
        $updated = $wpdb->query( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $until_sql is NULL or a placeholder, nothing else.
            "UPDATE %i SET revision = revision + 1, restrict_by = %s, entry_editing = %s, include_inherited = %d, api_access = %s, api_full_until = {$until_sql}, calendar = %s, guidance = %s, statement = %s, statement_required = %d, statement_version = %d, updated_by = %d, updated_at = %s WHERE group_id = %d AND revision = %d",
            $args
        ) );
        if ( 1 === $updated ) return $expected_revision + 1;
        if ( 0 === $expected_revision && false !== $updated ) {
            // The unique key on the group refuses a second first save.
            return false !== $wpdb->insert( $table, [ 'group_id' => $group_id, 'revision' => 1 ] + $values ) ? 1 : 0;
        }
        return 0;
    }

    /**
     * Give the group a settings row to lock, if it has none: a placeholder
     * (revision 0) that reads as settings never saved. Call it outside the
     * transaction that locks, so two first callers cannot deadlock on it.
     */
    public static function ensure_row( int $group_id ): bool {
        global $wpdb;
        return false !== $wpdb->query( $wpdb->prepare(
            'INSERT IGNORE INTO %i (group_id, revision, updated_at) VALUES (%d, 0, %s)',
            IARF_Group_Contacts_Schema::table( 'settings' ),
            $group_id,
            IARF_Group_Contacts_Store::now()
        ) );
    }

    /**
     * Hold the group's settings row until the transaction ends, so that saves
     * which must see each other's result (two levels taking a rank) run one
     * after the other. ensure_row() first.
     */
    public static function lock( int $group_id ): bool {
        global $wpdb;
        return null !== $wpdb->get_var( $wpdb->prepare(
            'SELECT id FROM %i WHERE group_id = %d FOR UPDATE',
            IARF_Group_Contacts_Schema::table( 'settings' ),
            $group_id
        ) );
    }

    /** Read the settings from the database again: after a rolled-back save, and between tests. */
    public static function forget( ?int $group_id = null ): void {
        if ( null === $group_id ) self::$loaded = [];
        else unset( self::$loaded[ $group_id ] );
    }

    /** @return array{view:array,edit:array,manage:array} */
    public static function group_audiences( int $group_id ): array {
        if ( ! self::get( $group_id )['configured'] ) return self::default_audiences();
        $audiences = [];
        foreach ( [ 'view', 'edit', 'manage' ] as $capability ) {
            $audiences[ $capability ] = IARF_Group_Contacts_Store::audience( 'group', $group_id, $capability );
        }
        return $audiences;
    }

    /** @return array<string,string> Stage key to its translated label, in working order. */
    public static function stages(): array {
        return [
            'identified'       => __( 'Identified', 'iarf-network' ),
            'contacted'        => __( 'Contacted', 'iarf-network' ),
            'in_conversation'  => __( 'In conversation', 'iarf-network' ),
            'working_together' => __( 'Working together', 'iarf-network' ),
            'dormant'          => __( 'Dormant', 'iarf-network' ),
            'not_pursuing'     => __( 'Not pursuing', 'iarf-network' ),
        ];
    }
}
