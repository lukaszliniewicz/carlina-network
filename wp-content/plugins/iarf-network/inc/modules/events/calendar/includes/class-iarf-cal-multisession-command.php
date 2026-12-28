<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-iarf-cal-multisession-store.php';

/**
 * Run post-commit Calendar projections for an atomically saved multi-session event.
 */
final class IARF_Cal_Multisession_Command {
	const COMMITTED_ERROR = 'The event was saved, but related updates could not be completed. Reload it before making further changes.';

	/**
	 * Save an event and synchronously deliver its existing Calendar projections.
	 *
	 * @param object      $database       WordPress database connection.
	 * @param object      $original_event Original event snapshot.
	 * @param array       $parent_data    Normalized parent payload.
	 * @param array       $sessions       Normalized child payloads.
	 * @param mixed       $tags           Null retains current links; an array replaces them.
	 * @return array|WP_Error
	 */
	public static function execute( $database, $original_event, array $parent_data, array $sessions, $tags = null ) {
		global $wpdb;
		if ( $wpdb !== $database ) {
			return self::error( 'iarf_cal_multisession_database_unavailable', false );
		}

		$store = new IARF_Cal_Multisession_Store( $database );
		$receipt = $store->save( $original_event, $parent_data, $sessions, $tags );
		if ( is_wp_error( $receipt ) ) {
			return $receipt;
		}

		try {
			if ( ! function_exists( 'iarf_cal_bump_public_cache_version' ) ) {
				return self::error( 'iarf_cal_multisession_projection_failed', true );
			}
			$cache_result = iarf_cal_bump_public_cache_version();
			if ( is_wp_error( $cache_result ) ) {
				return self::error( 'iarf_cal_multisession_projection_failed', true );
			}

			foreach ( $receipt['changed_events'] as $changed ) {
				$event = isset( $changed['event'] ) ? $changed['event'] : null;
				$operation = isset( $changed['operation'] ) ? $changed['operation'] : '';
				if ( ! is_object( $event ) || empty( $event->id ) || ! in_array( $operation, array( 'created', 'updated' ), true ) ) {
					return self::error( 'iarf_cal_multisession_projection_failed', true );
				}

				if ( 'session' !== (string) ( $event->event_type ?? '' ) ) {
					$shadow_result = IARF_Cal_Database::sync_shadow_post( (int) $event->id, true );
					if ( false === $shadow_result || is_wp_error( $shadow_result ) ) {
						return self::error( 'iarf_cal_multisession_projection_failed', true );
					}
				}

				if ( class_exists( 'IARF_Cal_Protected_Media' ) ) {
					$media_result = IARF_Cal_Protected_Media::apply_event_save( $event, true );
					if ( is_wp_error( $media_result ) ) {
						return self::error( 'iarf_cal_multisession_projection_failed', true );
					}
				} else {
					return self::error( 'iarf_cal_multisession_projection_failed', true );
				}

				if ( function_exists( 'iarf_cal_register_event_image_source' ) ) {
					$image_result = iarf_cal_register_event_image_source( $event, 'event_saved' );
					if ( is_wp_error( $image_result ) ) {
						return self::error( 'iarf_cal_multisession_projection_failed', true );
					}
				}

				do_action( 'iarf_calendar_event_changed', (int) $event->id, $operation );
			}

			foreach ( $receipt['deleted_events'] as $deleted_event ) {
				if ( ! is_object( $deleted_event ) || empty( $deleted_event->id ) ) {
					return self::error( 'iarf_cal_multisession_projection_failed', true );
				}
				$post_id = isset( $deleted_event->wp_post_id ) ? (int) $deleted_event->wp_post_id : 0;
				if ( $post_id > 0 ) {
					$post = get_post( $post_id );
					if ( $post ) {
						$deleted_post = wp_delete_post( $post_id, true );
						if ( false === $deleted_post || null === $deleted_post || get_post( $post_id ) ) {
							return self::error( 'iarf_cal_multisession_projection_failed', true );
						}
					}
				}
				do_action( 'iarf_calendar_event_changed', (int) $deleted_event->id, 'deleted' );
			}
		} catch ( Throwable $error ) {
			return self::error( 'iarf_cal_multisession_projection_failed', true );
		}

		$parent_id = (int) $receipt['parent_id'];
		$database->last_error = '';
		try {
			$updated_event = IARF_Cal_Database::get_event( $parent_id );
		} catch ( Throwable $error ) {
			return self::error( 'iarf_cal_multisession_response_read_failed', true );
		}
		if ( ! self::clean_diagnostic( $database ) || ! is_object( $updated_event ) ) {
			return self::error( 'iarf_cal_multisession_response_read_failed', true );
		}

		$receipt['updated_event'] = $updated_event;
		return $receipt;
	}

	/**
	 * Build a committed or pre-write failure without leaking internal details.
	 *
	 * @param string $code      Error code.
	 * @param bool   $committed Commit state.
	 * @return WP_Error
	 */
	private static function error( $code, $committed ) {
		return new WP_Error(
			$code,
			$committed ? self::COMMITTED_ERROR : IARF_Cal_Multisession_Store::SAVE_ERROR,
			array(
				'status'    => 503,
				'committed' => $committed,
				'retryable' => false,
			)
		);
	}

	/**
	 * Observe the database diagnostic after the fresh event read.
	 *
	 * @phpstan-impure
	 * @param object $database Database connection.
	 * @return bool
	 */
	private static function clean_diagnostic( $database ) {
		return isset( $database->last_error ) && is_string( $database->last_error ) && '' === $database->last_error;
	}
}
