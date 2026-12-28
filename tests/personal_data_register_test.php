<?php

declare(strict_types=1);

// The personal data register and the engine that exports and erases from it.
//   1. Guard: every person-like column of a table the Network creates has a register entry.
//   2. Register consistency: handlers exist, clear rules clear the column that selects the
//      member, child rows come before their parent, literal user meta writes are listed.
//   3. Behaviour over SQLite: paging of exports and erasures, through order, deleted accounts
//      found by e-mail address, keep, meta and handler rules, messages, and the chat group of
//      the real register.

const ABSPATH   = __DIR__;
const ARRAY_A   = 'ARRAY_A';

$GLOBALS['register_checks'] = 0;

function register_assert( bool $condition, string $message ): void {
    $GLOBALS['register_checks']++;
    if ( ! $condition ) {
        fwrite( STDERR, "Personal data register check failed: {$message}\n" );
        exit( 1 );
    }
}

function iarf_network_name(): string {
    return 'IARF Network';
}

function __( string $text, string $domain = '' ): string {
    return $text;
}

function wp_json_encode( $value ): string {
    return (string) json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
}

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '' ) {}
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function get_user_by( string $field, string $value ) {
    if ( 'email' !== $field || ! isset( $GLOBALS['register_users'][ $value ] ) ) return false;
    return (object) [ 'ID' => $GLOBALS['register_users'][ $value ] ];
}

function get_user_meta( int $user_id, string $key, bool $single = false ) {
    $statement = $GLOBALS['register_pdo']->prepare( 'SELECT meta_value FROM wp_usermeta WHERE user_id = ? AND meta_key = ?' );
    $statement->execute( [ $user_id, $key ] );
    $value = $statement->fetchColumn();
    return false === $value ? '' : maybe_unserialize( $value );
}

function update_user_meta( int $user_id, string $key, $value ): bool {
    $statement = $GLOBALS['register_pdo']->prepare( 'INSERT OR REPLACE INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (?, ?, ?)' );
    return $statement->execute( [ $user_id, $key, is_array( $value ) ? serialize( $value ) : (string) $value ] );
}

function delete_user_meta( int $user_id, string $key ): bool {
    $statement = $GLOBALS['register_pdo']->prepare( 'DELETE FROM wp_usermeta WHERE user_id = ? AND meta_key = ?' );
    $statement->execute( [ $user_id, $key ] );
    return $statement->rowCount() > 0;
}

/**
 * The WordPress database object for the parts the engine uses, over SQLite. SQLite has no
 * LIMIT on DELETE or UPDATE, so those statements are limited by rowid instead.
 */
final class Register_Test_Database {
    public string $prefix     = 'wp_';
    public string $usermeta   = 'wp_usermeta';
    public string $last_error = '';

    public function __construct( private PDO $pdo ) {}

    public function prepare( string $query, ...$args ): string {
        $index = 0;
        return (string) preg_replace_callback( '/%([ds])/', function ( array $m ) use ( &$index, $args ): string {
            $value = $args[ $index++ ] ?? null;
            return 'd' === $m[1] ? (string) (int) $value : $this->pdo->quote( (string) $value );
        }, $query );
    }

    public function esc_like( string $text ): string {
        return $text;
    }

    public function get_results( string $sql, $output = null ) {
        $statement = $this->run( $sql );
        if ( ! $statement ) return null;
        return $statement->fetchAll( ARRAY_A === $output ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ );
    }

    public function get_var( string $sql ) {
        $statement = $this->run( $sql );
        if ( ! $statement ) return null;
        $value = $statement->fetchColumn( 0 );
        return false === $value ? null : $value;
    }

    public function get_col( string $sql ): array {
        $statement = $this->run( $sql );
        return $statement ? $statement->fetchAll( PDO::FETCH_COLUMN, 0 ) : [];
    }

    public function query( string $sql ) {
        $statement = $this->run( $sql );
        return $statement ? $statement->rowCount() : false;
    }

    private function run( string $sql ): ?PDOStatement {
        $this->last_error = '';
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", $sql, $m ) ) {
            $statement = $this->pdo->prepare( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?" );
            $statement->execute( [ $m[1] ] );
            return $statement;
        }
        if ( preg_match( '/^(DELETE FROM|UPDATE)\s+(\S+)\s+((?:SET\s.+?\s)?)WHERE\s+(.+)\s+LIMIT\s+(\d+)$/s', $sql, $m ) ) {
            $sql = "{$m[1]} {$m[2]} {$m[3]}WHERE rowid IN (SELECT rowid FROM {$m[2]} WHERE {$m[4]} LIMIT {$m[5]})";
        }
        try {
            return $this->pdo->query( $sql ) ?: null;
        } catch ( PDOException $error ) {
            $this->last_error = $error->getMessage();
            return null;
        }
    }
}

final class Register_Test_Handler {
    public static int $exports  = 0;
    public static int $erasures = 0;

    public static function export( int $user_id, string $email, int $page ): array {
        unset( $email );
        self::$exports++;
        $data = $page > 1 ? [] : [ IARF_Personal_Data_Support::item( 'iarf-network-fixture', 'Fixture handler', 'handler-' . $user_id, [ IARF_Personal_Data_Support::datum( 'Handled', 'yes' ) ] ) ];
        return [ 'data' => $data, 'done' => true ];
    }

    public static function erase( int $user_id, string $email, int $page ): array {
        unset( $user_id, $email, $page );
        self::$erasures++;
        return IARF_Personal_Data_Support::erase_result( false, false, [], true );
    }
}


// Stand-ins with the exact signatures the adapters call. Area B's registration class and area F's
// group documents class are not in this build.
final class IARF_Registration_Privacy {
    public static array $signups = [];
    public static int $erase_answer = 2;
    public static bool $fail = false;
    public static array $calls = [];

    public function export( int $user_id, string $email ): array {
        self::$calls[] = [ 'export', $user_id, $email ];
        return [ 'signups' => self::$signups, 'registration_attempts' => [ [ 'key_hash' => 'h1', 'state' => 'pending' ] ] ];
    }

    public function erase( int $user_id, string $email ): int {
        self::$calls[] = [ 'erase', $user_id, $email ];
        if ( self::$fail ) throw new RuntimeException( 'database refused' );
        return self::$erase_answer;
    }
}

final class IARF_Group_Documents_Sharing {
    public static array $shares = [ [ 'group_id' => 7, 'since' => '2026-01-05' ] ];
    public static array $calls  = [];

    public static function export_for_user( int $user_id ): array {
        self::$calls[] = [ 'export', $user_id ];
        return self::$shares;
    }

    public static function erase_for_user( int $user_id ): void {
        self::$calls[] = [ 'erase', $user_id ];
    }
}

final class Register_Test_Paged {
    public static int $calls   = 0;
    public static int $pending = 0;

    public static function erase( int $user_id, string $email, int $page ): array {
        unset( $user_id, $email, $page );
        self::$calls++;
        if ( self::$pending > 0 ) {
            self::$pending--;
            return IARF_Personal_Data_Support::erase_result( true, false, [], false );
        }
        return IARF_Personal_Data_Support::erase_result( false, false, [], true );
    }
}

function maybe_unserialize( $value ) {
    if ( ! is_string( $value ) ) return $value;
    $data = @unserialize( $value );
    return ( false === $data && 'b:0;' !== $value ) ? $value : $data;
}

function bp_activity_get_meta( int $activity_id, string $key = '', bool $single = false ) {
    $statement = $GLOBALS['register_pdo']->prepare( 'SELECT meta_value FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' );
    $statement->execute( [ $activity_id, $key ] );
    $value = $statement->fetchColumn();
    return false === $value ? '' : maybe_unserialize( $value );
}

function bp_activity_update_meta( int $activity_id, string $key, $value ): bool {
    $pdo    = $GLOBALS['register_pdo'];
    $update = $pdo->prepare( 'UPDATE wp_bp_activity_meta SET meta_value = ? WHERE activity_id = ? AND meta_key = ?' );
    $update->execute( [ serialize( $value ), $activity_id, $key ] );
    if ( $update->rowCount() > 0 ) return true;
    $insert = $pdo->prepare( 'INSERT INTO wp_bp_activity_meta (activity_id, meta_key, meta_value) VALUES (?, ?, ?)' );
    return $insert->execute( [ $activity_id, $key, serialize( $value ) ] );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-personal-data-support.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-personal-data-register.php';
// The real handlers of the config (the chat attachments, the social notices) are reached through the lifecycle.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-personal-data-lifecycle.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-privacy-adapters.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-notice.php';

/**
 * The consistency rules for register entries. The guard runs them on the real register; the
 * fixture checks below run them on entries built to break each rule.
 *
 * @return string[]
 */
function register_entry_problems( array $entries, array $created, array $sources ): array {
    $problems = [];
    $names    = [];
    foreach ( $entries as $entry ) $names[ (string) ( $entry['name'] ?? '' ) ] = true;
    $groups   = [ 'profile', 'chat', 'learning', 'collaboration', 'calendar', 'media', 'telemetry', 'social', 'identity', 'groups', 'translation', 'registration', 'reports' ];
    $seen     = [];

    foreach ( $entries as $entry ) {
        $name   = (string) ( $entry['name'] ?? '' );
        $export = $entry['export'] ?? null;
        $erase  = $entry['erase'] ?? null;
        if ( '' === $name || isset( $seen[ $name ] ) ) $problems[] = "entry name missing or repeated: {$name}";
        $seen[ $name ] = true;
        if ( ! in_array( $entry['group'] ?? '', $groups, true ) ) $problems[] = "{$name}: unknown group";
        if ( '' === trim( (string) ( $entry['why'] ?? '' ) ) ) $problems[] = "{$name}: no why";

        // An entry with neither an export nor an erase must say why it keeps its data: it names
        // the entry that covers it, or it is a keep rule (which is an erase rule, not null).
        if ( null === $export && null === $erase && ! isset( $entry['covered_by'] ) ) {
            $problems[] = "{$name}: neither exported nor erased, and it names no covering entry or keep reason";
        }
        // An entry without the key would be left behind without a word; null says that nothing is to erase.
        if ( ! array_key_exists( 'erase', $entry ) ) {
            $problems[] = "{$name}: says nothing about erasure";
        }
        if ( isset( $entry['covered_by'] ) && ! isset( $names[ (string) $entry['covered_by'] ] ) ) {
            $problems[] = "{$name}: covered_by names no entry";
        }
        if ( ! isset( $entry['table'] ) && ! isset( $entry['meta'] ) && ! isset( $entry['meta_like'] ) && ! isset( $export['handler'] ) && ! isset( $erase['handler'] ) && ! isset( $entry['covered_by'] ) ) {
            $problems[] = "{$name}: names no data";
        }

        foreach ( [ $export, $erase ] as $rule ) {
            if ( ! is_array( $rule ) || ! isset( $rule['handler'] ) ) continue;
            [ $class, $method ] = $rule['handler'];
            $found = false;
            foreach ( $sources as $source ) {
                if ( preg_match( '/\bclass\s+' . preg_quote( $class, '/' ) . '\b/', $source ) && preg_match( '/function\s+' . preg_quote( $method, '/' ) . '\s*\(/', $source ) ) {
                    $found = true;
                    break;
                }
            }
            if ( ! $found && empty( $rule['optional'] ) ) $problems[] = "{$name}: {$class}::{$method} does not exist";
        }

        if ( is_array( $erase ) && isset( $erase['once'] ) && ! isset( $erase['clear'] ) ) {
            $problems[] = "{$name}: once applies to a clear only";
        }
        if ( is_array( $erase ) && isset( $erase['clear'] ) ) {
            if ( isset( $entry['through'] ) ) $problems[] = "{$name}: a through entry cannot clear";
            $changes_member = isset( $entry['member'] ) && array_key_exists( $entry['member'], $erase['clear'] );
            if ( ! $changes_member && empty( $erase['once'] ) ) {
                $problems[] = "{$name}: the clear does not change the member column, so a page would find the same rows again; mark it once";
            }
        }

        // The columns the rules name must exist in the table the Network creates.
        if ( isset( $entry['table'] ) && isset( $created[ $entry['table'] ] ) ) {
            $columns = $created[ $entry['table'] ];
            foreach ( [ 'member', 'email' ] as $role ) {
                if ( isset( $entry[ $role ] ) && ! in_array( $entry[ $role ], $columns, true ) ) {
                    $problems[] = "{$name}: {$role} column {$entry[ $role ]} is not in {$entry['table']}";
                }
            }
            foreach ( array_keys( is_array( $erase ) ? (array) ( $erase['clear'] ?? [] ) : [] ) as $column ) {
                if ( ! in_array( $column, $columns, true ) ) $problems[] = "{$name}: clear column {$column} is not in {$entry['table']}";
            }
        }
        if ( isset( $entry['through'] ) ) {
            $through = $entry['through'];
            $parent  = $created[ $through['table'] ] ?? null;
            if ( null !== $parent && ( ! in_array( $through['key'], $parent, true ) || ! in_array( $through['member'], $parent, true ) ) ) {
                $problems[] = "{$name}: through key or member is not in {$through['table']}";
            }
            if ( isset( $entry['table'], $created[ $entry['table'] ] ) && ! in_array( $through['column'], $created[ $entry['table'] ], true ) ) {
                $problems[] = "{$name}: through column {$through['column']} is not in {$entry['table']}";
            }
        }

        // A copy shows the columns its rule names, and never a secret, a token, a payload or a grader's note.
        if ( is_array( $export ) && isset( $entry['table'], $export['columns'] ) ) {
            $secrets = [ 'token_hash', 'idempotency_key', 'idempotency_key_hash', 'request_hash', 'grader_feedback', 'payload', 'evidence_snapshot', 'attempt_snapshot', 'response_hash', 'capabilities_json' ];
            $named   = array_merge(
                (array) ( $export['columns'] ?? [] ),
                (array) ( $export['match'] ?? [] ),
                isset( $export['id'] ) ? [ (string) $export['id'] ] : [],
                [ (string) ( $export['order'] ?? 'id' ) ]
            );
            foreach ( array_intersect( $named, $secrets ) as $column ) $problems[] = "{$name}: exports {$column}, which a copy never shows";
            foreach ( $named as $column ) {
                if ( isset( $created[ $entry['table'] ] ) && ! in_array( $column, $created[ $entry['table'] ], true ) ) {
                    $problems[] = "{$name}: exported column {$column} is not in {$entry['table']}";
                }
            }
        }

        // A rule that leaves the copy to another exporter names that exporter, so the guard sees the data covered.
        if ( is_array( $export ) && array_key_exists( 'by', $export ) && '' === trim( (string) $export['by'] ) ) {
            $problems[] = "{$name}: the exporter that gives the data is not named";
        }
    }
    return $problems;
}

/* ---------------------------------------------------------------------------
 * 1 and 2: the guard and the register's consistency, read from the sources.
 * ------------------------------------------------------------------------- */

$plugin  = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
$entries = IARF_Personal_Data_Register::entries();

$sources  = [];
$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin . '/inc', FilesystemIterator::SKIP_DOTS ) );
foreach ( $iterator as $file ) {
    if ( 'php' === $file->getExtension() ) $sources[ $file->getPathname() ] = (string) file_get_contents( $file->getPathname() );
}

function register_balanced( string $source, int $open ): string {
    $depth = 0;
    for ( $i = $open, $length = strlen( $source ); $i < $length; $i++ ) {
        if ( '(' === $source[ $i ] ) {
            $depth++;
        } elseif ( ')' === $source[ $i ] && 0 === --$depth ) {
            return substr( $source, $open + 1, $i - $open - 1 );
        }
    }
    return '';
}

/** The table a CREATE TABLE statement names, or null when the name is built at run time from other values. */
function register_table_name( string $token, string $source, int $offset ): ?string {
    $token = trim( str_replace( [ '`', '"' ], '', $token ) );
    if ( preg_match( '/^\{\$[^}]+\}(\w+)$/', $token, $m ) ) return $m[1];
    if ( preg_match( '/^\w+$/', $token ) ) return $token;
    if ( preg_match( '/^\{\$(\w+)\[\'(\w+)\'\]\}$/', $token, $m ) ) {
        if ( preg_match( "/'" . preg_quote( $m[2], '/' ) . "'\s*=>\s*\\$[^,\n]*?'(\w+)'/", $source, $key ) ) return $key[1];
        return null;
    }
    if ( preg_match( '/^\{?\$(\w+)\}?$/', $token, $m ) ) {
        if ( ! preg_match_all( '/\$' . preg_quote( $m[1], '/' ) . '\s*=\s*([^;]+);/', substr( $source, 0, $offset ), $assignments ) || [] === $assignments[1] ) return null;
        if ( ! preg_match_all( "/'(\w+)'/", end( $assignments[1] ), $literals ) || [] === $literals[1] ) return null;
        return end( $literals[1] );
    }
    return null;
}

function register_columns( string $body ): array {
    $parts = [];
    $depth = 0;
    $part  = '';
    foreach ( str_split( $body ) as $char ) {
        if ( '(' === $char ) $depth++;
        if ( ')' === $char ) $depth--;
        if ( ',' === $char && 0 === $depth ) {
            $parts[] = $part;
            $part    = '';
            continue;
        }
        $part .= $char;
    }
    $parts[] = $part;
    $columns = [];
    foreach ( $parts as $definition ) {
        $definition = trim( $definition );
        if ( '' === $definition || preg_match( '/^(PRIMARY|KEY|UNIQUE|INDEX|CONSTRAINT|FOREIGN|FULLTEXT|CHECK)\b/i', $definition ) ) continue;
        if ( preg_match( '/^`?(\w+)`?/', $definition, $m ) ) $columns[] = $m[1];
    }
    return $columns;
}

function register_person_column( string $column ): bool {
    if ( in_array( $column, [ 'order_by', 'group_by' ], true ) ) return false;
    return 1 === preg_match( '/^(user_id|user_email|email|author_id|sender_id|recipient_id|actor_id|owner_id|member_id|user_login)$|_user_id$|_email$|_by$/', $column );
}

// Every CREATE TABLE of the Network. A statement whose name cannot be read from the source is
// checked against the columns of every entry, which is weaker than checking its own table.
$created    = [];
$automatic  = [];
$unresolved = [];
$loose      = [];
foreach ( $sources as $path => $source ) {
    if ( ! preg_match_all( '/CREATE\s+TABLE\b/i', $source, $matches, PREG_OFFSET_CAPTURE ) ) continue;
    foreach ( $matches[0] as $match ) {
        $offset = $match[1];
        if ( ! preg_match( '/\s\(/', $source, $open, PREG_OFFSET_CAPTURE, $offset ) ) continue;
        $open_at = $open[0][1] + 1;
        $token   = substr( $source, $offset + 12, $open_at - $offset - 12 );
        if ( str_contains( $token, "\n" ) ) continue; // a mention in a comment, not a statement
        $token   = (string) preg_replace( '/^\s*IF\s+NOT\s+EXISTS\s+/i', '', $token );
        $body    = register_balanced( $source, $open_at );
        $columns = register_columns( $body );
        if ( [] === $columns ) continue;
        $table = register_table_name( $token, $source, $offset );
        if ( null === $table ) {
            $unresolved[] = basename( $path ) . ': ' . trim( $token );
            $loose        = array_merge( $loose, $columns );
            continue;
        }
        $created[ $table ] = array_values( array_unique( array_merge( $created[ $table ] ?? [], $columns ) ) );
        if ( preg_match( '/^\s*`?(\w+)`?\s[^,]*\bON\s+UPDATE\s+CURRENT_TIMESTAMP/mi', $body, $stamp ) ) $automatic[ $table ] = $stamp[1];
    }
}


register_assert( count( $created ) + count( $unresolved ) >= 100, 'expected at least 100 CREATE TABLE statements, found ' . ( count( $created ) + count( $unresolved ) ) );

// Every Network table the config names is created by the code under that name, so a misspelt name fails here.
$real_entries = require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/config/personal-data-register.php';
$missing_tables = [];
foreach ( $real_entries as $real_entry ) {
    foreach ( [ $real_entry['table'] ?? '', $real_entry['through']['table'] ?? '' ] as $real_table ) {
        if ( is_string( $real_table ) && str_starts_with( $real_table, 'iarf_' ) ) {
            // A name built by a method (the share links) is found as its quoted literal in a file that creates tables.
            $literal_in_create = false;
            foreach ( $sources as $source_text ) {
                if ( ! is_string( $source_text ) || ! str_contains( $source_text, "'{$real_table}'" ) ) continue;
                // A class constant holding the name (the translation versions) counts, as does a file that creates tables.
                if ( str_contains( $source_text, 'CREATE TABLE' ) || preg_match( '/const\s+\w+\s*=\s*\'' . preg_quote( $real_table, '/' ) . '\'/', $source_text ) ) $literal_in_create = true;
            }
            if ( ! isset( $created[ $real_table ] ) && ! $literal_in_create ) $missing_tables[ $real_table ] = true;
        }
    }
}
register_assert( [] === array_keys( $missing_tables ), 'the register names tables that no CREATE TABLE in the code creates: ' . implode( ', ', array_keys( $missing_tables ) ) );

$covered     = [];
$any_covered = [];
foreach ( $entries as $entry ) {
    $columns = [];
    foreach ( [ 'member', 'email' ] as $role ) {
        if ( isset( $entry[ $role ] ) ) $columns = array_merge( $columns, (array) $entry[ $role ] );
    }
    $columns = array_merge( $columns, (array) ( $entry['covers'] ?? [] ) );
    if ( is_array( $entry['erase'] ?? null ) && isset( $entry['erase']['clear'] ) ) $columns = array_merge( $columns, array_keys( $entry['erase']['clear'] ) );
    if ( is_array( $entry['export'] ?? null ) ) {
        $columns = array_merge( $columns, (array) ( $entry['export']['match'] ?? [] ), (array) ( $entry['export']['columns'] ?? [] ) );
    }
    foreach ( $columns as $column ) {
        $any_covered[ $column ] = true;
        if ( isset( $entry['table'] ) ) $covered[ $entry['table'] ][ $column ] = true;
    }
}

$missing = [];
foreach ( $created as $table => $columns ) {
    foreach ( $columns as $column ) {
        if ( register_person_column( $column ) && empty( $covered[ $table ][ $column ] ) ) $missing[] = "{$table}.{$column}";
    }
}
foreach ( $loose as $column ) {
    if ( register_person_column( $column ) && empty( $any_covered[ $column ] ) ) $missing[] = "(unresolved table).{$column}";
}
register_assert( [] === $missing, 'person-like columns with no register entry: ' . implode( ', ', array_unique( $missing ) ) );
$GLOBALS['register_unresolved_note'] = count( $created ) . ' tables checked by table, ' . count( $unresolved ) . ' CREATE statements checked by column name only';

$meta_patterns = [];
$meta_keys     = [];
foreach ( $entries as $entry ) {
    if ( isset( $entry['meta'] ) ) $meta_keys[] = (string) $entry['meta'];
    if ( isset( $entry['meta_like'] ) ) $meta_patterns[] = '/^' . str_replace( '%', '.*', preg_quote( (string) $entry['meta_like'], '/' ) ) . '$/';
}
$literal_meta = [];
foreach ( $sources as $source ) {
    if ( preg_match_all( "/\b(?:update|add)_user_meta\(\s*[^,]+,\s*'([^']+)'/", $source, $m ) ) $literal_meta = array_merge( $literal_meta, $m[1] );
}
$unlisted_meta = [];
foreach ( array_unique( $literal_meta ) as $key ) {
    $listed = in_array( $key, $meta_keys, true );
    foreach ( $meta_patterns as $pattern ) $listed = $listed || 1 === preg_match( $pattern, $key );
    if ( ! $listed ) $unlisted_meta[] = $key;
}
register_assert( [] === $unlisted_meta, 'user meta keys written with literal names and not in the register: ' . implode( ', ', $unlisted_meta ) );

// A clear moves the change time of a table that sets one by itself, so the rule names that column and the clear writes it in UTC.
$unstamped = [];
foreach ( $entries as $entry ) {
    foreach ( [ $entry['erase'] ?? null, $entry['account'] ?? null ] as $rule ) {
        if ( ! is_array( $rule ) || ! isset( $rule['clear'], $entry['table'] ) ) continue;
        if ( ( $automatic[ $entry['table'] ] ?? null ) !== ( $rule['stamp'] ?? null ) ) $unstamped[] = $entry['name'];
    }
}
register_assert( count( $automatic ) >= 20, 'expected at least 20 tables with a change time the database sets, found ' . count( $automatic ) );
register_assert( [] === $unstamped, 'the stamp of these clears is not the change time of their table: ' . implode( ', ', $unstamped ) );
register_assert( [] === register_entry_problems( $entries, $created, $sources ), 'register problems: ' . implode( '; ', register_entry_problems( $entries, $created, $sources ) ) );

// A child row is erased through its parent, so the parent's rule must come after the child's.
$order_problems = [];
foreach ( $entries as $child_index => $entry ) {
    if ( ! isset( $entry['through'] ) ) continue;
    $parent = $entry['through'];
    foreach ( $entries as $parent_index => $candidate ) {
        $same_parent = ( $candidate['table'] ?? '' ) === $parent['table'] && ( $candidate['member'] ?? '' ) === $parent['member'] && ! isset( $candidate['through'] );
        if ( $same_parent && $parent_index <= $child_index ) $order_problems[] = "{$entry['name']} comes after its parent {$candidate['name']}";
    }
}
register_assert( [] === $order_problems, 'child rows listed after their parent: ' . implode( '; ', $order_problems ) );

/* ---------------------------------------------------------------------------
 * 3: behaviour over SQLite, with a fixture register and then the real chat group.
 * ------------------------------------------------------------------------- */

$pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
$GLOBALS['register_pdo']   = $pdo;
$GLOBALS['wpdb']           = new Register_Test_Database( $pdo );
$GLOBALS['register_users'] = [ 'member7@example.test' => 7, 'member8@example.test' => 8 ];

$register_class     = new ReflectionClass( IARF_Personal_Data_Register::class );
$entries_property   = $register_class->getProperty( 'entries' );
$entries_property->setAccessible( true );

function register_reset_database( PDO $pdo ): void {
    foreach ( [ 'wp_usermeta', 'wp_fixture_rows', 'wp_fixture_parent', 'wp_fixture_child', 'wp_fixture_keep', 'wp_fixture_clear', 'wp_fixture_broken', 'wp_iarf_chat_messages', 'wp_iarf_chat_participants', 'wp_iarf_chat_threads', 'wp_bp_activity_meta', 'wp_fixture_once' ] as $table ) {
        $pdo->exec( "DROP TABLE IF EXISTS {$table}" );
    }
    $pdo->exec( 'CREATE TABLE wp_usermeta (user_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT, PRIMARY KEY (user_id, meta_key))' );
    $pdo->exec( 'CREATE TABLE wp_fixture_rows (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, email TEXT NOT NULL, label TEXT NOT NULL)' );
    $pdo->exec( 'CREATE TABLE wp_fixture_parent (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL)' );
    $pdo->exec( 'CREATE TABLE wp_fixture_child (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL)' );
    $pdo->exec( 'CREATE TABLE wp_fixture_keep (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, label TEXT NOT NULL)' );
    $pdo->exec( 'CREATE TABLE wp_fixture_clear (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, label TEXT NOT NULL, changed_at TEXT NULL)' );
    $pdo->exec( 'CREATE TABLE wp_fixture_broken (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL)' );
    $pdo->exec( 'CREATE TABLE wp_iarf_chat_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, thread_id INTEGER NOT NULL, sender_id INTEGER NOT NULL, content TEXT NOT NULL, type TEXT NOT NULL, meta TEXT NULL, created_at TEXT NOT NULL, is_edited INTEGER NOT NULL DEFAULT 0)' );
    $pdo->exec( 'CREATE TABLE wp_iarf_chat_participants (thread_id INTEGER NOT NULL, user_id INTEGER NOT NULL, is_deleted INTEGER NOT NULL DEFAULT 0, last_read_at TEXT NULL, unread_count INTEGER NOT NULL DEFAULT 0)' );
    $pdo->exec( 'CREATE TABLE wp_iarf_chat_threads (id INTEGER PRIMARY KEY, participant_key TEXT NULL, last_sender_id INTEGER NOT NULL, last_message_preview TEXT NULL)' );
    $pdo->exec( 'CREATE TABLE wp_bp_activity_meta (id INTEGER PRIMARY KEY AUTOINCREMENT, activity_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)' );
    $pdo->exec( 'CREATE TABLE wp_fixture_once (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, label TEXT NOT NULL)' );
}

function register_fixture_entries(): array {
    $export = static fn( array $columns, string $label, string $prefix ): array => [ 'label' => $label, 'columns' => $columns, 'order' => 'id', 'id' => 'id', 'prefix' => $prefix ];
    return [
        [ 'name' => 'f-rows', 'table' => 'fixture_rows', 'member' => 'user_id', 'email' => 'email', 'group' => 'fixture', 'export' => $export( [ 'id', 'label' ], 'Fixture rows', 'fixture-row-' ), 'erase' => 'delete', 'why' => 'Fixture rows.' ],
        [ 'name' => 'f-child', 'through' => [ 'table' => 'fixture_parent', 'key' => 'id', 'member' => 'user_id', 'column' => 'parent_id' ], 'table' => 'fixture_child', 'group' => 'fixture', 'export' => null, 'erase' => 'delete', 'why' => 'Fixture children.' ],
        [ 'name' => 'f-parent', 'table' => 'fixture_parent', 'member' => 'user_id', 'group' => 'fixture', 'export' => null, 'erase' => 'delete', 'why' => 'Fixture parents.' ],
        [ 'name' => 'f-keep', 'table' => 'fixture_keep', 'member' => 'user_id', 'group' => 'fixture', 'export' => null, 'erase' => [ 'keep' => 'Kept for the test.' ], 'why' => 'Fixture kept rows.' ],
        [ 'name' => 'f-meta', 'meta' => 'fixture_meta_key', 'group' => 'fixture', 'export' => [ 'label' => 'Fixture meta' ], 'erase' => 'delete', 'why' => 'Fixture meta.' ],
        [ 'name' => 'f-meta-like', 'meta_like' => 'fixture_family_%', 'group' => 'fixture', 'export' => null, 'erase' => 'delete', 'why' => 'Fixture meta family.' ],
        [ 'name' => 'f-handler', 'group' => 'fixture', 'export' => [ 'handler' => [ Register_Test_Handler::class, 'export' ] ], 'erase' => [ 'handler' => [ Register_Test_Handler::class, 'erase' ] ], 'why' => 'Fixture handler.' ],
        [ 'name' => 'f-clear', 'table' => 'fixture_clear', 'member' => 'user_id', 'group' => 'chat', 'export' => null, 'erase' => [ 'clear' => [ 'user_id' => 0, 'label' => '[removed]' ], 'stamp' => 'changed_at' ], 'why' => 'Fixture clear.' ],
        [ 'name' => 'f-broken', 'table' => 'fixture_broken', 'member' => 'user_id', 'group' => 'profile', 'export' => null, 'erase' => [ 'clear' => [ 'user_id' => 0, 'no_such_column' => 1 ] ], 'why' => 'Fixture failure.' ],
        [ 'name' => 'f-profile-good', 'table' => 'fixture_rows', 'member' => 'user_id', 'email' => 'email', 'group' => 'profile', 'export' => null, 'erase' => 'delete', 'why' => 'Fixture rule after a failing one.' ],
    ];
}

register_reset_database( $pdo );
$entries_property->setValue( null, register_fixture_entries() );

// Seed: 1201 rows of member 7 (more than two pages), 3 of member 8 and 2 of a deleted account
// that kept the address of a member who no longer has one.
$insert_row = $pdo->prepare( 'INSERT INTO wp_fixture_rows (user_id, email, label) VALUES (?, ?, ?)' );
for ( $i = 1; $i <= 1201; $i++ ) $insert_row->execute( [ 7, 'member7@example.test', "row-{$i}" ] );
for ( $i = 1; $i <= 3; $i++ ) $insert_row->execute( [ 8, 'member8@example.test', "other-{$i}" ] );
for ( $i = 1; $i <= 2; $i++ ) $insert_row->execute( [ 0, 'gone@example.test', "gone-{$i}" ] );
$pdo->exec( 'INSERT INTO wp_fixture_parent (id, user_id) VALUES (1, 7), (2, 7), (3, 7), (4, 8)' );
$pdo->exec( 'INSERT INTO wp_fixture_child (id, parent_id) VALUES (10, 1), (11, 2), (12, 4)' );
$pdo->exec( "INSERT INTO wp_fixture_keep (user_id, label) VALUES (7, 'kept-1'), (7, 'kept-2')" );
$pdo->exec( "INSERT INTO wp_fixture_clear (user_id, label) VALUES (7, 'message-1')" );
update_user_meta( 7, 'fixture_meta_key', 'meta value' );
update_user_meta( 7, 'fixture_family_a', 'a' );
update_user_meta( 7, 'fixture_family_b', 'b' );

// Export in pages of 500. A page is done only when no table of the group filled one.
$exported = [];
$pages    = [];
for ( $page = 1; $page <= 5; $page++ ) {
    $result  = IARF_Personal_Data_Register::export_group( 'fixture', 'member7@example.test', $page );
    $rows    = array_values( array_filter( $result['data'], static fn( array $item ): bool => str_starts_with( $item['item_id'], 'fixture-row-' ) ) );
    $pages[] = [ count( $rows ), $result['done'] ];
    foreach ( $rows as $item ) $exported[ $item['item_id'] ] = true;
    if ( $result['done'] ) break;
}
register_assert( [ [ 500, false ], [ 500, false ], [ 201, true ] ] === $pages, 'export pages of 500: ' . wp_json_encode( $pages ) );
register_assert( 1201 === count( $exported ), 'every row is exported once' );

$first_page = IARF_Personal_Data_Register::export_group( 'fixture', 'member7@example.test', 1 );
register_assert( in_array( 'user-meta-f-meta-7', array_column( $first_page['data'], 'item_id' ), true ), 'meta value is exported on the first page' );
register_assert( 1 === count( array_filter( $first_page['data'], static fn( array $item ): bool => 'handler-7' === $item['item_id'] ) ), 'the export handler gives its items once per page' );
$second_page = IARF_Personal_Data_Register::export_group( 'fixture', 'member7@example.test', 2 );
register_assert( 0 === count( array_filter( $second_page['data'], static fn( array $item ): bool => 'user-meta-f-meta-7' === $item['item_id'] ) ), 'meta is not exported again on later pages' );

// Rows of a deleted account carry the address and no user id.
$gone_export = IARF_Personal_Data_Register::export_group( 'fixture', 'gone@example.test', 1 );
register_assert( 2 === count( array_filter( $gone_export['data'], static fn( array $item ): bool => str_starts_with( $item['item_id'], 'fixture-row-' ) ) ), 'rows of a deleted account are found by address' );

// Erase in pages. The rows go first; children go before their parents.
$handler_before = Register_Test_Handler::$erasures;
$erase_pages    = 0;
$done           = false;
while ( ! $done && $erase_pages < 10 ) {
    $result      = IARF_Personal_Data_Register::erase_group( 'fixture', 'member7@example.test', ++$erase_pages );
    $done        = $result['done'];
}
register_assert( 3 === $erase_pages, "erasure takes three pages of 500 rows, took {$erase_pages}" );
register_assert( $erase_pages === Register_Test_Handler::$erasures - $handler_before, 'an erase handler runs on every page the erasure asks for, and does its work on what is left' );
register_assert( 0 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_fixture_rows WHERE user_id = 7' )->fetchColumn(), 'every row of member 7 is erased' );
register_assert( 3 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_fixture_rows WHERE user_id = 8' )->fetchColumn(), 'other members keep their rows' );
register_assert( 1 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_fixture_child WHERE id = 12' )->fetchColumn(), 'a child of another member is kept' );
register_assert( 0 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_fixture_child WHERE id IN (10, 11)' )->fetchColumn(), 'children of the member go, through their parents' );
register_assert( 2 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_fixture_keep WHERE user_id = 7' )->fetchColumn(), 'keep rules leave rows in place' );
register_assert( '' === get_user_meta( 7, 'fixture_meta_key' ) && '' === get_user_meta( 7, 'fixture_family_a' ) && '' === get_user_meta( 7, 'fixture_family_b' ), 'meta keys and meta key families are erased' );

// Rows of a deleted account are erased by address.
$gone_erase = IARF_Personal_Data_Register::erase_group( 'fixture', 'gone@example.test', 1 );
register_assert( true === $gone_erase['done'] && 0 === (int) $pdo->query( "SELECT COUNT(*) FROM wp_fixture_rows WHERE email = 'gone@example.test'" )->fetchColumn(), 'rows of a deleted account are erased by address' );

// Set-based erasure for a deleted account: one pass, no pages.
register_reset_database( $pdo );
$entries_property->setValue( null, register_fixture_entries() );
for ( $i = 1; $i <= 1201; $i++ ) $insert_row->execute( [ 7, 'member7@example.test', "row-{$i}" ] );
$set_result = IARF_Personal_Data_Register::erase_member( 7, 'member7@example.test', 'fixture' );
register_assert( true === $set_result['done'] && 0 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_fixture_rows WHERE user_id = 7' )->fetchColumn(), 'set-based erasure removes everything in one pass' );

// Messages: a clear that keeps the row reports what was kept, in the words used before the register.
register_reset_database( $pdo );
$entries_property->setValue( null, register_fixture_entries() );
$pdo->exec( "INSERT INTO wp_fixture_clear (user_id, label) VALUES (7, 'message-1')" );
$chat_result = IARF_Personal_Data_Register::erase_group( 'chat', 'member7@example.test', 1 );
register_assert( $chat_result['items_removed'] && $chat_result['items_retained'], 'a cleared row counts as removed and retained' );
$changed_at = (string) $pdo->query( 'SELECT changed_at FROM wp_fixture_clear' )->fetchColumn();
register_assert( '' !== $changed_at && abs( (int) strtotime( $changed_at . ' UTC' ) - time() ) <= 120, "a clear stamps the change time in UTC, found '{$changed_at}'" );
register_assert( in_array( 'Conversation structure and timestamps were retained so other participants keep a coherent thread; authorship and message content were erased.', $chat_result['messages'], true ), 'the chat retained note is the wording used before the register' );

// Failure: a rule that cannot run is reported, and the rules after it in the group wait.
register_reset_database( $pdo );
$entries_property->setValue( null, register_fixture_entries() );
$pdo->exec( "INSERT INTO wp_fixture_broken (user_id) VALUES (7)" );
$pdo->exec( "INSERT INTO wp_fixture_rows (user_id, email, label) VALUES (7, 'member7@example.test', 'still-erased')" );
$failed_result = IARF_Personal_Data_Register::erase_group( 'profile', 'member7@example.test', 1 );
register_assert( in_array( 'Some account settings could not be erased.', $failed_result['messages'], true ) && $failed_result['items_retained'], 'a failed rule is reported' );
register_assert( 1 === (int) $pdo->query( "SELECT COUNT(*) FROM wp_fixture_rows WHERE label = 'still-erased'" )->fetchColumn(), 'a failed rule stops the rules after it in its group, so a parent is not removed past a child that could not be' );

// A missing handler is a failure unless the entry says it is optional.
register_reset_database( $pdo );
$entries_property->setValue( null, [ [ 'name' => 'f-missing', 'group' => 'fixture', 'export' => null, 'erase' => [ 'handler' => [ 'Register_Test_Missing', 'erase' ] ], 'why' => 'Missing.' ] ] );
$missing_result = IARF_Personal_Data_Register::erase_group( 'fixture', 'member7@example.test', 1 );
register_assert( true === $missing_result['items_retained'] && [ 'Some of the member\'s data could not be erased. Try again.' ] === $missing_result['messages'], 'a missing handler is reported as a failure, with a sentence that says so' );

// The real register: the chat group against the tables it names.
register_reset_database( $pdo );
$entries_property->setValue( null, null );
$pdo->exec( "INSERT INTO wp_iarf_chat_messages (thread_id, sender_id, content, type, meta, created_at, is_edited) VALUES (5, 7, 'hello', 'text', '{}', '2026-01-01', 0), (5, 8, 'hi', 'text', NULL, '2026-01-01', 0)" );
$pdo->exec( "INSERT INTO wp_iarf_chat_participants (thread_id, user_id, is_deleted, last_read_at, unread_count) VALUES (5, 7, 0, NULL, 0), (5, 8, 0, NULL, 0)" );
$pdo->exec( "INSERT INTO wp_iarf_chat_threads (id, participant_key, last_sender_id, last_message_preview) VALUES (5, 'key-5', 7, 'hello')" );
$chat_export = IARF_Personal_Data_Register::export_group( 'chat', 'member7@example.test', 1 );
$chat_items  = array_filter( $chat_export['data'], static fn( array $item ): bool => 'iarf-network-chat' === $item['group_id'] );
register_assert( 2 === count( $chat_items ) && $chat_export['done'], 'chat export lists the member\'s message and participation' );
$real_chat = IARF_Personal_Data_Register::erase_group( 'chat', 'member7@example.test', 1 );
register_assert( true === $real_chat['done'] && 0 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_iarf_chat_messages WHERE sender_id = 7' )->fetchColumn(), 'chat messages of the member are no longer attributed' );
register_assert( 1 === (int) $pdo->query( "SELECT COUNT(*) FROM wp_iarf_chat_messages WHERE content = '[message removed at user request]' AND is_edited = 1" )->fetchColumn(), 'chat message content is replaced' );
register_assert( 0 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_iarf_chat_participants WHERE user_id = 7' )->fetchColumn() && 1 === (int) $pdo->query( 'SELECT COUNT(*) FROM wp_iarf_chat_participants WHERE user_id = 8' )->fetchColumn(), 'chat participation of the member is deleted and others are kept' );
register_assert( 0 === (int) $pdo->query( 'SELECT last_sender_id FROM wp_iarf_chat_threads WHERE id = 5' )->fetchColumn(), 'the thread\'s last sender is cleared' );
register_assert( null === $pdo->query( 'SELECT participant_key FROM wp_iarf_chat_threads WHERE id = 5' )->fetchColumn(), 'the thread\'s key goes when the member leaves it, before the membership rows go' );
register_assert( true === $real_chat['items_removed'] && true === $real_chat['items_retained'], 'chat erasure reports removed and retained' );

/* ---------------------------------------------------------------------------
 * 4: the consistency rules, on fixtures that break each one.
 * ------------------------------------------------------------------------- */
$fixture_columns = [ 'fx' => [ 'id', 'user_id', 'label' ] ];
$broken = register_entry_problems( [
    [ 'name' => 'x-null', 'table' => 'fx', 'member' => 'user_id', 'group' => 'profile', 'export' => null, 'erase' => null, 'why' => 'Nothing decided.' ],
    [ 'name' => 'x-covered', 'table' => 'fx', 'member' => 'user_id', 'group' => 'profile', 'export' => null, 'erase' => null, 'covered_by' => 'x-target', 'why' => 'Covered elsewhere.' ],
    [ 'name' => 'x-target', 'table' => 'fx', 'member' => 'user_id', 'group' => 'profile', 'export' => null, 'erase' => 'delete', 'why' => 'The covering entry.' ],
    [ 'name' => 'x-noclear', 'table' => 'fx', 'member' => 'user_id', 'group' => 'profile', 'export' => null, 'erase' => [ 'clear' => [ 'label' => '' ] ], 'why' => 'Clears without changing the member.' ],
    [ 'name' => 'x-once', 'table' => 'fx', 'member' => 'user_id', 'group' => 'profile', 'export' => null, 'erase' => [ 'clear' => [ 'label' => '' ], 'once' => true ], 'why' => 'A one-statement clear.' ],
    [ 'name' => 'x-badcol', 'table' => 'fx', 'member' => 'owner_id', 'group' => 'profile', 'export' => null, 'erase' => 'delete', 'why' => 'The member column is missing.' ],
    [ 'name' => 'x-keep-once', 'table' => 'fx', 'member' => 'user_id', 'group' => 'profile', 'export' => null, 'erase' => [ 'keep' => 'Kept.', 'once' => true ], 'why' => 'Once on a keep.' ],
    [ 'name' => 'x-covered-missing', 'table' => 'fx', 'member' => 'user_id', 'group' => 'profile', 'export' => null, 'erase' => null, 'covered_by' => 'no-such-entry', 'why' => 'Covered by nothing.' ],
], $fixture_columns, [] );
$broken = implode( "\n", $broken );
register_assert( str_contains( $broken, 'x-null: neither exported' ), 'an entry with neither export nor erase, and no covering entry, is refused' );
register_assert( ! str_contains( $broken, 'x-covered:' ), 'an entry that names an existing covering entry is accepted' );
register_assert( str_contains( $broken, 'covered-missing: covered_by names no entry' ) || str_contains( $broken, 'x-covered-missing: covered_by names no entry' ), 'a covering entry that does not exist is refused' );
register_assert( str_contains( $broken, 'x-noclear: the clear does not change the member column' ), 'a clear that leaves the member column needs once' );
register_assert( ! str_contains( $broken, 'x-once:' ), 'a one-statement clear is accepted' );
register_assert( str_contains( $broken, 'x-badcol: member column owner_id is not in fx' ), 'a member column the table lacks is refused' );
register_assert( str_contains( $broken, 'x-keep-once: once applies to a clear only' ), 'once is refused on a keep' );
$leaks = implode( "\n", register_entry_problems( [
    [ 'name' => 'x-leak', 'table' => 'fx', 'member' => 'user_id', 'group' => 'learning', 'export' => [ 'label' => 'Leak', 'columns' => [ 'id', 'label', 'grader_feedback', 'not_a_column' ] ], 'erase' => 'delete', 'why' => 'Shows a grader note and a column the table lacks.' ],
], $fixture_columns, [] ) );
register_assert( str_contains( $leaks, 'x-leak: exports grader_feedback' ) && str_contains( $leaks, 'x-leak: exported column not_a_column is not in fx' ), 'a copy that names a grader note, or a column its table lacks, is refused' );
$unnamed = implode( "\n", register_entry_problems( [
    [ 'name' => 'x-unnamed', 'table' => 'fx', 'member' => 'user_id', 'group' => 'profile', 'export' => [ 'by' => ' ' ], 'erase' => 'delete', 'why' => 'Names no exporter.' ],
], $fixture_columns, [] ) );
register_assert( str_contains( $unnamed, 'x-unnamed: the exporter that gives the data is not named' ), 'a copy left to another exporter names that exporter' );

/* ---------------------------------------------------------------------------
 * 5: the engine calls a handler on every page until it reports done, and a one-statement clear
 *    clears every row at once.
 * ------------------------------------------------------------------------- */
register_reset_database( $pdo );
Register_Test_Paged::$calls   = 0;
Register_Test_Paged::$pending = 2;
$entries_property->setValue( null, [
    [ 'name' => 'f-paged', 'group' => 'paged', 'export' => null, 'erase' => [ 'handler' => [ Register_Test_Paged::class, 'erase' ] ], 'why' => 'A handler that works through what is left.' ],
] );
$paged_1 = IARF_Personal_Data_Register::erase_group( 'paged', 'member7@example.test', 1 );
$paged_2 = IARF_Personal_Data_Register::erase_group( 'paged', 'member7@example.test', 2 );
$paged_3 = IARF_Personal_Data_Register::erase_group( 'paged', 'member7@example.test', 3 );
register_assert( false === $paged_1['done'] && false === $paged_2['done'] && true === $paged_3['done'] && 3 === Register_Test_Paged::$calls, 'a handler that is not done is called again on the next page, and the erasure is done only when it is' );

register_reset_database( $pdo );
$entries_property->setValue( null, [
    [ 'name' => 'f-once', 'table' => 'fixture_once', 'member' => 'user_id', 'group' => 'once', 'export' => null, 'erase' => [ 'clear' => [ 'label' => '[once]' ], 'once' => true ], 'why' => 'A clear that runs as one statement.' ],
] );
$insert_once = $pdo->prepare( 'INSERT INTO wp_fixture_once (user_id, label) VALUES (?, ?)' );
for ( $i = 1; $i <= 1201; $i++ ) $insert_once->execute( [ 7, "row-{$i}" ] );
$once_result = IARF_Personal_Data_Register::erase_group( 'once', 'member7@example.test', 1 );
register_assert( true === $once_result['done'] && 1201 === (int) $pdo->query( "SELECT COUNT(*) FROM wp_fixture_once WHERE label = '[once]'" )->fetchColumn(), 'a one-statement clear changes every row in one pass, past the page size' );

/* ---------------------------------------------------------------------------
 * 6: the adapters, against the stand-ins above.
 * ------------------------------------------------------------------------- */
IARF_Registration_Privacy::$signups = [ [ 'key_hash' => 's1', 'user_email' => 'member7@example.test' ] ];
IARF_Registration_Privacy::$calls   = [];
$registration_export = IARF_Privacy_Adapters::registration_export( 7, 'member7@example.test', 1 );
register_assert( 1 === count( $registration_export['data'] ) && 'iarf-network-registration' === $registration_export['data'][0]['group_id'] && true === $registration_export['done'], 'the registration export keeps the sign-ups, and leaves the attempts to their table entry' );
register_assert( [ 'export', 7, 'member7@example.test' ] === IARF_Registration_Privacy::$calls[0], 'the registration export passes the member id and the address' );
$registration_erase = IARF_Privacy_Adapters::registration_erase( 7, 'member7@example.test', 1 );
register_assert( true === $registration_erase['items_removed'] && true === $registration_erase['done'] && [] === $registration_erase['messages'], 'the registration erase maps the rows removed' );
IARF_Registration_Privacy::$fail = true;
$registration_failed = IARF_Privacy_Adapters::registration_erase( 7, 'member7@example.test', 1 );
IARF_Registration_Privacy::$fail = false;
register_assert( true === $registration_failed['items_retained'] && in_array( 'Some registration records could not be erased.', $registration_failed['messages'], true ), 'a registration class that throws is reported, not silently passed' );

$documents_export = IARF_Privacy_Adapters::documents_export( 7, 'member7@example.test', 1 );
register_assert( 1 === count( $documents_export['data'] ) && 'group-documents-7' === $documents_export['data'][0]['item_id'] && 2 === count( $documents_export['data'][0]['data'] ) && 'Shared with Drive since' === $documents_export['data'][0]['data'][1]['name'], 'a shared group folder is exported as one item, with its date' );
$documents_erase = IARF_Privacy_Adapters::documents_erase( 7, 'member7@example.test', 1 );
register_assert( [ 'erase', 7 ] === IARF_Group_Documents_Sharing::$calls[ count( IARF_Group_Documents_Sharing::$calls ) - 1 ] && str_contains( implode( ' ', $documents_erase['messages'] ), 'queued for removal at Google' ), 'the removal at Google is queued, and the member is told' );
IARF_Group_Documents_Sharing::$shares = [];
$no_shares = IARF_Privacy_Adapters::documents_erase( 7, 'member7@example.test', 1 );
register_assert( [] === $no_shares['messages'] && false === $no_shares['items_removed'], 'a member without shared folders is not told about Google' );

$pdo->exec( 'DELETE FROM wp_bp_activity_meta' );
bp_activity_update_meta( 3, 'iarf_activity_subscribers', [ 7, 9 ] );
bp_activity_update_meta( 4, 'iarf_activity_subscribers', [ 9 ] );
bp_activity_update_meta( 5, 'iarf_favoriters', [ 17, 7 ] );
bp_activity_update_meta( 6, 'iarf_favoriters', [ 17 ] );
bp_activity_update_meta( 7, 'iarf_favoriters', [ 107 ] );
$lists = IARF_Privacy_Adapters::activity_lists_erase( 7, '', 1 );
register_assert( true === $lists['items_removed'] && true === $lists['done'] && [] === $lists['messages'], 'the activity lists erasure removes the member and is done' );
register_assert( [ 9 ] === bp_activity_get_meta( 3, 'iarf_activity_subscribers', true ), 'the member leaves the followers of a discussion' );
register_assert( [ 9 ] === bp_activity_get_meta( 4, 'iarf_activity_subscribers', true ), 'other followers stay' );
register_assert( [ 17 ] === bp_activity_get_meta( 5, 'iarf_favoriters', true ), 'the member leaves the favourites of an activity' );
register_assert( [ 17 ] === bp_activity_get_meta( 6, 'iarf_favoriters', true ) && [ 107 ] === bp_activity_get_meta( 7, 'iarf_favoriters', true ), 'activities without the member are untouched, and so is 107, which is not 7' );

/* ---------------------------------------------------------------------------
 * 7: the real register reaches the adapters through its groups.
 * ------------------------------------------------------------------------- */
$entries_property->setValue( null, null );
IARF_Group_Documents_Sharing::$calls = [];
IARF_Group_Documents_Sharing::$shares = [ [ 'group_id' => 7, 'since' => '2026-01-05' ] ];
$groups_export = IARF_Personal_Data_Register::export_group( 'groups', 'member7@example.test', 1 );
register_assert( in_array( 'group-documents-7', array_column( $groups_export['data'], 'item_id' ), true ), 'the group documents export is read through the register' );
$registration_real = IARF_Personal_Data_Register::erase_group( 'registration', 'member7@example.test', 1 );
register_assert( true === $registration_real['items_removed'] && true === $registration_real['done'], 'the registration erasure is read through the register' );
bp_activity_update_meta( 9, 'iarf_processed_mentions', [ 'group:4', 'user:7', 'user:70', 'everyone' ] );
$mentions = IARF_Privacy_Adapters::activity_lists_erase( 7, '', 1 );
register_assert( true === $mentions['items_removed'] && true === $mentions['done'], 'the mention record drops the member and is done' );
register_assert( [ 'group:4', 'user:70', 'everyone' ] === bp_activity_get_meta( 9, 'iarf_processed_mentions', true ), 'the member\'s own mention key goes, and the keys of other members and groups stay' );
bp_activity_update_meta( 10, 'iarf_favoriters', [ 17 ] );
bp_activity_update_meta( 11, 'iarf_processed_mentions', [ 'user:7' ] );
register_assert( true === IARF_Privacy_Adapters::activity_lists_erase( 7, '', 1 )['done'] && [] === bp_activity_get_meta( 11, 'iarf_processed_mentions', true ), 'a second erasure finds only what is left, and ends' );
bp_activity_update_meta( 8, 'iarf_favoriters', [ 7, 17 ] );
$social_real = IARF_Personal_Data_Register::erase_group( 'social', 'member7@example.test', 1 );
register_assert( true === $social_real['done'] && [ 17 ] === bp_activity_get_meta( 8, 'iarf_favoriters', true ), 'the social erasure reaches the activity lists through the register' );

// Activity lists: every page of rows is read to the last one, so the member leaves the favourites in the 1201st row too.
register_reset_database( $pdo );
$favourite_insert = $pdo->prepare( 'INSERT INTO wp_bp_activity_meta (activity_id, meta_key, meta_value) VALUES (?, ?, ?)' );
for ( $i = 1; $i <= 1201; $i++ ) {
    $favourite_insert->execute( [ $i, 'iarf_favoriters', serialize( in_array( $i, [ 1, 600, 1201 ], true ) ? [ 7, 17 ] : [ 17 ] ) ] );
}
$paged = IARF_Privacy_Adapters::activity_lists_erase( 7, '', 1 );
register_assert( true === $paged['items_removed'] && true === $paged['done'] && empty( $paged['failed'] ), 'the activity list erasure says when it is done' );
register_assert( 0 === (int) $pdo->query( "SELECT COUNT(*) FROM wp_bp_activity_meta WHERE meta_key = 'iarf_favoriters' AND meta_value LIKE '%i:7;%'" )->fetchColumn(), 'no favourite list in any page still names the member' );
register_assert( 1201 === (int) $pdo->query( "SELECT COUNT(*) FROM wp_bp_activity_meta WHERE meta_key = 'iarf_favoriters' AND meta_value = '" . serialize( [ 17 ] ) . "'" )->fetchColumn(), 'every favourite list is now the list without the member' );

/* ---------------------------------------------------------------------------
 * 8: the copy, through the real rules. WordPress and BuddyPress give the names, the biography, the posts and replies and the profile
 * answers, so the register names their exporter and does not repeat them. The copy shows the account fields and the records of its own.
 * ------------------------------------------------------------------------- */
register_reset_database( $pdo );
$entries_property->setValue( null, null );
$rule = [];
foreach ( IARF_Personal_Data_Register::entries() as $real_entry ) $rule[ $real_entry['name'] ] = $real_entry;
$names_in = static fn( array $item ): array => array_column( $item['data'], 'name' );
$title    = static fn( array $columns ): array => array_map( static fn( string $column ): string => ucwords( str_replace( '_', ' ', $column ) ), $columns );

foreach ( [
    'profile-account-name'  => 'wordpress-user',
    'profile-last-name'     => 'wordpress-user',
    'profile-nickname'      => 'wordpress-user',
    'profile-biography'     => 'wordpress-user',
    'profile-xprofile-data' => 'buddypress-xprofile',
    'social-activity'       => 'buddypress-activity',
] as $covered => $by ) {
    register_assert( $by === ( $rule[ $covered ]['export']['by'] ?? null ), "the register names the exporter that gives {$covered}" );
}

update_user_meta( 7, 'first_name', 'Ada' );
update_user_meta( 7, 'last_name', 'Lovelace' );
update_user_meta( 7, 'nickname', 'Ada' );
update_user_meta( 7, 'description', 'Writes about engines.' );
update_user_meta( 7, 'last_login', '2026-12-24 08:00:00' );
update_user_meta( 7, 'iarf_network_device_timezone', 'Europe/London' );
update_user_meta( 7, 'iarf_theme_subscriptions', 'lab,news' );
update_user_meta( 7, 'iarf_newsletter_weekly', 'yes' );
update_user_meta( 7, 'iarf_newsletter_news', 'no' );
update_user_meta( 7, 'locale', 'en_GB' );
update_user_meta( 7, 'timezone_string', 'Europe/Warsaw' );
update_user_meta( 7, 'iarf_pending_account_email', [ 'email' => 'new@example.test', 'hash' => 'secret-hash-value', 'expires_at' => 4102444800 ] );
$settings = array_map( static fn( array $datum ): array => [ $datum['name'], $datum['value'] ], IARF_Personal_Data_Register::settings_datums( 7 ) );
register_assert( ! in_array( [ 'First name', 'Ada' ], $settings, true ) && ! in_array( [ 'Last name', 'Lovelace' ], $settings, true ) && ! in_array( [ 'Nickname', 'Ada' ], $settings, true ) && ! in_array( [ 'Biography', 'Writes about engines.' ], $settings, true ), 'the names and the biography are left to the WordPress exporter, so the copy does not repeat them' );
register_assert( in_array( [ 'Last sign-in', '2026-12-24 08:00:00' ], $settings, true ) && in_array( [ 'Device time zone', 'Europe/London' ], $settings, true ) && in_array( [ 'Topic subscriptions', 'lab,news' ], $settings, true ), 'the last sign-in, the device time zone and the topic subscriptions are in the copy' );
register_assert( in_array( [ 'Language', 'en_GB' ], $settings, true ) && in_array( [ 'Time zone', 'Europe/Warsaw' ], $settings, true ), 'the language and the time zone are in the copy' );
register_assert( in_array( [ 'Newsletter consent', 'yes' ], $settings, true ) && in_array( [ 'Newsletter consent', 'no' ], $settings, true ), 'every newsletter choice is in the copy' );
register_assert( in_array( [ 'Pending e-mail address', 'new@example.test' ], $settings, true ) && ! str_contains( serialize( $settings ), 'secret-hash-value' ), 'the pending address is in the copy, and its confirmation hash is not' );

foreach ( [ 'wp_iarf_lms_learner_item_progress', 'wp_iarf_lms_assessment_attempts', 'wp_iarf_lms_assessment_responses', 'wp_bp_activity', 'wp_bp_xprofile_data' ] as $copy_table ) {
    $pdo->exec( "DROP TABLE IF EXISTS {$copy_table}" );
}
$pdo->exec( "CREATE TABLE wp_iarf_lms_learner_item_progress (id INTEGER PRIMARY KEY, enrollment_id INTEGER NOT NULL, course_id INTEGER NOT NULL, user_id INTEGER NOT NULL, syllabus_id INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL, progress_percent INTEGER NOT NULL DEFAULT 0, completion_source TEXT NOT NULL DEFAULT '', started_at TEXT NULL, completed_at TEXT NULL, last_activity_at TEXT NULL, evidence_version INTEGER NOT NULL DEFAULT 1, updated_at TEXT NULL)" );
$pdo->exec( "INSERT INTO wp_iarf_lms_learner_item_progress (id, enrollment_id, course_id, user_id, syllabus_id, status, progress_percent, completion_source, started_at, completed_at, last_activity_at, evidence_version, updated_at) VALUES (1, 5, 3, 7, 11, 'completed', 100, 'lesson', '2026-12-01', '2026-12-02', '2026-12-02', 2, '2026-12-02'), (2, 6, 3, 8, 11, 'started', 20, 'lesson', '2026-12-01', NULL, '2026-12-01', 1, '2026-12-01')" );
$pdo->exec( 'CREATE TABLE wp_iarf_lms_assessment_attempts (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL)' );
$pdo->exec( 'INSERT INTO wp_iarf_lms_assessment_attempts (id, user_id) VALUES (4, 7), (5, 8)' );
$pdo->exec( "CREATE TABLE wp_iarf_lms_assessment_responses (id INTEGER PRIMARY KEY, attempt_id INTEGER NOT NULL, item_uuid TEXT NOT NULL, response TEXT NULL, auto_points INTEGER NULL, manual_points INTEGER NULL, grading_status TEXT NOT NULL, grader_feedback TEXT NULL, graded_by INTEGER NULL, first_saved_at TEXT NULL, last_saved_at TEXT NULL)" );
$pdo->exec( "INSERT INTO wp_iarf_lms_assessment_responses (id, attempt_id, item_uuid, response, auto_points, manual_points, grading_status, grader_feedback, graded_by, first_saved_at, last_saved_at) VALUES (40, 4, 'q-1', 'My answer', 1, 2, 'graded', 'Grader note about the member', 9, '2026-12-01', '2026-12-01'), (50, 5, 'q-2', 'Other answer', 0, 0, 'graded', 'Note about the other member', 9, '2026-12-01', '2026-12-01')" );
$pdo->exec( "CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, component TEXT NOT NULL, type TEXT NOT NULL, action TEXT NOT NULL, content TEXT NOT NULL, item_id INTEGER NOT NULL DEFAULT 0, date_recorded TEXT NOT NULL)" );
$pdo->exec( "INSERT INTO wp_bp_activity (id, user_id, component, type, action, content, item_id, date_recorded) VALUES (1, 7, 'activity', 'activity_update', 'Ada posted', 'A post', 0, '2026-12-01'), (2, 7, 'members', 'last_activity', 'Ada was last active', '', 0, '2026-12-24')" );
$pdo->exec( "CREATE TABLE wp_bp_xprofile_data (id INTEGER PRIMARY KEY, field_id INTEGER NOT NULL, user_id INTEGER NOT NULL, value TEXT NULL, last_updated TEXT NULL)" );
$pdo->exec( "INSERT INTO wp_bp_xprofile_data (id, field_id, user_id, value, last_updated) VALUES (1, 2, 7, 'Engines', '2026-12-01'), (2, 2, 8, 'Another member', '2026-12-01')" );

$entries_property->setValue( null, [ $rule['learning-item-progress'], $rule['learning-assessment-responses'] ] );
$learning = IARF_Personal_Data_Register::export_group( 'learning', 'member7@example.test', 1 );
$progress = array_values( array_filter( $learning['data'], static fn( array $item ): bool => in_array( 'Status', $names_in( $item ), true ) ) );
register_assert( 1 === count( $progress ) && $names_in( $progress[0] ) === $title( $rule['learning-item-progress']['export']['columns'] ), 'the learning copy shows the member\'s progress row, with the columns its rule names' );
$answers = array_values( array_filter( $learning['data'], static fn( array $item ): bool => in_array( 'Item Uuid', $names_in( $item ), true ) ) );
register_assert( 1 === count( $answers ) && $names_in( $answers[0] ) === $title( $rule['learning-assessment-responses']['export']['columns'] ), 'the answers copy shows the member\'s answer, with the columns its rule names' );
register_assert( str_contains( serialize( $learning['data'] ), 'My answer' ) && ! str_contains( serialize( $learning['data'] ), 'Other answer' ) && ! str_contains( serialize( $learning['data'] ), 'Grader note' ), 'the answers copy has only the member\'s answers, and never a grader\'s note' );

$entries_property->setValue( null, [ $rule['profile-xprofile-data'], $rule['social-activity'] ] );
register_assert( [] === IARF_Personal_Data_Register::export_group( 'profile', 'member7@example.test', 1 )['data'] && [] === IARF_Personal_Data_Register::export_group( 'social', 'member7@example.test', 1 )['data'], 'the profile answers and the posts are left to the BuddyPress exporters, so the copy does not repeat them' );
$entries_property->setValue( null, null );

echo "Personal data register passed ({$GLOBALS['register_checks']} checks; {$GLOBALS['register_unresolved_note']}).\n";
