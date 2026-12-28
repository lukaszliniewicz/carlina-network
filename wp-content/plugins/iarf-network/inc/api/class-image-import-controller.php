<?php
if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Image_Import_Controller {
    private static $registered = false;

    public static function register_hooks() {
        if ( self::$registered ) return;
        self::$registered = true;
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function register_routes() {
        foreach ( [
            'media' => [
                'destination' => IARF_Image_Import_Service::DESTINATION_PROTECTED,
                'preview'     => 'preview_protected',
                'import'      => 'import_protected',
                'permission'  => 'can_import_protected',
            ],
            'editorial' => [
                'destination' => IARF_Image_Import_Service::DESTINATION_EDITORIAL,
                'preview'     => 'preview_editorial',
                'import'      => 'import_editorial',
                'permission'  => 'can_import_editorial',
            ],
        ] as $prefix => $route ) {
            register_rest_route( 'iarf/v1', '/' . $prefix . '/image-import/preview', [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, $route['preview'] ],
                'permission_callback' => [ __CLASS__, $route['permission'] ],
                'args'                => self::route_args( false ),
                'iarf_mcp'            => [
                    'summary'      => 'Validate one image source and destination policy without creating an attachment, protected object, derivative, or reference.',
                    'semantics'    => 'preview',
                    'side_effects' => [],
                ],
            ] );
            register_rest_route( 'iarf/v1', '/' . $prefix . '/image-import', [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, $route['import'] ],
                'permission_callback' => [ __CLASS__, $route['permission'] ],
                'args'                => self::route_args( true ),
                'iarf_mcp'            => [
                    'summary'      => IARF_Image_Import_Service::DESTINATION_EDITORIAL === $route['destination']
                        ? 'Import one validated image as an ordinary public WordPress Media Library attachment.'
                        : 'Import one validated image into protected Network storage with an authorized owner/reference policy.',
                    'semantics'    => 'create',
                    'idempotency'  => 'A caller-stable idempotency_key is required. Identical retries replay; changed input conflicts.',
                    'side_effects' => IARF_Image_Import_Service::DESTINATION_EDITORIAL === $route['destination']
                        ? [ 'Creates a conventional WordPress attachment and responsive image metadata.' ]
                        : [ 'Creates a protected media object, compatibility attachment, access reference, and derivative job.' ],
                ],
            ] );
        }
    }

    public static function preview_protected( WP_REST_Request $request ) {
        return self::handle_preview( $request, IARF_Image_Import_Service::DESTINATION_PROTECTED );
    }

    public static function import_protected( WP_REST_Request $request ) {
        return self::handle_import( $request, IARF_Image_Import_Service::DESTINATION_PROTECTED );
    }

    public static function preview_editorial( WP_REST_Request $request ) {
        return self::handle_preview( $request, IARF_Image_Import_Service::DESTINATION_EDITORIAL );
    }

    public static function import_editorial( WP_REST_Request $request ) {
        return self::handle_import( $request, IARF_Image_Import_Service::DESTINATION_EDITORIAL );
    }

    public static function can_import_protected() {
        return self::approved_actor();
    }

    public static function can_import_editorial() {
        $approved = self::approved_actor();
        if ( true !== $approved ) return $approved;

        return current_user_can( 'upload_files' )
            ? true
            : new WP_Error( 'rest_forbidden', 'You cannot add images to the WordPress Media Library.', [ 'status' => 403 ] );
    }

    private static function approved_actor() {
        if ( function_exists( 'iarf_rest_require_approved_user' ) ) {
            return iarf_rest_require_approved_user();
        }
        return is_user_logged_in()
            ? true
            : new WP_Error( 'rest_forbidden', 'Authentication is required to import images.', [ 'status' => 401 ] );
    }

    /**
     * A protected usage reserved for one owning service never enters through the
     * generic route: the course text figure upload names it on its direct call.
     *
     * @param array<string,mixed> $params Request body.
     * @return WP_Error|null
     */
    public static function internal_usage_guard( array $params ) {
        if ( 'lms_page_figure' === sanitize_key( (string) ( $params['usage'] ?? '' ) ) ) {
            return new WP_Error( 'image_import_usage_forbidden', 'This image usage is reserved for the course text figure upload.', [ 'status' => 403, 'path' => '/usage' ] );
        }
        return null;
    }

    /**
     * A Drive file is read with the site's own Drive account, so only a member who
     * may already add images to the Media Library may name one.
     *
     * @param array<string,mixed> $params Request body.
     * @return WP_Error|null
     */
    public static function drive_guard( array $params ) {
        if ( '' === trim( (string) ( $params['gdrive_file_id'] ?? '' ) ) ) return null;
        if ( current_user_can( 'upload_files' ) ) return null;
        return new WP_Error( 'image_import_drive_forbidden', 'You cannot import images from Google Drive.', [ 'status' => 403, 'path' => '/gdrive_file_id' ] );
    }

    private static function handle_preview( WP_REST_Request $request, $destination ) {
        $guard = self::internal_usage_guard( (array) $request->get_json_params() );
        if ( is_wp_error( $guard ) ) return $guard;
        $drive = self::drive_guard( (array) $request->get_json_params() );
        if ( is_wp_error( $drive ) ) return $drive;
        $service = new IARF_Image_Import_Service();
        return rest_ensure_response( $service->preview(
            $destination,
            (array) $request->get_json_params(),
            get_current_user_id()
        ) );
    }

    private static function handle_import( WP_REST_Request $request, $destination ) {
        $guard = self::internal_usage_guard( (array) $request->get_json_params() );
        if ( is_wp_error( $guard ) ) return $guard;
        $drive = self::drive_guard( (array) $request->get_json_params() );
        if ( is_wp_error( $drive ) ) return $drive;
        $service = new IARF_Image_Import_Service();
        $result = $service->import(
            $destination,
            (array) $request->get_json_params(),
            get_current_user_id()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    private static function route_args( $write ) {
        return [
            'attachment_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => false ],
            'gdrive_file_id' => [ 'type' => 'string', 'maxLength' => 255, 'required' => false ],
            'source_url' => [ 'type' => 'string', 'format' => 'uri', 'maxLength' => 2048, 'required' => false ],
            'content_base64' => [ 'type' => 'string', 'maxLength' => 11184864, 'required' => false ],
            'filename' => [ 'type' => 'string', 'maxLength' => 255, 'required' => false ],
            'mime_type' => [ 'type' => 'string', 'maxLength' => 100, 'required' => false ],
            'title' => [ 'type' => 'string', 'maxLength' => 255, 'required' => false ],
            'alt_text' => [ 'type' => 'string', 'maxLength' => 1000, 'required' => false ],
            'decorative' => [ 'type' => 'boolean', 'required' => false ],
            'caption' => [ 'type' => 'string', 'maxLength' => 4000, 'required' => false ],
            'description' => [ 'type' => 'string', 'maxLength' => 20000, 'required' => false ],
            'creator' => [ 'type' => 'string', 'maxLength' => 255, 'required' => false ],
            'source_label' => [ 'type' => 'string', 'maxLength' => 255, 'required' => false ],
            'source_url_attribution' => [ 'type' => 'string', 'format' => 'uri', 'maxLength' => 2048, 'required' => false ],
            'licence' => [ 'type' => 'string', 'maxLength' => 255, 'required' => false ],
            'rights_note' => [ 'type' => 'string', 'maxLength' => 4000, 'required' => false ],
            'checksum_sha256' => [ 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$', 'required' => false ],
            'idempotency_key' => [
                'type'      => 'string',
                'minLength' => 1,
                'maxLength' => 128,
                'pattern'   => '^[A-Za-z0-9._:-]+$',
                'required'  => $write,
            ],
            'owner_user_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => false ],
            'usage' => [ 'type' => 'string', 'maxLength' => 64, 'required' => false ],
            'visibility' => [ 'type' => 'string', 'maxLength' => 64, 'required' => false ],
            'reference_type' => [ 'type' => 'string', 'maxLength' => 64, 'required' => false ],
            'reference_id' => [ 'type' => 'integer', 'minimum' => 0, 'required' => false ],
            'group_id' => [ 'type' => 'integer', 'minimum' => 0, 'required' => false ],
            'course_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => false ],
            'application_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => false ],
            'role' => [ 'type' => 'string', 'maxLength' => 64, 'required' => false ],
            'parent_post_id' => [ 'type' => 'integer', 'minimum' => 0, 'required' => false ],
        ];
    }
}
