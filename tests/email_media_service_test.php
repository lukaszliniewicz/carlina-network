<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['iarf_email_public'] = true;
$GLOBALS['iarf_email_allowed'] = true;
$GLOBALS['iarf_email_file'] = tempnam( sys_get_temp_dir(), 'iarf-email-test-' );
file_put_contents( $GLOBALS['iarf_email_file'], str_repeat( 'x', 1024 ) );

function add_action() {}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_file_name( $value ) { return preg_replace( '/[^a-zA-Z0-9._-]/', '-', (string) $value ); }
function sanitize_mime_type( $value ) { return (string) $value; }
function home_url() { return 'https://example.test'; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }

class WP_Error {}
class IARF_Media_Registry {
    public static function get_object_by_attachment_id( $id ) {
        return [ 'id' => 9, 'uuid' => '12345678-1234-4123-8123-123456789abc', 'state' => 'ready', 'source_generation' => 2, 'original_name' => 'photo.jpg' ];
    }
    public static function get_references( $id ) { return [ [ 'visibility' => $GLOBALS['iarf_email_public'] ? 'public' : 'group_private' ] ]; }
    public static function get_variant( $id, $profile ) {
        return [ 'state' => 'ready', 'source_generation' => 2, 'bytes' => 1024, 'storage_driver' => 'test', 'storage_key' => 'email', 'mime_type' => 'image/jpeg' ];
    }
}
class IARF_Media_Access_Policy {
    public static function can_view_object( $object, $references, $user_id ) { return $GLOBALS['iarf_email_allowed']; }
    public static function is_public( $object, $references ) { return $GLOBALS['iarf_email_public']; }
}
class IARF_Media_Delivery_Service {
    public static function url_for( $object, $profile, $user_id = null ) { return 'https://example.test/wp-json/iarf/v1/assets/public/email'; }
}
class IARF_Media_Derivative_Service { public static function queue_attachment() {} }
class IARF_Media_Storage_Manager {
    public static function driver( $id ) {
        return new class {
            public function materialize( $key ) { return [ 'path' => $GLOBALS['iarf_email_file'], 'cleanup' => false ]; }
        };
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-email-media-service.php';

function assert_email_media( $condition, string $message ): void {
    if ( ! $condition ) {
        @unlink( $GLOBALS['iarf_email_file'] );
        fwrite( STDERR, "Email media service test failed: {$message}\n" );
        exit( 1 );
    }
}

$html = "<a href='https://legacy.test/photo.jpg'><img data-iarf-attachment-id='17' src='https://legacy.test/photo.jpg'></a>";
$public = IARF_Email_Media_Service::prepare_html( $html, 4, 4 );
assert_email_media( strpos( $public, 'https://example.test/wp-json/iarf/v1/assets/public/email' ) !== false, 'public media must use its stable canonical URL' );
assert_email_media( strpos( $public, 'data-iarf-attachment-id' ) === false, 'delivery markers must be removed before sending' );

$GLOBALS['iarf_email_public'] = false;
$private = IARF_Email_Media_Service::prepare_html( $html, 4, 4 );
assert_email_media( strpos( $private, 'cid:iarf-media-' ) !== false, 'private authorized media must use a CID URL' );
assert_email_media( strpos( $private, 'https://legacy.test/photo.jpg' ) === false, 'private legacy URLs must not remain in image links' );
$mailer = new class {
    public array $embedded = [];
    public function addEmbeddedImage( ...$args ) { $this->embedded[] = $args; }
};
IARF_Email_Media_Service::embed_pending( $mailer );
assert_email_media( count( $mailer->embedded ) === 1, 'private media must be attached once' );

$GLOBALS['iarf_email_allowed'] = false;
$unauthorized = IARF_Email_Media_Service::prepare_html( $html, 5, 4 );
assert_email_media( strpos( $unauthorized, 'Image available in the app.' ) !== false, 'unauthorized media must become a placeholder' );
assert_email_media( strpos( $unauthorized, 'https://legacy.test/photo.jpg' ) === false, 'unauthorized legacy URLs must be removed' );

$encoded_html = "<a href='https://legacy.test/photo.jpg?expires=1&amp;signature=test'><img data-iarf-attachment-id='17' src='https://legacy.test/photo.jpg?expires=1&amp;signature=test'></a>";
$explicit = IARF_Email_Media_Service::prepare_html( $encoded_html, 5, 4, [ 17 ] );
assert_email_media( strpos( $explicit, 'cid:iarf-media-' ) !== false, 'explicitly authorized chat media must use CID delivery' );
assert_email_media( strpos( $explicit, 'legacy.test' ) === false, 'HTML-escaped legacy URLs must be removed from authorized email HTML' );
assert_email_media( strpos( $explicit, '&amp;signature=test' ) === false, 'escaped signed URL parameters must not survive CID replacement' );

$encoded_unauthorized = IARF_Email_Media_Service::prepare_html( $encoded_html, 5, 4 );
assert_email_media( strpos( $encoded_unauthorized, 'Image available in the app.' ) !== false, 'unauthorized escaped media must become a placeholder' );
assert_email_media( strpos( $encoded_unauthorized, 'legacy.test' ) === false, 'unauthorized escaped URLs must be removed from image links' );

@unlink( $GLOBALS['iarf_email_file'] );
echo "Email media service test passed.\n";
