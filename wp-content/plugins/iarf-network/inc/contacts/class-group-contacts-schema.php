<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Tables of the group contacts directory.
 *
 * A group's contacts live only in these tables: nothing here is a post, an
 * activity or a search document, so a record reaches a member only through
 * the contacts routes and their policy.
 */
final class IARF_Group_Contacts_Schema {
    public const DB_VERSION = '6';
    public const VERSION_OPTION = 'iarf_group_contacts_db_version';

    private const TABLES = [
        'contacts'     => 'iarf_group_contacts',
        'emails'       => 'iarf_group_contact_emails',
        'affiliations' => 'iarf_group_contact_affiliations',
        'entries'      => 'iarf_group_contact_entries',
        'links'        => 'iarf_group_contact_links',
        'labels'       => 'iarf_group_contact_labels',
        'label_map'    => 'iarf_group_contact_label_map',
        'audiences'    => 'iarf_group_contact_audiences',
        'changes'      => 'iarf_group_contact_changes',
        'suppressions' => 'iarf_group_contact_suppressions',
        'settings'     => 'iarf_group_contact_settings',
        // Not contacts-only: a member's acceptance of a group feature's
        // statement, one row per feature. Contacts is the first feature.
        'acknowledgements' => 'iarf_group_feature_acknowledgements',
        // Version 3: official groups and their provider's records.
        'external_links' => 'iarf_group_contact_external_links',
        'sharing'        => 'iarf_group_contact_sharing',
        'official'       => 'iarf_group_contact_official',
        'erasures'       => 'iarf_group_contact_provider_erasures',
        // Version 5: every write the Network made to a provider record, kept
        // for 90 days so that a site administrator can undo it.
        'official_history' => 'iarf_group_contact_official_history',
    ];

    /**
     * Columns version 2 added to tables that already existed, so an upgrade
     * whose ALTER failed is tried again instead of being taken as done.
     */
    private const VERSION_2_COLUMNS = [
        'labels'   => [ 'rank' ],
        'entries'  => [ 'label_id' ],
        'settings' => [ 'api_full_until', 'statement', 'statement_required', 'statement_version' ],
    ];

    /** Columns version 3 added to tables that may already exist. */
    private const VERSION_3_COLUMNS = [
        'affiliations'   => [ 'source' ],
        'external_links' => [ 'owned' ],
    ];

    /**
     * Columns version 4 added: whether a provider record is one only a site
     * administrator may share (NULL until the provider has said).
     */
    private const VERSION_4_COLUMNS = [
        'external_links' => [ 'admin_only' ],
        'sharing'        => [ 'admin_only' ],
    ];

    /**
     * Columns version 5 added: whether stewards may share members' and
     * individuals' records themselves, and which includes a steward shared
     * that way, with the site administrator who reviewed each; and the role
     * in which each sharing row was made.
     */
    private const VERSION_5_COLUMNS = [
        'official' => [ 'stewards_share' ],
        'sharing'  => [ 'steward_shared', 'reviewed_by', 'reviewed_at', 'created_role' ],
    ];

    /**
     * Columns version 6 added: which details of a linked record its provider
     * gave at the last fetch, as fingerprints (NULL until the next fetch), so
     * that the group's own details beside them stay when the provider changes.
     */
    private const VERSION_6_COLUMNS = [
        'external_links' => [ 'source_items' ],
    ];

    /** Columns version 3 widened, with the type each must have now. */
    private const VERSION_3_TYPES = [
        'contacts' => [ 'display_name' => 'varchar(255)' ],
    ];

    public static function register_hooks(): void {
        add_action( 'init', [ __CLASS__, 'maybe_install' ], 5 );
    }

    /** Prefixed name of one contacts table. */
    public static function table( string $name ): string {
        global $wpdb;
        if ( ! isset( self::TABLES[ $name ] ) ) {
            throw new InvalidArgumentException( 'Unknown group contacts table.' );
        }
        return $wpdb->prefix . self::TABLES[ $name ];
    }

    /** @return array<string,string> Short name to prefixed table name. */
    public static function tables(): array {
        $tables = [];
        foreach ( array_keys( self::TABLES ) as $name ) {
            $tables[ $name ] = self::table( $name );
        }
        return $tables;
    }

    /** Whether an incomplete schema was reported in this request already. */
    private static $reported = false;

    public static function maybe_install(): void {
        if ( self::is_current() ) return;
        self::install();
        // The version advances only once every table and every column added
        // or widened since version 1 answers, so a failed or partial
        // installation or upgrade is tried again on the next request. Until
        // then contacts stay closed (see is_current()).
        $missing = self::missing();
        if ( ! $missing ) {
            // A backfill the storage refused is tried again next time.
            if ( self::backfill_created_roles() ) {
                update_option( self::VERSION_OPTION, self::DB_VERSION );
            } elseif ( ! self::$reported ) {
                self::$reported = true;
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- An operator must learn why contacts stay closed.
                error_log( 'iarf-network: group contacts stay closed: the roles of existing sharing rows could not be filled in.' );
            }
            return;
        }
        if ( ! self::$reported ) {
            self::$reported = true;
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- An operator must learn why contacts stay closed.
            error_log( 'iarf-network: group contacts stay closed: the database schema is incomplete. Missing: ' . implode( ', ', $missing ) . '.' );
        }
    }

    /**
     * Whether the tables are at this version. Everything that opens contacts
     * asks this first, so no query is written for columns that may not exist.
     */
    public static function is_current(): bool {
        return get_option( self::VERSION_OPTION ) === self::DB_VERSION;
    }

    public static function ready(): bool {
        foreach ( array_keys( self::TABLES ) as $name ) {
            if ( ! self::has_table( $name ) ) return false;
        }
        return true;
    }

    /**
     * Whether every table the records themselves live in exists: all but
     * the history of writes to official records, which an upgrade may still
     * be creating while the records' own upkeep goes on.
     */
    public static function records_ready(): bool {
        foreach ( array_keys( self::TABLES ) as $name ) {
            if ( 'official_history' !== $name && ! self::has_table( $name ) ) return false;
        }
        return true;
    }

    /** Whether one contacts table exists, by its short name. */
    public static function has_table( string $name ): bool {
        global $wpdb;
        $table = self::table( $name );
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
    }

    /**
     * What keeps the schema from this version: the tables, then the columns
     * (table.column) added since version 1, that do not answer, then the
     * columns widened since then that still have their old type (named with
     * the type they need). Read it only when is_current() is false; it asks
     * the database once per name.
     *
     * @return string[]
     */
    public static function missing(): array {
        global $wpdb;
        $missing = [];
        foreach ( array_keys( self::TABLES ) as $name ) {
            if ( ! self::has_table( $name ) ) $missing[] = self::table( $name );
        }
        foreach ( [ self::VERSION_2_COLUMNS, self::VERSION_3_COLUMNS, self::VERSION_4_COLUMNS, self::VERSION_5_COLUMNS, self::VERSION_6_COLUMNS ] as $added ) {
            foreach ( $added as $name => $columns ) {
                $table = self::table( $name );
                if ( in_array( $table, $missing, true ) ) continue;
                foreach ( $columns as $column ) {
                    if ( null === $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ) ) ) $missing[] = $table . '.' . $column;
                }
            }
        }
        foreach ( self::VERSION_3_TYPES as $name => $columns ) {
            $table = self::table( $name );
            if ( in_array( $table, $missing, true ) ) continue;
            foreach ( $columns as $column => $type ) {
                $row = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ), ARRAY_A );
                if ( ! is_array( $row ) || strtolower( (string) ( $row['Type'] ?? '' ) ) !== $type ) $missing[] = $table . '.' . $column . ' (' . $type . ')';
            }
        }
        return $missing;
    }

    /**
     * Version 5 records the role in which each sharing row was made. Rows
     * written before the column existed take it once, on the upgrade, from
     * their maker's role at that moment: site_admin for a site administrator,
     * steward otherwise. False when the storage refused, so the upgrade is
     * tried again.
     */
    private static function backfill_created_roles(): bool {
        global $wpdb;
        $table = self::table( 'sharing' );
        $makers = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT created_by FROM %i WHERE created_role = ''", $table ) );
        if ( ! $makers ) return true;
        $admins = array_values( array_filter( array_map( 'intval', $makers ), static fn( $user_id ) => IARF_Group_Contacts_Official_Locks::is_site_admin( $user_id ) ) );
        if ( $admins ) {
            $in = implode( ',', $admins );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A list of intval() user ids.
            if ( false === $wpdb->query( $wpdb->prepare( "UPDATE %i SET created_role = 'site_admin' WHERE created_role = '' AND created_by IN ( {$in} )", $table ) ) ) return false;
        }
        return false !== $wpdb->query( $wpdb->prepare( "UPDATE %i SET created_role = 'steward' WHERE created_role = ''", $table ) );
    }

    public static function install(): void {
        global $wpdb;
        if ( ! function_exists( 'dbDelta' ) ) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        $charset_collate = $wpdb->get_charset_collate();
        foreach ( self::definitions() as $name => $columns ) {
            dbDelta( 'CREATE TABLE ' . self::table( $name ) . " (\n" . $columns . "\n) {$charset_collate};" );
        }
    }

    /** @return array<string,string> Column and key definitions in dbDelta's layout. */
    private static function definitions(): array {
        return [
            'contacts' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL,
kind varchar(20) NOT NULL DEFAULT 'person',
display_name varchar(255) NOT NULL DEFAULT '',
sort_name varchar(190) NOT NULL DEFAULT '',
parent_id bigint(20) unsigned DEFAULT NULL,
stage varchar(40) NOT NULL DEFAULT 'identified',
notes longtext,
location varchar(190) NOT NULL DEFAULT '',
country varchar(100) NOT NULL DEFAULT '',
website varchar(500) NOT NULL DEFAULT '',
phones longtext,
web_profiles longtext,
languages longtext,
contact_guidance text,
known_by longtext,
lead_user_id bigint(20) unsigned DEFAULT NULL,
next_step text,
next_step_due date DEFAULT NULL,
verified_month varchar(7) NOT NULL DEFAULT '',
sources text,
view_restricted tinyint(1) NOT NULL DEFAULT 0,
edit_restricted tinyint(1) NOT NULL DEFAULT 0,
revision int(10) unsigned NOT NULL DEFAULT 1,
created_by bigint(20) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
updated_at datetime NOT NULL,
deleted_at datetime DEFAULT NULL,
deleted_by bigint(20) unsigned DEFAULT NULL,
PRIMARY KEY  (id),
KEY group_kind (group_id,deleted_at,kind),
KEY group_sort (group_id,sort_name),
KEY group_due (group_id,next_step_due),
KEY lead_user (lead_user_id)",

            'emails' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
contact_id bigint(20) unsigned NOT NULL,
group_id bigint(20) unsigned NOT NULL,
email varchar(190) NOT NULL,
label varchar(60) NOT NULL DEFAULT '',
is_primary tinyint(1) NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
KEY group_email (group_id,email),
KEY email (email),
KEY contact_id (contact_id)",

            // source '' is the group's own; 'provider' is owned by the
            // record's provider: at most one per person, the current organisation.
            'affiliations' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL,
person_id bigint(20) unsigned NOT NULL,
organisation_id bigint(20) unsigned NOT NULL,
role_title varchar(190) NOT NULL DEFAULT '',
is_current tinyint(1) NOT NULL DEFAULT 1,
source varchar(20) NOT NULL DEFAULT '',
note text,
created_by bigint(20) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY person_id (person_id),
KEY organisation_id (organisation_id)",

            // label_id is the entry's own level, a ranked label; NULL follows the record.
            'entries' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL,
contact_id bigint(20) unsigned NOT NULL,
occurred_on date NOT NULL,
kind varchar(20) NOT NULL DEFAULT 'note',
summary longtext,
participants longtext,
view_restricted tinyint(1) NOT NULL DEFAULT 0,
label_id bigint(20) unsigned NULL DEFAULT NULL,
revision int(10) unsigned NOT NULL DEFAULT 1,
created_by bigint(20) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
updated_at datetime NOT NULL,
deleted_at datetime DEFAULT NULL,
deleted_by bigint(20) unsigned DEFAULT NULL,
PRIMARY KEY  (id),
KEY contact_date (contact_id,occurred_on),
KEY group_date (group_id,occurred_on),
KEY label_id (label_id)",

            'links' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL,
owner_type varchar(20) NOT NULL,
owner_id bigint(20) unsigned NOT NULL,
target_type varchar(20) NOT NULL,
target_ref varchar(1000) NOT NULL,
label varchar(190) NOT NULL DEFAULT '',
created_by bigint(20) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY owner (owner_type,owner_id),
KEY target (target_type,target_ref(120))",

            // A rank of 1 to 4 makes a label a sensitivity level; 0 is an
            // ordinary label. Ranks are unique within a group.
            'labels' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL,
label varchar(100) NOT NULL,
`rank` tinyint(3) unsigned NOT NULL DEFAULT 0,
view_restricted tinyint(1) NOT NULL DEFAULT 0,
edit_restricted tinyint(1) NOT NULL DEFAULT 0,
kept_from_external tinyint(1) NOT NULL DEFAULT 0,
default_person tinyint(1) NOT NULL DEFAULT 0,
default_organisation tinyint(1) NOT NULL DEFAULT 0,
revision int(10) unsigned NOT NULL DEFAULT 1,
created_by bigint(20) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY group_label (group_id,label),
KEY group_rank (group_id,`rank`)",

            'label_map' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
contact_id bigint(20) unsigned NOT NULL,
label_id bigint(20) unsigned NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY contact_label (contact_id,label_id),
KEY label_id (label_id)",

            // One row per role or person admitted to one right on one object.
            // A restricted object with no rows is open to managers only.
            'audiences' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL,
object_type varchar(20) NOT NULL,
object_id bigint(20) unsigned NOT NULL,
capability varchar(20) NOT NULL,
principal_type varchar(10) NOT NULL,
principal varchar(40) NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY audience_entry (object_type,object_id,capability,principal_type,principal),
KEY group_principal (group_id,principal_type,principal)",

            // Field names and ids only: never a value or an address.
            'changes' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL,
object_type varchar(20) NOT NULL,
object_id bigint(20) unsigned DEFAULT NULL,
action varchar(40) NOT NULL,
changed_fields text,
via varchar(10) NOT NULL DEFAULT 'app',
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY group_created (group_id,created_at),
KEY object (object_type,object_id)",

            // group_id 0 is site-wide. Addresses are kept as keyed hashes only.
            'suppressions' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL DEFAULT 0,
email_hmac char(64) NOT NULL,
reason varchar(20) NOT NULL DEFAULT 'erased',
created_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY group_hmac (group_id,email_hmac)",

            // One row per group once its admins have saved the settings. Kept
            // out of group meta, which other code reads wholesale, and written
            // with a revision test so a stale save cannot loosen anything.
            'settings' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL,
revision int(10) unsigned NOT NULL DEFAULT 1,
restrict_by varchar(20) NOT NULL DEFAULT 'editors',
entry_editing varchar(20) NOT NULL DEFAULT 'authors',
include_inherited tinyint(1) NOT NULL DEFAULT 0,
api_access varchar(20) NOT NULL DEFAULT 'read_write',
calendar varchar(20) NOT NULL DEFAULT 'neutral',
guidance text,
api_full_until datetime NULL DEFAULT NULL,
statement text NULL,
statement_required tinyint(1) NOT NULL DEFAULT 0,
statement_version int(10) unsigned NOT NULL DEFAULT 0,
updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY group_id (group_id)",

            // The latest version each member accepted, one row per member and
            // feature. A member who leaves loses theirs.
            'acknowledgements' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL,
feature varchar(40) NOT NULL,
user_id bigint(20) unsigned NOT NULL,
version int(10) unsigned NOT NULL,
accepted_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY group_feature_user (group_id,feature,user_id),
KEY user_id (user_id)",

            // A mirror: a group record linked to one provider record. status
            // is linked, departed (in the trash, no longer shared) or
            // remembered (kept as the group's own, the provider id still
            // known). scopes and owned are JSON lists: the scope ids that hold
            // the record, and the record's fields the provider owns. rel_* is
            // the provider's organisation of a person, or parent of an
            // organisation. A provider record has at most one linked row per
            // group, and any number of departed or remembered ones (a record
            // that changed kind leaves its old mirror behind, still linked to
            // it so an erasure reaches it): the reconcile keeps that rule
            // under the group's lock, so group_record is not unique.
            'external_links' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
contact_id bigint(20) unsigned NOT NULL,
group_id bigint(20) unsigned NOT NULL,
provider varchar(40) NOT NULL,
external_type varchar(40) NOT NULL,
external_id varchar(64) NOT NULL,
external_revision int(10) unsigned NOT NULL DEFAULT 0,
status varchar(20) NOT NULL DEFAULT 'linked',
scopes text,
via_type varchar(40) NOT NULL DEFAULT '',
via_id varchar(64) NOT NULL DEFAULT '',
rel_type varchar(40) NOT NULL DEFAULT '',
rel_id varchar(64) NOT NULL DEFAULT '',
rel_role varchar(190) NOT NULL DEFAULT '',
owned text,
admin_only tinyint(1) DEFAULT NULL,
source_items text,
linked_by bigint(20) unsigned NOT NULL DEFAULT 0,
linked_at datetime NOT NULL,
checked_at datetime DEFAULT NULL,
PRIMARY KEY  (id),
UNIQUE KEY contact_provider (contact_id,provider),
KEY group_record (group_id,provider,external_type,external_id),
KEY provider_record (provider,external_type,external_id)",

            // A provider record a group includes or excludes by hand, or one
            // a steward asked to include (request, then include or declined
            // once a site administrator decides: approved_* record who and
            // when). The name and admin_only are kept for the admin list and
            // refreshed by the reconcile. created_role is the role its maker
            // acted in (site_admin or steward), written with created_by
            // whenever the mode is, so a site administrator's exclude stays
            // theirs whatever later becomes of their role or account.
            // steward_shared marks an include of an admin_only record a
            // steward made where the group lets stewards share such records;
            // reviewed_* say which site administrator looked at it since, and
            // when.
            'sharing' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL,
provider varchar(40) NOT NULL,
external_type varchar(40) NOT NULL,
external_id varchar(64) NOT NULL,
mode varchar(20) NOT NULL,
display_name varchar(255) NOT NULL DEFAULT '',
admin_only tinyint(1) DEFAULT NULL,
created_by bigint(20) unsigned NOT NULL DEFAULT 0,
created_role varchar(20) NOT NULL DEFAULT '',
created_at datetime NOT NULL,
approved_by bigint(20) unsigned DEFAULT NULL,
approved_at datetime DEFAULT NULL,
steward_shared tinyint(1) NOT NULL DEFAULT 0,
reviewed_by bigint(20) unsigned DEFAULT NULL,
reviewed_at datetime DEFAULT NULL,
PRIMARY KEY  (id),
UNIQUE KEY group_record (group_id,provider,external_type,external_id),
KEY provider_record (provider,external_type,external_id)",

            // A group made official: its provider and scopes. Kept apart from
            // the settings row, whose revision guards group admins' saves, so
            // the reconcile's bookkeeping never makes those saves fail. due_at
            // is when a reconcile became owed (NULL when none), attempts the
            // failed runs in a row, detail a JSON summary of the last run.
            // stewards_share lets the group's stewards include and keep out
            // members' and individuals' records themselves.
            'official' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL,
provider varchar(40) NOT NULL,
scopes text,
scope_labels text,
revision int(10) unsigned NOT NULL DEFAULT 1,
official_by bigint(20) unsigned NOT NULL DEFAULT 0,
official_at datetime NOT NULL,
updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
updated_at datetime NOT NULL,
due_at datetime DEFAULT NULL,
attempts int(10) unsigned NOT NULL DEFAULT 0,
reconciled_at datetime DEFAULT NULL,
status varchar(30) NOT NULL DEFAULT '',
detail text,
stewards_share tinyint(1) NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
UNIQUE KEY group_id (group_id),
KEY provider_due (provider,due_at)",

            // Provider records erased at the provider, queued until every
            // mirror that holds or remembers them is purged.
            'erasures' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
provider varchar(40) NOT NULL,
external_type varchar(40) NOT NULL,
external_id varchar(64) NOT NULL,
queued_at datetime NOT NULL,
attempts int(10) unsigned NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
UNIQUE KEY provider_record (provider,external_type,external_id)",

            // One row per write the Network made to a provider record: the
            // values of exactly the keys written, before and after, as JSON
            // objects in the provider's shapes (addresses lower-cased).
            // group_id 0 is a site administrator's write outside any group;
            // contact_id the group's mirror, if any. undo_of names the row an
            // undo reversed; undone_* who undid this one, and when. Rows go
            // after 90 days, undone or not.
            'official_history' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
group_id bigint(20) unsigned NOT NULL DEFAULT 0,
contact_id bigint(20) unsigned DEFAULT NULL,
provider varchar(40) NOT NULL,
external_type varchar(40) NOT NULL,
external_id varchar(64) NOT NULL,
display_name varchar(255) NOT NULL DEFAULT '',
fields_before longtext NOT NULL,
fields_after longtext NOT NULL,
revision_before int(10) unsigned NOT NULL,
revision_after int(10) unsigned NOT NULL,
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
role varchar(20) NOT NULL,
via varchar(10) NOT NULL DEFAULT 'app',
created_at datetime NOT NULL,
undo_of bigint(20) unsigned DEFAULT NULL,
undone_by bigint(20) unsigned DEFAULT NULL,
undone_at datetime DEFAULT NULL,
PRIMARY KEY  (id),
KEY group_created (group_id,created_at),
KEY record (provider,external_type,external_id),
KEY contact (contact_id),
KEY created (created_at)",
        ];
    }
}
