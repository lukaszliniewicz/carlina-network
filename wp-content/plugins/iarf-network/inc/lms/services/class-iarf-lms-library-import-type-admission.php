<?php
/**
 * Checked current root taxonomy admission for initial Library imports.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Checked current root taxonomy admission for initial Library imports. */
final class IARF_LMS_Library_Import_Type_Admission {
	/**
	 * Lock the prepared root type before item locks, matching taxonomy deletion order.
	 *
	 * @param array<string, mixed> $course_item Prepared normalized root.
	 * @param string               $terms_table Library terms table.
	 * @param callable():WP_Error  $unavailable Finite unavailable failure.
	 * @param callable():WP_Error  $changed Finite changed failure.
	 * @return array{item_id:int, term_id:int, slug:string}|WP_Error
	 */
	public static function lock_prepared( array $course_item, string $terms_table, callable $unavailable, callable $changed ) {
		global $wpdb;

		$eligibility = new IARF_LMS_Library_Import_Eligibility();
		$item_id     = $eligibility->positive_id( $course_item['id'] ?? null );
		$types       = $course_item['terms']['type'] ?? null;
		if ( $item_id < 1 || ! is_array( $types ) || empty( $types ) ) {
			return $unavailable();
		}
		foreach ( $types as $type ) {
			if ( is_object( $type ) ) {
				$type = get_object_vars( $type );
			}
			if ( ! is_array( $type ) || ! isset( $type['term_id'], $type['slug'] )
				|| ! is_scalar( $type['term_id'] ) || $eligibility->positive_id( $type['term_id'] ) < 1
				|| ! is_scalar( $type['slug'] ) || ! in_array( (string) $type['slug'], IARF_LMS_Library_Import_Eligibility::SUPPORTED_TYPES, true ) ) {
				return $unavailable();
			}
			$context = array(
				'item_id' => $item_id,
				'term_id' => $eligibility->positive_id( $type['term_id'] ),
				'slug'    => (string) $type['slug'],
			);
		}
		if ( count( $types ) !== 1 ) {
			return $changed();
		}
		if ( ! isset( $course_item['type_slug'] ) || ! is_scalar( $course_item['type_slug'] ) ) {
			return $unavailable();
		}
		if ( $context['slug'] !== (string) $course_item['type_slug'] ) {
			return $changed();
		}
		try {
			$wpdb->last_error = '';
			$row              = $wpdb->get_row(
				$wpdb->prepare( 'SELECT term_id, taxonomy, slug FROM %i WHERE term_id=%d LOCK IN SHARE MODE', $terms_table, $context['term_id'] ),
				ARRAY_A
			);
			$query_error      = self::read_query_error( $wpdb );
		} catch ( Throwable $error ) {
			return $unavailable();
		}
		if ( '' !== $query_error ) {
			return $unavailable();
		}
		if ( null === $row ) {
			return $changed();
		}
		if ( ! is_array( $row ) || ! isset( $row['term_id'], $row['taxonomy'], $row['slug'] )
			|| ! is_scalar( $row['term_id'] ) || $eligibility->positive_id( $row['term_id'] ) < 1
			|| ! is_scalar( $row['taxonomy'] ) || '' === trim( (string) $row['taxonomy'] )
			|| ! is_scalar( $row['slug'] ) || '' === trim( (string) $row['slug'] ) ) {
			return $unavailable();
		}
		if ( $eligibility->positive_id( $row['term_id'] ) !== $context['term_id']
			|| 'type' !== (string) $row['taxonomy'] || $context['slug'] !== (string) $row['slug'] ) {
			return $changed();
		}
		return $context;
	}

	/**
	 * Admit the complete current root type membership before ordinary policy reads.
	 *
	 * The successful locking read is the admission point. The exact admitted term
	 * and relationship remain locked through the caller's owned commit; additional
	 * membership after admission can be a later edit under READ COMMITTED.
	 *
	 * @param array{item_id:int, term_id:int, slug:string} $context Locked prepared type.
	 * @param string                                       $terms_table Library terms table.
	 * @param string                                       $relationships_table Library relationships table.
	 * @param callable():WP_Error                          $unavailable Finite unavailable failure.
	 * @param callable():WP_Error                          $changed Finite changed failure.
	 * @return true|WP_Error
	 */
	public static function admit_membership( array $context, string $terms_table, string $relationships_table, callable $unavailable, callable $changed ) {
		global $wpdb;

		try {
			$wpdb->last_error = '';
			$rows             = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT r.item_id, r.term_id, t.taxonomy, t.slug FROM %i r INNER JOIN %i t ON t.term_id=r.term_id WHERE r.item_id=%d AND t.taxonomy=%s ORDER BY r.term_id ASC LOCK IN SHARE MODE',
					$relationships_table,
					$terms_table,
					$context['item_id'],
					'type'
				),
				ARRAY_A
			);
			$query_error      = self::read_query_error( $wpdb );
		} catch ( Throwable $error ) {
			return $unavailable();
		}
		if ( '' !== $query_error || ! is_array( $rows ) ) {
			return $unavailable();
		}
		$eligibility = new IARF_LMS_Library_Import_Eligibility();
		$seen        = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['item_id'], $row['term_id'], $row['taxonomy'], $row['slug'] )
				|| ! is_scalar( $row['item_id'] ) || $eligibility->positive_id( $row['item_id'] ) !== $context['item_id']
				|| ! is_scalar( $row['term_id'] ) || $eligibility->positive_id( $row['term_id'] ) < 1
				|| isset( $seen[ $eligibility->positive_id( $row['term_id'] ) ] )
				|| ! is_scalar( $row['taxonomy'] ) || '' === trim( (string) $row['taxonomy'] )
				|| ! is_scalar( $row['slug'] ) || '' === trim( (string) $row['slug'] ) ) {
				return $unavailable();
			}
			$seen[ $eligibility->positive_id( $row['term_id'] ) ] = true;
		}
		if ( count( $rows ) !== 1 ) {
			return $changed();
		}
		$row = reset( $rows );
		if ( $eligibility->positive_id( $row['term_id'] ) !== $context['term_id']
			|| 'type' !== (string) $row['taxonomy'] || $context['slug'] !== (string) $row['slug'] ) {
			return $changed();
		}
		return true;
	}

	/**
	 * Capture the immediate diagnostic through a strict scalar boundary.
	 *
	 * @param wpdb $database Current import connection.
	 * @return string Current query diagnostic.
	 */
	private static function read_query_error( wpdb $database ): string {
		return $database->last_error;
	}
}
