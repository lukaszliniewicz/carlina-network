<?php

declare(strict_types=1);

// Writes to columns the database would otherwise fill in its own (server-local)
// zone must carry the UTC time themselves. The zone below is not UTC, so a
// local value fails the check.
date_default_timezone_set( 'Europe/Warsaw' );

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function absint( $value ) {
    return abs( (int) $value );
}

function sanitize_file_name( $value ) {
    return preg_replace( '/[^A-Za-z0-9._-]/', '', (string) $value );
}

function sanitize_mime_type( $value ) {
    return strtolower( trim( (string) $value ) );
}

function sanitize_textarea_field( $value ) {
    return trim( (string) $value );
}

function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}

function wp_generate_uuid4() {
    return '33333333-3333-4333-8333-333333333333';
}

function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
    return json_encode( $value, $flags, $depth );
}

function wp_parse_args( $args, $defaults = [] ) {
    return array_merge( $defaults, (array) $args );
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}

function get_option( $name, $default = false ) {
    return $default;
}

// Site clock one hour ahead of UTC: the local time a database would store.
function current_time( $type, $gmt = 0 ) {
    return $gmt ? gmdate( 'Y-m-d H:i:s' ) : gmdate( 'Y-m-d H:i:s', time() + 3600 );
}

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public $data = null ) {}
}

final class UTC_Rest_Test_Prepared {
    public function __construct( public string $sql, public array $args ) {}
}

final class UTC_Rest_Test_Wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public array $inserts = [];
    public array $updates = [];
    public array $queries = [];
    public ?array $existing_row = null;
    public ?array $object_row = null;
    public int $existing_variant_id = 0;

    public function prepare( $sql, ...$args ) {
        return new UTC_Rest_Test_Prepared( (string) $sql, $args );
    }

    public function insert( $table, $data, $format = null ) {
        $this->inserts[] = [ 'table' => $table, 'data' => $data ];
        $this->insert_id = 101;
        return 1;
    }

    public function update( $table, $data, $where, $format = null, $where_format = null ) {
        $this->updates[] = [ 'table' => $table, 'data' => $data, 'where' => $where ];
        return 1;
    }

    public function query( $sql ) {
        $this->queries[] = $sql;
        return 1;
    }

    public function get_row( $sql, $output = null ) {
        $text = $sql instanceof UTC_Rest_Test_Prepared ? $sql->sql : (string) $sql;
        return strpos( $text, 'iarf_media_objects' ) !== false ? $this->object_row : $this->existing_row;
    }

    public function get_var( $sql ) {
        return $this->existing_variant_id;
    }

    public function get_results( $sql, $output = null ) {
        return [];
    }

    public function get_col( $sql ) {
        return [];
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/analytics-core.php';

$GLOBALS['wpdb'] = new UTC_Rest_Test_Wpdb();

function utc_rest_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
        exit( 1 );
    }
}

function utc_rest_is_now_utc( $value ): bool {
    $ts = strtotime( (string) $value . ' UTC' );
    return is_int( $ts ) && abs( $ts - time() ) <= 5;
}

$wpdb = $GLOBALS['wpdb'];

// Media object: insert stamps both columns.
IARF_Media_Registry::create_object( [
    'kind'          => 'image',
    'original_name' => 'a.jpg',
    'mime_type'     => 'image/jpeg',
    'owner_user_id' => 1,
] );
$object_insert = $wpdb->inserts[0]['data'];
utc_rest_check( isset( $object_insert['created_at'], $object_insert['updated_at'] ), 'object insert carries created_at and updated_at' );
utc_rest_check( utc_rest_is_now_utc( $object_insert['created_at'] ), 'object created_at is the UTC time' );
utc_rest_check( $object_insert['created_at'] === $object_insert['updated_at'], 'object insert stamps both columns with one clock reading' );

// Media object: an update stamps updated_at and leaves created_at alone.
$wpdb->object_row = [ 'id' => 1, 'uuid' => '11111111-1111-4111-8111-111111111111', 'state' => 'pending', 'legacy_attachment_id' => 0, 'owner_user_id' => 1, 'kind' => 'image', 'original_name' => 'a.jpg', 'mime_type' => 'image/jpeg', 'bytes' => 0, 'checksum_sha256' => '', 'storage_driver' => '', 'storage_key' => '', 'encryption_key_id' => '', 'source_generation' => 1, 'policy_generation' => 1, 'metadata' => '{}' ];
IARF_Media_Registry::update_object( 1, [ 'state' => 'ready' ] );
$object_update = $wpdb->updates[0]['data'];
utc_rest_check( isset( $object_update['updated_at'] ) && utc_rest_is_now_utc( $object_update['updated_at'] ), 'object update carries the UTC updated_at' );
utc_rest_check( ! array_key_exists( 'created_at', $object_update ), 'object update does not rewrite created_at' );

// Policy generation bump: the SQL sets updated_at to the UTC time.
IARF_Media_Registry::bump_policy_generation( 1 );
$bump = $wpdb->queries[0];
utc_rest_check( strpos( $bump->sql, 'updated_at = %s' ) !== false, 'policy bump sets updated_at' );
utc_rest_check( utc_rest_is_now_utc( $bump->args[0] ), 'policy bump passes the UTC time' );

// Reference: insert stamps both columns; update stamps updated_at only.
$wpdb->existing_row = null;
$wpdb->inserts = [];
$wpdb->updates = [];
IARF_Media_Registry::upsert_reference( 1, [
    'reference_type'    => 'course_image',
    'reference_id'      => 10,
    'reference_sub_id'  => 0,
    'role'              => 'cover',
    'visibility'        => 'public',
    'owner_user_id'     => 1,
    'group_id'          => 0,
] );
$reference_insert = $wpdb->inserts[0]['data'];
utc_rest_check( utc_rest_is_now_utc( $reference_insert['created_at'] ?? '' ), 'reference insert carries the UTC created_at' );
utc_rest_check( utc_rest_is_now_utc( $reference_insert['updated_at'] ?? '' ), 'reference insert carries the UTC updated_at' );

$wpdb->existing_row = [ 'id' => 11, 'visibility' => 'private', 'owner_user_id' => 1, 'group_id' => 0 ];
IARF_Media_Registry::upsert_reference( 1, [
    'reference_type'    => 'course_image',
    'reference_id'      => 10,
    'reference_sub_id'  => 0,
    'role'              => 'cover',
    'visibility'        => 'public',
    'owner_user_id'     => 1,
    'group_id'          => 0,
] );
$reference_update = $wpdb->updates[0]['data'];
utc_rest_check( utc_rest_is_now_utc( $reference_update['updated_at'] ?? '' ), 'reference update carries the UTC updated_at' );
utc_rest_check( ! array_key_exists( 'created_at', $reference_update ), 'reference update does not rewrite created_at' );

// Variant: insert stamps both columns; update stamps updated_at only.
$wpdb->existing_row = null;
$wpdb->existing_variant_id = 0;
$wpdb->inserts = [];
$wpdb->updates = [];
IARF_Media_Registry::upsert_variant( 1, 'full', [ 'state' => 'ready', 'bytes' => 100 ] );
$variant_insert = $wpdb->inserts[0]['data'];
utc_rest_check( utc_rest_is_now_utc( $variant_insert['created_at'] ?? '' ), 'variant insert carries the UTC created_at' );
utc_rest_check( utc_rest_is_now_utc( $variant_insert['updated_at'] ?? '' ), 'variant insert carries the UTC updated_at' );

$wpdb->existing_variant_id = 9;
IARF_Media_Registry::upsert_variant( 1, 'full', [ 'state' => 'ready', 'bytes' => 120 ] );
$variant_update = $wpdb->updates[0]['data'];
utc_rest_check( utc_rest_is_now_utc( $variant_update['updated_at'] ?? '' ), 'variant update carries the UTC updated_at' );
utc_rest_check( ! array_key_exists( 'created_at', $variant_update ), 'variant update does not rewrite created_at' );

// Analytics event: the log counts by the site's day, so created_at is the site's own time.
$wpdb->inserts = [];
iarf_log_event( 5, 'view', 7, [] );
$event = $wpdb->inserts[0]['data'];
utc_rest_check( abs( strtotime( ( $event['created_at'] ?? '' ) . ' UTC' ) - time() - 3600 ) <= 120, 'analytics event created_at is the site time' );

echo "utc database time writes (rest area): ok\n";
