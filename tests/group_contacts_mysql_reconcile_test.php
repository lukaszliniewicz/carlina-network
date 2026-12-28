<?php

/**
 * The end-of-request reconcile of group contacts runs when no transaction is open: on MariaDB, when the
 * server reports none; on MySQL, which has no such report, when the plugin itself has none open.
 *
 *   php tests/group_contacts_mysql_reconcile_test.php
 */

declare(strict_types=1);

$root = dirname( __DIR__ );
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', $root . '/' );
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
}
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {}
}
require_once $root . '/wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-store.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-provider-events.php';

/** A database stand-in: the server's version string, and what the server answers for @@in_transaction. */
$GLOBALS['wpdb'] = new class {
    public string $last_error = '';
    public string $server = '8.0.36';
    /** @var string|null */
    public $open = null;
    public array $sql = [];

    public function db_server_info(): string { return $this->server; }
    public function suppress_errors( bool $on ): bool { return false; }
    public function get_var( string $sql ) {
        $this->sql[] = $sql;
        // As wpdb does: each query starts with no error, and an unknown variable is an error.
        $this->last_error = $this->open === null ? "Unknown system variable 'in_transaction'" : '';
        return $this->open;
    }
    public function query( string $sql ) {
        $this->sql[] = $sql;
        return 1;
    }
};

$failures = [];
$checks = 0;
$check = static function ( bool $ok, string $label ) use ( &$failures, &$checks ): void {
    $checks++;
    if ( ! $ok ) {
        $failures[] = $label;
    }
};
$safe_method = new ReflectionMethod( IARF_Group_Contacts_Provider_Events::class, 'safe_to_work' );
$safe = static fn(): bool => (bool) $safe_method->invoke( null );

// MySQL: no server report, so the plugin's own transactions decide.
$wpdb->server = '8.0.36';
$wpdb->open = null;
$check( $safe() === true, 'MySQL outside a transaction: the reconcile may run' );
$inside = null;
$result = IARF_Group_Contacts_Store::transaction( static function () use ( $safe, &$inside ) {
    $inside = $safe();
    return 'done';
} );
$check( $inside === false, 'MySQL inside the plugin\'s transaction: the reconcile waits' );
$check( $result === 'done', 'the transaction still returns its result' );
$check( $safe() === true, 'MySQL after the plugin\'s transaction ended: the reconcile may run again' );

// MariaDB: the server reports its open transactions, as before.
$wpdb->server = '10.11.6-MariaDB-0ubuntu0.24.04.1';
$wpdb->open = '0';
$check( $safe() === true, 'MariaDB with no open transaction: the reconcile may run' );
$wpdb->open = '1';
$check( $safe() === false, 'MariaDB with an open transaction: the reconcile waits' );
$wpdb->open = null;
$check( $safe() === false, 'MariaDB that cannot answer: the reconcile waits, as before' );

if ( $failures !== [] ) {
    foreach ( $failures as $failure ) {
        fwrite( STDERR, "FAIL: {$failure}\n" );
    }
    exit( 1 );
}
fwrite( STDOUT, "Group contacts reconcile on MySQL and MariaDB: {$checks} checks passed.\n" );
