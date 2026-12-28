<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Addresses that must not be recorded again: people who were erased or who
 * asked not to be recorded.
 *
 * Only a keyed hash of each address is kept. A plain hash of an email address
 * can be reversed by guessing, so the key stays outside the database: the
 * IARF_GROUP_CONTACTS_HMAC_KEY constant when the site defines one, otherwise
 * a key derived from the site's AUTH_KEY. Without either, nothing can be
 * suppressed and the settings screen says so.
 */
final class IARF_Group_Contacts_Suppression {
    public const ERASED = 'erased';
    public const OBJECTED = 'objected';
    public const SITE_WIDE = 0;

    /** Suppression is switched on and a key exists. */
    public static function available(): bool {
        return IARF_Group_Contacts_Settings::suppression_enabled() && null !== self::key();
    }

    public static function normalise( string $email ): string {
        return strtolower( trim( $email ) );
    }

    /** The keyed hash of an address, or null without a key or an address. */
    public static function hash( string $email ): ?string {
        $key = self::key();
        $email = self::normalise( $email );
        if ( null === $key || '' === $email ) return null;
        return hash_hmac( 'sha256', $email, $key );
    }

    /** Whether the address is suppressed for this group or for the whole site. */
    public static function is_suppressed( int $group_id, string $email ): bool {
        global $wpdb;
        if ( ! self::available() ) return false;
        $hash = self::hash( $email );
        if ( null === $hash ) return false;
        $table = IARF_Group_Contacts_Schema::table( 'suppressions' );
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM %i WHERE email_hmac = %s AND group_id IN ( %d, %d ) LIMIT 1",
            $table,
            $hash,
            self::SITE_WIDE,
            $group_id
        ) );
    }

    /**
     * Suppress an address for one group, or for the whole site with
     * SITE_WIDE. Suppressing it twice is not an error.
     */
    public static function suppress( int $group_id, string $email, string $reason ): bool {
        global $wpdb;
        if ( ! self::available() ) return false;
        $hash = self::hash( $email );
        if ( null === $hash ) return false;
        $table = IARF_Group_Contacts_Schema::table( 'suppressions' );
        $group_id = max( 0, $group_id );
        $exists = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE group_id = %d AND email_hmac = %s LIMIT 1", $table, $group_id, $hash ) );
        if ( $exists ) return true;
        return false !== $wpdb->insert( $table, [
            'group_id'   => $group_id,
            'email_hmac' => $hash,
            'reason'     => self::OBJECTED === $reason ? self::OBJECTED : self::ERASED,
            'created_at' => IARF_Group_Contacts_Store::now(),
        ] );
    }

    /**
     * Where the key comes from, for the site administrator: `dedicated` (the
     * constant), `derived` (from AUTH_KEY, which stops matching when the salts
     * are rotated) or `missing`. A constant shorter than 32 characters is
     * ignored, which `dedicated_rejected` reports.
     *
     * @return array{source:string,dedicated_rejected:bool}
     */
    public static function key_status(): array {
        if ( self::dedicated_key() ) return [ 'source' => 'dedicated', 'dedicated_rejected' => false ];
        return [
            'source'             => null !== self::key() ? 'derived' : 'missing',
            'dedicated_rejected' => defined( 'IARF_GROUP_CONTACTS_HMAC_KEY' ),
        ];
    }

    /** @return array{site:int,groups:int} How many addresses are kept out, site-wide and for single groups. */
    public static function counts(): array {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'suppressions' );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT group_id = %d AS site_wide, COUNT(*) AS total FROM %i GROUP BY group_id = %d",
            self::SITE_WIDE,
            $table,
            self::SITE_WIDE
        ), ARRAY_A );
        $counts = [ 'site' => 0, 'groups' => 0 ];
        foreach ( (array) $rows as $row ) {
            $counts[ ! empty( $row['site_wide'] ) ? 'site' : 'groups' ] += (int) $row['total'];
        }
        return $counts;
    }

    private static function dedicated_key(): bool {
        return defined( 'IARF_GROUP_CONTACTS_HMAC_KEY' ) && is_string( IARF_GROUP_CONTACTS_HMAC_KEY ) && strlen( IARF_GROUP_CONTACTS_HMAC_KEY ) >= 32;
    }

    private static function key(): ?string {
        if ( self::dedicated_key() ) {
            return (string) constant( 'IARF_GROUP_CONTACTS_HMAC_KEY' );
        }
        if ( defined( 'AUTH_KEY' ) && is_string( AUTH_KEY ) && self::usable_salt( AUTH_KEY ) ) {
            return hash_hmac( 'sha256', 'iarf-group-contacts-suppression', AUTH_KEY );
        }
        return null;
    }

    /**
     * Whether a salt can key the hashes: long enough, not the placeholder of wp-config-sample.php (which WordPress
     * itself treats as unset), and not a copy of another salt.
     */
    public static function usable_salt( string $salt ): bool {
        if ( strlen( $salt ) < 16 || 'put your unique phrase here' === $salt ) return false;
        foreach ( [ 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ] as $other ) {
            if ( defined( $other ) && is_string( constant( $other ) ) && constant( $other ) === $salt ) return false;
        }
        return true;
    }
}
