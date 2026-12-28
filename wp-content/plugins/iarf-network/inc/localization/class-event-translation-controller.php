<?php
/** Closed administrator REST surface for calendar event translations. */
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-content-translation-schema.php';

final class IARF_Event_Translation_Controller {
	private $service;

	public function __construct( $service = null ) {
		$this->service = $service;
	}

	public function authorize_admin() {
		return get_current_user_id() > 0 && current_user_can( 'manage_options' )
			? true : new WP_Error( 'translation_forbidden', 'Administrator authority is required.', [ 'status' => 403 ] );
	}

	public static function register_routes(): void {
		$controller = new self();
		$lang = '(?P<lang>[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*)';
		$pattern = '^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$';
		$id = [ 'type' => 'integer', 'minimum' => 1 ];
		$language = [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 35, 'pattern' => $pattern ];
		$hash = [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ];
		$key = [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 128, 'pattern' => '^[\x21-\x7e]+$' ];
		$revision = [ 'type' => 'integer', 'minimum' => 0 ];
		$boolean = [ 'type' => 'boolean' ];
		$replace = [ 'type' => 'boolean' ];
		$routes = [
			'/events/translations/settings' => [ 'GET' => [], 'POST' => [ 'install' => [ 'type' => 'boolean', 'enum' => [ true ] ], 'enabled' => $boolean, 'lms_event_equivalents_enabled' => $boolean ] ],
			'/events/(?P<id>\d+)/translations' => [ 'GET' => [ 'id' => $id, 'include' => [ 'type' => 'string', 'enum' => [ 'html' ] ] ] ],
			'/events/(?P<id>\d+)/translations/' . $lang => [ 'GET' => [ 'id' => $id, 'lang' => $language ] ],
			'/events/(?P<id>\d+)/translations/' . $lang . '/draft' => [ 'POST' => [ 'id' => $id, 'lang' => $language, 'title' => [ 'type' => 'string', 'maxLength' => 255 ], 'html' => [ 'type' => 'string', 'maxLength' => 262144 ], 'source_hash' => $hash, 'expected_working_revision' => $revision, 'idempotency_key' => $key, 'replace_person_version' => $replace ] ],
			'/events/(?P<id>\d+)/translations/' . $lang . '/transition' => [ 'POST' => [ 'id' => $id, 'lang' => $language, 'status' => [ 'type' => 'string', 'enum' => [ 'draft', 'in_review', 'publish', 'unpublish' ] ], 'expected_working_revision' => $revision, 'expected_published_revision' => $revision, 'replace_person_version' => $replace ] ],
		];
		foreach ( $routes as $path => $methods ) {
			$endpoints = [];
			foreach ( $methods as $method => $args ) {
				$endpoints[] = [
					'methods' => $method,
					'callback' => [ $controller, 'handle' ],
					'permission_callback' => [ $controller, 'authorize_admin' ],
					'args' => $args,
				];
			}
			register_rest_route( 'iarf-cal/v1', $path, $endpoints );
		}
	}

	public function handle( $request ) {
		$allowed = $this->authorize_admin();
		if ( is_wp_error( $allowed ) ) return self::response( $allowed );
		$route = (string) $request->get_route();
		$args = (array) $request->get_params();
		$settings = (bool) preg_match( '#^/iarf-cal/v1/events/translations/settings$#', $route );
		// The feature gate precedes routing: with event translations off, every
		// other route is unavailable rather than unknown or malformed.
		if ( ! $settings ) {
			$status = IARF_Content_Translation_Schema::status();
			if ( empty( $status['ready'] ) || empty( $status['enabled'] ) ) {
				return self::response( new WP_Error( 'event_translations_unavailable', 'Event translations are unavailable.', [ 'status' => 503 ] ) );
			}
		}
		if ( $settings ) {
			return self::response( $this->settings( $args, (string) $request->get_method() ) );
		}
		if ( preg_match( '#^/iarf-cal/v1/events/(\d+)/translations/([A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*)/draft$#', $route, $matches ) ) {
			unset( $args['id'], $args['lang'] );
			return self::response( $this->draft( (int) $matches[1], $matches[2], $args ) );
		}
		if ( preg_match( '#^/iarf-cal/v1/events/(\d+)/translations/([A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*)/transition$#', $route, $matches ) ) {
			// WordPress merges the route groups (id, lang) into get_params().
			unset( $args['id'], $args['lang'] );
			return self::response( $this->transition( (int) $matches[1], $matches[2], $args ) );
		}
		if ( preg_match( '#^/iarf-cal/v1/events/(\d+)/translations/([A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*)$#', $route, $matches ) ) {
			unset( $args['id'], $args['lang'] );
			return self::response( $this->show( (int) $matches[1], $matches[2], $args ) );
		}
		if ( preg_match( '#^/iarf-cal/v1/events/(\d+)/translations$#', $route, $matches ) ) {
			unset( $args['id'] );
			return self::response( $this->index( (int) $matches[1], $args ) );
		}
		return self::response( new WP_Error( 'translation_unknown_route', 'Unknown event translation route.', [ 'status' => 404 ] ) );
	}

	private function settings( array $args, string $method = 'POST' ) {
		if ( 'GET' !== $method ) {
			return $this->write_settings( $args );
		}
		if ( [] !== $args ) return new WP_Error( 'translation_unknown_parameter', 'Settings reads accept no parameters.', [ 'status' => 400 ] );
		return self::with_lms_switch( IARF_Content_Translation_Schema::status() );
	}

	/**
	 * The settings status plus the switch for equivalents of LMS-published
	 * events, which come from course translations and need no store.
	 */
	private static function with_lms_switch( array $status ): array {
		$status['lms_event_equivalents_enabled'] = (bool) get_option( 'iarf_cal_lms_event_equivalents_enabled', false );
		return $status;
	}

	private function write_settings( array $args ) {
		$unknown = array_diff( array_keys( $args ), [ 'install', 'enabled', 'lms_event_equivalents_enabled' ] );
		if ( [] !== $unknown ) return new WP_Error( 'translation_unknown_parameter', 'Unknown event translation parameter.', [ 'status' => 400 ] );
		if ( rest_sanitize_boolean( $args['install'] ?? false ) ) {
			// The version history and the run journal live in the activity store.
			$installed = IARF_Activity_Translation_Schema::install();
			if ( is_wp_error( $installed ) ) return $installed;
			$installed = IARF_Content_Translation_Schema::install();
			if ( is_wp_error( $installed ) ) return $installed;
		}
		$status = IARF_Content_Translation_Schema::status();
		if ( array_key_exists( 'enabled', $args ) ) {
			$enabled = rest_sanitize_boolean( $args['enabled'] );
			if ( $enabled && empty( $status['ready'] ) ) return new WP_Error( 'translation_schema_unavailable', 'Install the event translation schema before enabling it.', [ 'status' => 409 ] );
			update_option( 'iarf_event_translations_enabled', $enabled, false );
			$status = IARF_Content_Translation_Schema::status();
			if ( (bool) $status['enabled'] !== $enabled ) return new WP_Error( 'translation_settings_write_failed', 'Event translation settings could not be verified.', [ 'status' => 503 ] );
		}
		if ( array_key_exists( 'lms_event_equivalents_enabled', $args ) ) {
			$lms = rest_sanitize_boolean( $args['lms_event_equivalents_enabled'] );
			update_option( 'iarf_cal_lms_event_equivalents_enabled', $lms, false );
			if ( (bool) get_option( 'iarf_cal_lms_event_equivalents_enabled', false ) !== $lms ) return new WP_Error( 'translation_settings_write_failed', 'Event translation settings could not be verified.', [ 'status' => 503 ] );
		}
		return self::with_lms_switch( $status );
	}

	private function index( int $event_id, array $args ) {
		$unknown = array_diff( array_keys( $args ), [ 'include' ] );
		if ( [] !== $unknown ) return self::parameter_error();
		$service = $this->service();
		$key = $this->key_for_event( $event_id );
		if ( is_wp_error( $key ) ) return $key;
		$result = $service->translations_for_key( $key );
		if ( is_wp_error( $result ) ) return $result;
		if ( 'html' !== ( $args['include'] ?? '' ) ) $result['translations'] = array_map( [ self::class, 'without_html' ], $result['translations'] );
		return $result;
	}

	private function show( int $event_id, string $language, array $args ) {
		if ( [] !== $args ) return self::parameter_error();
		$service = $this->service();
		$key = $this->key_for_event( $event_id );
		if ( is_wp_error( $key ) ) return $key;
		return $service->status( $key, $language );
	}

	private function draft( int $event_id, string $language, array $args ) {
		$unknown = array_diff( array_keys( $args ), [ 'title', 'html', 'source_hash', 'expected_working_revision', 'idempotency_key', 'replace_person_version' ] );
		if ( [] !== $unknown ) return self::parameter_error();
		$revision = self::revision( $args['expected_working_revision'] ?? null );
		if ( null === $revision ) return self::invalid_parameter();
		$key = $this->key_for_event( $event_id );
		if ( is_wp_error( $key ) ) return $key;
		$args['key'] = $key;
		$args['target_language'] = $language;
		$args['expected_working_revision'] = $revision;
		return $this->service()->execute( 'save_draft', $args, get_current_user_id() );
	}

	private function transition( int $event_id, string $language, array $args ) {
		$unknown = array_diff( array_keys( $args ), [ 'status', 'expected_working_revision', 'expected_published_revision', 'replace_person_version' ] );
		if ( [] !== $unknown ) return self::parameter_error();
		$working = self::revision( $args['expected_working_revision'] ?? null );
		$published = self::revision( $args['expected_published_revision'] ?? null );
		if ( null === $working || null === $published ) return self::invalid_parameter();
		$key = $this->key_for_event( $event_id );
		if ( is_wp_error( $key ) ) return $key;
		$args['key'] = $key;
		$args['target_language'] = $language;
		$args['expected_working_revision'] = $working;
		$args['expected_published_revision'] = $published;
		$args['idempotency_key'] = 'rest-' . substr( hash( 'sha256', $key . '|' . $language . '|' . (string) ( $args['status'] ?? '' ) . '|' . (string) $args['expected_working_revision'] . '|' . (string) $args['expected_published_revision'] ), 0, 48 );
		return $this->service()->execute( 'transition', $args, get_current_user_id() );
	}

	/** A revision sent as a string of digits is the same revision; anything else is bad input. */
	private static function revision( $value ): ?int {
		if ( is_int( $value ) ) return $value;
		if ( is_string( $value ) && '' !== $value && ctype_digit( $value ) ) return (int) $value;
		return null;
	}

	private function key_for_event( int $event_id ) {
		if ( $event_id < 1 ) return new WP_Error( 'event_source_not_found', 'Event not found.', [ 'status' => 404 ] );
		if ( ! class_exists( 'IARF_Cal_Database' ) ) return new WP_Error( 'event_translations_unavailable', 'Event translations are unavailable.', [ 'status' => 503 ] );
		$event = IARF_Cal_Database::get_event( $event_id );
		if ( ! $event ) return new WP_Error( 'event_source_not_found', 'Event not found.', [ 'status' => 404 ] );
		$row = [ 'id' => (int) $event->id, 'recurrence_id' => (string) ( $event->recurrence_id ?? '' ) ];
		return $this->service()->key_for_event( $row );
	}

	private function service() {
		if ( null === $this->service ) $this->service = new IARF_Event_Translation_Service();
		return $this->service;
	}

	private static function without_html( array $translation ): array {
		foreach ( [ 'working', 'published' ] as $slot ) {
			if ( is_array( $translation[$slot] ?? null ) ) unset( $translation[$slot]['html'] );
		}
		return $translation;
	}

	private static function parameter_error(): WP_Error {
		return new WP_Error( 'translation_unknown_parameter', 'Unknown event translation parameter.', [ 'status' => 400 ] );
	}

	private static function invalid_parameter(): WP_Error {
		return new WP_Error( 'translation_invalid_parameter', 'A translation parameter is invalid.', [ 'status' => 400 ] );
	}

	private static function response( $result ) {
		$response = is_wp_error( $result ) ? rest_convert_error_to_response( $result ) : rest_ensure_response( $result );
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'Vary', 'Authorization, Cookie' );
		return $response;
	}
}
