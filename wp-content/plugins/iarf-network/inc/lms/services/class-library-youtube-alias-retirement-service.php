<?php
/**
 * Accounted reciprocal owned YouTube alias retirement.
 *
 * @package IARF_Network
 *
 * phpcs:disable WordPress.Files.FileName -- Required LMS service path naming.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-library-owned-maintenance-service.php';

/** Fixed-family facade; preserves the finite maintenance interface. */
final class IARF_LMS_Library_YouTube_Alias_Retirement_Service {
	/**
	 * Fixed family engine.
	 *
	 * @var IARF_LMS_Library_Owned_Maintenance_Service
	 */
	private IARF_LMS_Library_Owned_Maintenance_Service $service;

	/**
	 * Use the current WordPress connection.
	 *
	 * @param wpdb $database Current connection.
	 */
	public function __construct( wpdb $database ) {
		$this->service = IARF_LMS_Library_Owned_Maintenance_Service::youtube_aliases( $database );
	}

	/**
	 * Prepare a bounded private plan.
	 *
	 * @param array  $selection Exact reciprocal identities.
	 * @param int    $actor_id Current administrator.
	 * @param string $expected_home Exact current installation.
	 * @return array|WP_Error
	 */
	public function plan( array $selection, int $actor_id, string $expected_home ): array|WP_Error {
		return $this->service->plan( $selection, $actor_id, $expected_home );
	}

	/**
	 * Apply or exactly restore the private preimage.
	 *
	 * @param array $plan Private plan.
	 * @param int   $actor_id Current administrator.
	 * @param bool  $inverse Restore before bytes.
	 * @return array|WP_Error
	 */
	public function apply( array $plan, int $actor_id, bool $inverse = false ): array|WP_Error {
		return $this->service->apply( $plan, $actor_id, $inverse );
	}

	/**
	 * Observe exact desired state without writes.
	 *
	 * @param array $plan Private plan.
	 * @param int   $actor_id Current administrator.
	 * @param bool  $inverse Observe before bytes.
	 * @return array|WP_Error
	 */
	public function verify( array $plan, int $actor_id, bool $inverse = false ): array|WP_Error {
		return $this->service->verify( $plan, $actor_id, $inverse );
	}
}
