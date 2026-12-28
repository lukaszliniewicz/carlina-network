<?php
// Exercise the same media projection used by uploads and the media picker.
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
class WP_REST_Response {
    private $data;
    public function __construct( $data ) { $this->data = $data; }
    public function get_data() { return $this->data; }
    public function set_data( $data ) { $this->data = $data; }
}
class IARF_Media_Registry {
    public static $name = 'meeting-agenda.pdf';
    public static function get_object_by_attachment_id( $id ) {
        return [ 'state' => 'ready', 'original_name' => self::$name ];
    }
}
class IARF_Media_Delivery_Service {
    public static function url_for( $object, $variant ) { return '/assets/opaque-id/original'; }
    public static function download_url_for( $object ) { return '/assets/opaque-id/download'; }
}
class IARF_Network_Media_SVG_Helper {
    public static function is_svg_mime( $mime ) { return false; }
}
function get_post_type( $id ) { return 'attachment'; }
function get_post_meta( $id, $key, $single ) { return $key === '_iarf_app_media' ? 1 : ''; }
function get_post_mime_type( $id ) { return 'application/pdf'; }
function get_attached_file( $id ) { return '/tmp/import-opaque-id.pdf'; }
function wp_attachment_is_image( $id ) { return false; }
function wp_basename( $path ) { return basename( $path ); }
function sanitize_text_field( $text ) { return trim( strip_tags( $text ) ); }
function rest_url( $path ) { return 'https://example.test/wp-json/' . $path; }
function esc_url_raw( $url ) { return (string) $url; }
function add_query_arg( $key, $value, $url ) { return $url . '?' . http_build_query( [ $key => $value ] ); }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-derivative-service.php';
foreach ( [ 'meeting-agenda.pdf' => 'meeting-agenda.pdf', '' => 'import-opaque-id.pdf' ] as $original => $expected ) {
    IARF_Media_Registry::$name = $original;
    $response = IARF_Media_Derivative_Service::filter_rest_attachment(
        new WP_REST_Response( [ 'title' => [ 'rendered' => 'Existing title' ] ] ), (object) [ 'ID' => 42 ], null
    );
    $data = $response->get_data();
    if ( $data['filename'] !== $expected || $data['title']['rendered'] !== 'Existing title'
        || $data['source_url'] !== 'https://example.test/wp-json/iarf/v1/media/42/file'
        || $data['iarf_download_url'] !== 'https://example.test/wp-json/iarf/v1/media/42/file?download=1' ) {
        throw new RuntimeException( 'Media filename projection changed identity or failed filename recovery.' );
    }
}
echo "Activity media filename projection passed.\n";
