<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Removes Network media objects that no reference has pointed to for thirty days.
 *
 * An object qualifies when it lost its last reference (the registry records that time) and the thirty days have
 * passed. An object that never recorded such a loss is counted and kept, as is one tied to a media-library
 * attachment: removing either would need a decision about the attachment as well. Until the command has been run
 * once with --apply, the daily job counts and logs and removes nothing.
 */
final class IARF_Media_Orphan_Sweep {
	const HOOK = 'iarf_network_media_orphan_sweep';
	const GRACE_SECONDS = 2592000;
	const ARMED_OPTION = 'iarf_network_media_sweep_armed';
	const REPORT_OPTION = 'iarf_network_media_sweep_report';

	public static function register_hooks() {
		add_action( self::HOOK, [ __CLASS__, 'run_daily' ] );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 3600, 'daily', self::HOOK );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'iarf-network-media sweep', [ __CLASS__, 'cli_sweep' ] );
		}
	}

	/**
	 * The plan for one run: the objects it would remove, and the counts that explain the others.
	 *
	 * @return array{eligible:array<int,int>,eligible_bytes:int,waiting:int,no_record:int,attached:int,attached_bytes:int}|WP_Error
	 */
	public static function plan( int $now = 0 ) {
		$rows = IARF_Media_Registry::unreferenced_objects();
		if ( null === $rows ) {
			return new WP_Error( 'media_sweep_unreadable', 'The unreferenced media objects could not be read.' );
		}
		$now = $now > 0 ? $now : time();
		$plan = [
			'eligible'       => [],
			'eligible_bytes' => 0,
			'waiting'        => 0,
			'no_record'      => 0,
			'attached'       => 0,
			'attached_bytes' => 0,
		];
		foreach ( $rows as $row ) {
			if ( $row['legacy_attachment_id'] > 0 ) {
				$plan['attached']++;
				$plan['attached_bytes'] += $row['bytes'];
			} elseif ( $row['unreferenced_at'] <= 0 ) {
				$plan['no_record']++;
			} elseif ( $now - $row['unreferenced_at'] < self::GRACE_SECONDS ) {
				$plan['waiting']++;
			} else {
				$plan['eligible'][] = $row['id'];
				$plan['eligible_bytes'] += $row['bytes'];
			}
		}
		return $plan;
	}

	/** The daily job: counts and logs every run, and removes the eligible objects only once the sweep is armed. */
	public static function run_daily(): void {
		$plan = self::plan();
		if ( is_wp_error( $plan ) ) {
			error_log( 'iarf-network: the media sweep could not read its objects; nothing was removed.' );
			return;
		}
		$armed = (bool) get_option( self::ARMED_OPTION, false );
		$result = $armed ? self::remove( $plan['eligible'] ) : [ 'removed' => 0, 'failed' => 0, 'kept' => 0 ];
		update_option( self::REPORT_OPTION, [ 'at' => time(), 'armed' => $armed, 'plan' => self::counts( $plan ), 'result' => $result ], false );
		error_log( sprintf(
			'iarf-network: media sweep %s. Eligible: %d objects (%d bytes). Still inside the 30 days: %d. No recorded loss of a reference, kept: %d. Tied to a media-library attachment, kept: %d (%d bytes).',
			$armed ? sprintf( 'removed %d and left %d for the next run', $result['removed'], $result['failed'] + $result['kept'] ) : 'counted only, as it is not armed yet',
			count( $plan['eligible'] ),
			$plan['eligible_bytes'],
			$plan['waiting'],
			$plan['no_record'],
			$plan['attached'],
			$plan['attached_bytes']
		) );
	}

	/**
	 * Removes the objects that are still unreferenced when their turn comes. A reference added since the plan was made
	 * keeps its object, and an object whose files cannot be removed stays for the next run.
	 *
	 * @param array<int,int> $ids Objects from a plan.
	 * @return array{removed:int,failed:int,kept:int}
	 */
	public static function remove( array $ids ): array {
		$result = [ 'removed' => 0, 'failed' => 0, 'kept' => 0 ];
		foreach ( $ids as $object_id ) {
			$object_id = (int) $object_id;
			if ( 0 !== IARF_Media_Registry::reference_count( $object_id ) ) {
				$result['kept']++;
			} elseif ( IARF_Media_Object_Removal::remove( $object_id ) ) {
				$result['removed']++;
			} else {
				$result['failed']++;
			}
		}
		return $result;
	}

	/** wp iarf-network-media sweep [--apply]: counts by default; --apply removes the eligible objects and arms the daily job. */
	public static function cli_sweep( $args, $assoc_args ) {
		unset( $args );
		$apply = ! empty( $assoc_args['apply'] );
		$plan = self::plan();
		if ( is_wp_error( $plan ) ) {
			WP_CLI::error( $plan->get_error_message() );
		}
		$output = self::counts( $plan );
		if ( $apply ) {
			$output['result'] = self::remove( $plan['eligible'] );
			update_option( self::ARMED_OPTION, 1, false );
		}
		WP_CLI::line( wp_json_encode( $output, JSON_PRETTY_PRINT ) );
		if ( ! $apply ) {
			WP_CLI::line( 'Counted only. Run again with --apply to remove the eligible objects, which also arms the daily job.' );
		} elseif ( $output['result']['failed'] > 0 || $output['result']['kept'] > 0 ) {
			WP_CLI::warning( 'Some objects were kept: a reference came back, or their files could not be removed. They stay for the next run.' );
		}
	}

	/** @return array{eligible:int,eligible_bytes:int,waiting:int,no_record:int,attached:int,attached_bytes:int} */
	private static function counts( array $plan ): array {
		return [
			'eligible'       => count( $plan['eligible'] ),
			'eligible_bytes' => $plan['eligible_bytes'],
			'waiting'        => $plan['waiting'],
			'no_record'      => $plan['no_record'],
			'attached'       => $plan['attached'],
			'attached_bytes' => $plan['attached_bytes'],
		];
	}
}
