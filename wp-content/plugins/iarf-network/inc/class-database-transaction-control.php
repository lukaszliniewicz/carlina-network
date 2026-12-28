<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Provides checked database transaction-control mechanics for bounded owners.
 */
final class IARF_Database_Transaction_Control {
	/** @var object */
	private $database;

	/**
	 * @param object $database WordPress database connection.
	 */
	public function __construct( $database ) {
		$this->database = $database;
	}

	/**
	 * Return true for active, false for idle, or null when the state is unknown.
	 *
	 * @return bool|null
	 */
	public function transaction_state() {
		$state = null;
		$previous_suppression = null;
		$suppression_changed = false;
		try {
			$this->database->last_error = '';
			$autocommit = $this->database->get_var( 'SELECT @@session.autocommit' );
			if ( ! $this->has_clean_error( $this->database->last_error ?? null ) || ! in_array( $autocommit, array( 1, '1' ), true ) ) {
				return null;
			}

			$previous_suppression = $this->database->suppress_errors( true );
			if ( ! is_bool( $previous_suppression ) ) return null;
			$suppression_changed = true;

			$name = 'iarf_course_lifecycle_probe_' . bin2hex( random_bytes( 16 ) );
			$this->database->last_error = '';
			$savepoint_sql = $this->database->prepare( 'SAVEPOINT %i', $name );
			if ( ! is_string( $savepoint_sql ) || ! $this->has_clean_error( $this->database->last_error ?? null ) ) return null;
			$saved = $this->query_sql( $savepoint_sql );
			if ( ! is_int( $saved ) || $saved < 0 || ! $this->has_clean_error( $this->database->last_error ?? null ) ) return null;

			$this->database->last_error = '';
			$release_sql = $this->database->prepare( 'RELEASE SAVEPOINT %i', $name );
			if ( ! is_string( $release_sql ) || ! $this->has_clean_error( $this->database->last_error ?? null ) ) return null;
			$released = $this->query_sql( $release_sql );
			if ( is_int( $released ) && $released >= 0 && $this->has_clean_error( $this->database->last_error ?? null ) ) {
				$state = true;
			} elseif ( false === $released && is_string( $this->database->last_error ) && '' !== $this->database->last_error ) {
				$this->database->last_error = '';
				$diagnostic = $this->database->get_row( 'SHOW ERRORS LIMIT 1', ARRAY_A );
				if ( $this->has_clean_error( $this->database->last_error ?? null ) && is_array( $diagnostic ) && in_array( $diagnostic['Code'] ?? null, array( 1305, '1305' ), true ) ) {
					$state = false;
				}
			}
		} catch ( Throwable $error ) {
			$state = null;
		} finally {
			$this->database->last_error = '';
			if ( $suppression_changed ) {
				try {
					$restored_from = $this->database->suppress_errors( $previous_suppression );
					$restored_state = $this->database->suppress_errors( $previous_suppression );
					if ( ! is_bool( $restored_from ) || true !== $restored_from || ! is_bool( $restored_state ) || $previous_suppression !== $restored_state ) {
						$state = null;
					}
				} catch ( Throwable $error ) {
					$state = null;
				}
			}
			$this->database->last_error = '';
		}

		return $state;
	}

	/**
	 * Clear the previous diagnostic and issue one allowed transaction control query.
	 *
	 * @phpstan-impure
	 * @param string $sql Literal transaction statement.
	 * @return mixed Database query result.
	 */
	public function run_query( $sql ) {
		$allowed = array(
			'START TRANSACTION',
			'COMMIT AND NO CHAIN NO RELEASE',
			'ROLLBACK AND NO CHAIN NO RELEASE',
		);
		if ( ! in_array( $sql, $allowed, true ) ) {
			throw new InvalidArgumentException( 'Unsupported database transaction control statement.' );
		}

		return $this->query_sql( $sql );
	}

	/**
	 * Run one transaction control and independently observe transaction state.
	 *
	 * @param string $sql Literal transaction control.
	 * @return array{0:bool,1:bool|null}
	 */
	public function run_control_and_observe( $sql ) {
		try {
			$result = $this->run_query( $sql );
		} catch ( Throwable $error ) {
			$result = null;
		}
		$control_ok = is_int( $result ) && $result >= 0 && $this->has_clean_error( $this->database->last_error ?? null );
		return array( $control_ok, $this->transaction_state() );
	}

	/**
	 * Clear the previous diagnostic and issue one database query.
	 *
	 * @phpstan-impure
	 * @param string $sql SQL statement.
	 * @return mixed Database query result.
	 */
	private function query_sql( $sql ) {
		$this->database->last_error = '';
		return $this->database->query( $sql );
	}

	/**
	 * Whether the most recent operation left an exactly empty wpdb diagnostic.
	 *
	 * @param mixed $last_error The freshly-read diagnostic property.
	 * @return bool
	 */
	private function has_clean_error( $last_error ) {
		return is_string( $last_error ) && '' === $last_error;
	}
}
