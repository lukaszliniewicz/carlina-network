<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/tests/fixtures/wp/' );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['meeting_upgrade_contract_options'] = [
    'iarf_group_meetings_db_version' => '1.1.7',
];
$GLOBALS['meeting_upgrade_contract_actions'] = [];

function add_action( string $hook, $callback ): void {
    $GLOBALS['meeting_upgrade_contract_actions'][ $hook ][] = $callback;
}

function get_option( string $name, $default = false ) {
    return $GLOBALS['meeting_upgrade_contract_options'][ $name ] ?? $default;
}

function update_option( string $name, $value ): bool {
    $GLOBALS['meeting_upgrade_contract_options'][ $name ] = $value;
    return true;
}

final class Meeting_Schema_Upgrade_Contract_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $audience_ready = true;
    public bool $reminders_ready = true;

    /** @var array<string, array<string, string>> */
    public array $columns = [
        'wp_iarf_group_meetings' => [
            'id' => 'id bigint(20) NOT NULL AUTO_INCREMENT',
            'start_at' => 'start_at datetime NOT NULL',
        ],
        'wp_iarf_polls' => [
            'id' => 'id bigint(20) NOT NULL AUTO_INCREMENT',
        ],
    ];

    /** @var list<string> */
    public array $queries = [];

    public function get_charset_collate(): string {
        return 'DEFAULT CHARACTER SET utf8mb4';
    }

    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $replacement = is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
            $query = preg_replace( '/%[ids]/', $replacement, $query, 1 ) ?? $query;
        }
        return $query;
    }

    public function get_var( string $query ) {
        $this->queries[] = $query;
        if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $query, $match ) ) {
            return array_key_exists( $match[1], $this->columns ) ? $match[1] : null;
        }
        return null;
    }

    public function get_row( string $query, $output = null ): array {
        unset( $output );
        $this->queries[] = $query;
        if ( str_contains( $query, 'reminders_json' ) ) return $this->reminders_ready ? [ 'Field' => 'reminders_json', 'Type' => 'longtext', 'Null' => 'YES', 'Default' => null ] : [];
        if ( str_contains( $query, 'notification_audience' ) ) return $this->audience_ready ? [ 'Field' => 'notification_audience', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => 'group' ] : [];
        return [ 'Field' => 'start_at', 'Null' => 'YES', 'Default' => null ];
    }

    public function query( string $query ): int {
        $this->queries[] = $query;
        return 1;
    }

    public function apply_db_delta( string $sql ): void {
        if ( ! preg_match( '/CREATE TABLE\s+([^\s(]+)\s*\((.*)\)\s*DEFAULT CHARACTER SET/is', $sql, $match ) ) {
            throw new RuntimeException( 'The fixture received an unexpected dbDelta statement.' );
        }

        $table = trim( $match[1], '`' );
        $definitions = $this->columns[ $table ] ?? [];
        foreach ( preg_split( '/\r?\n/', $match[2] ) ?: [] as $line ) {
            $line = trim( $line, " \t\r\n," );
            if ( '' === $line || preg_match( '/^(?:PRIMARY|UNIQUE|KEY|CONSTRAINT)\b/i', $line ) ) {
                continue;
            }
            if ( preg_match( '/^`?([A-Za-z0-9_]+)`?\s+(.+)$/', $line, $column ) ) {
                $definitions[ $column[1] ] = $column[1] . ' ' . trim( $column[2] );
            }
        }
        $this->columns[ $table ] = $definitions;
    }
}

function dbDelta( string $sql ): void {
    $GLOBALS['wpdb']->apply_db_delta( $sql );
}

function meeting_schema_upgrade_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Meeting schema upgrade contract failed: {$message}\n" );
        exit( 1 );
    }
}

$GLOBALS['wpdb'] = new Meeting_Schema_Upgrade_Contract_DB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/meetings-core.php';

meeting_schema_upgrade_assert(
    IARF_GROUP_MEETINGS_DB_VERSION === '1.1.10',
    'the meeting schema declares the exact 1.1.10 version'
);
meeting_schema_upgrade_assert(
    isset( $GLOBALS['meeting_upgrade_contract_actions']['plugins_loaded'][0] ),
    'the plugins_loaded migration callback is registered'
);

/** @var callable $upgrade */
$upgrade = $GLOBALS['meeting_upgrade_contract_actions']['plugins_loaded'][0];
$upgrade();

meeting_schema_upgrade_assert(
    ( $GLOBALS['meeting_upgrade_contract_options']['iarf_group_meetings_db_version'] ?? null ) === '1.1.10',
    'the upgrade writes the exact installed version marker'
);
meeting_schema_upgrade_assert(
    ( $GLOBALS['wpdb']->columns['wp_iarf_group_meetings']['publish_activity'] ?? null ) === 'publish_activity tinyint(1) DEFAULT 1',
    'dbDelta adds publish_activity with a durable DEFAULT 1 declaration'
);
meeting_schema_upgrade_assert(
    count( $GLOBALS['wpdb']->queries ) > 0,
    'the migration exercised the database upgrade path'
);

meeting_schema_upgrade_assert(
    ( $GLOBALS['wpdb']->columns['wp_iarf_group_meetings']['notification_audience'] ?? null ) === "notification_audience varchar(20) NOT NULL DEFAULT 'group'",
    'dbDelta adds the backward compatible notification audience default'
);

$GLOBALS['wpdb']->audience_ready = false;
$GLOBALS['meeting_upgrade_contract_options']['iarf_group_meetings_db_version'] = '1.1.8';
$upgrade();
meeting_schema_upgrade_assert(
    '1.1.8' === $GLOBALS['meeting_upgrade_contract_options']['iarf_group_meetings_db_version'],
    'an unverified audience migration does not advance the installed version'
);

$GLOBALS['wpdb']->audience_ready = true;
$GLOBALS['wpdb']->reminders_ready = false;
$upgrade();
meeting_schema_upgrade_assert(
    '1.1.8' === $GLOBALS['meeting_upgrade_contract_options']['iarf_group_meetings_db_version'],
    'an unverified reminder configuration column does not advance the installed version'
);

echo "Meeting 1.1.10 schema upgrade contract passed.\n";
