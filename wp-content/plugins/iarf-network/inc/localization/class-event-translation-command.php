<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * `wp iarf-cal translations <list|show|review|publish|unpublish> <event-id> [<lang>]`
 *
 * Thin wrapper over IARF_Event_Translation_Service. Publication stays an
 * explicit human step with expected revisions.
 */
final class IARF_Event_Translation_Command {
	private $service;

	public function __construct( $service = null ) {
		$this->service = $service;
	}

	/** Print the error code too: the service gives every refusal the same message. */
	private static function fail( WP_Error $error ): void {
		WP_CLI::error( sprintf( '%s (%s)', $error->get_error_message(), $error->get_error_code() ) );
	}

	public function __invoke( array $args, array $assoc_args ): void {
		$action = (string) ( $args[0] ?? '' );
		$event_id = (int) ( $args[1] ?? 0 );
		$language = (string) ( $args[2] ?? '' );
		if ( ! in_array( $action, [ 'list', 'show', 'review', 'publish', 'unpublish' ], true ) || $event_id < 1 ) {
			WP_CLI::error( 'Usage: wp iarf-cal translations <list|show|review|publish|unpublish> <event-id> [<lang>] [--expected-working-revision=] [--expected-published-revision=]' );
			return;
		}
		try {
			$key = $this->key_for_event( $event_id );
			if ( is_wp_error( $key ) ) { self::fail( $key ); return; }
			if ( 'list' === $action ) {
				$result = $this->service()->translations_for_key( $key );
				if ( is_wp_error( $result ) ) { self::fail( $result ); return; }
				if ( 'html' !== ( $assoc_args['include'] ?? '' ) ) {
					$result['translations'] = array_map( [ self::class, 'without_html' ], $result['translations'] );
				}
				WP_CLI::line( (string) wp_json_encode( $result ) );
				return;
			}
			if ( '' === $language ) { WP_CLI::error( 'A language tag is required for this action.' ); return; }
			if ( 'show' === $action ) {
				$result = $this->service()->status( $key, $language );
				if ( is_wp_error( $result ) ) { self::fail( $result ); return; }
				WP_CLI::line( (string) wp_json_encode( $result ) );
				return;
			}
			$status = 'review' === $action ? 'in_review' : ( 'publish' === $action ? 'publish' : 'unpublish' );
			$args_for_call = [
				'key' => $key,
				'target_language' => $language,
				'status' => $status,
				'expected_working_revision' => isset( $assoc_args['expected-working-revision'] ) ? (int) $assoc_args['expected-working-revision'] : 0,
				'expected_published_revision' => isset( $assoc_args['expected-published-revision'] ) ? (int) $assoc_args['expected-published-revision'] : 0,
				'idempotency_key' => 'cli-' . substr( hash( 'sha256', $key . '|' . $language . '|' . $status . '|' . (string) ( $assoc_args['expected-working-revision'] ?? '' ) . '|' . (string) ( $assoc_args['expected-published-revision'] ?? '' ) ), 0, 48 ),
			];
			$result = $this->service()->execute( 'transition', $args_for_call, (int) get_current_user_id() );
			if ( is_wp_error( $result ) ) { self::fail( $result ); return; }
			WP_CLI::line( (string) wp_json_encode( $result ) );
		} catch ( Throwable $error ) {
			WP_CLI::error( 'The event translation command failed.' );
		}
	}

	private function key_for_event( int $event_id ) {
		if ( ! class_exists( 'IARF_Cal_Database' ) ) return new WP_Error( 'event_translations_unavailable', 'Event translations are unavailable.', [ 'status' => 503 ] );
		$event = IARF_Cal_Database::get_event( $event_id );
		if ( ! $event ) return new WP_Error( 'event_source_not_found', 'Event not found.', [ 'status' => 404 ] );
		return $this->service()->key_for_event( [ 'id' => (int) $event->id, 'recurrence_id' => (string) ( $event->recurrence_id ?? '' ) ] );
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
}
