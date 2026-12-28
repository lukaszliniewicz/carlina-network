<?php
/**
 * Shared native-shaped idle probe for publication business fixtures.
 *
 * @package IARF_Network
 */

/** Forward only connection-state evidence to the existing SQL-aware fixture. */
trait IARF_Publication_Admission_Probe {
	/**
	 * Shared state-probe fixture, initialized only when the guard runs.
	 *
	 * @var IARF_Course_Lifecycle_Transaction_Test_DB|null
	 */
	private $publication_admission_probe = null;

	/**
	 * Explicit shared probe fault descriptors.
	 *
	 * @var array<string, mixed>
	 */
	public array $publication_probe_options = array();

	/**
	 * Actual simulated connection state.
	 *
	 * @var bool
	 */
	public bool $transaction_open = false;

	/**
	 * Native row cardinality or an injected malformed shape.
	 *
	 * @var mixed
	 */
	public $num_rows = 0;

	/**
	 * Owned business preimage.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $publication_business_preimage = null;

	/**
	 * Forward one probe operation without adding it to business event receipts.
	 *
	 * @param string $method Fixed database probe method.
	 * @param mixed  ...$arguments Probe arguments from the actual control helper.
	 * @return mixed Native-shaped fixture result.
	 */
	private function publication_probe_call( string $method, ...$arguments ) {
		if ( null === $this->publication_admission_probe ) {
			$this->publication_admission_probe = new IARF_Course_Lifecycle_Transaction_Test_DB();
		}
		$this->publication_admission_probe->options          = $this->publication_probe_options;
		$this->publication_admission_probe->autocommit       = array_key_exists( 'autocommit', $this->publication_probe_options ) ? $this->publication_probe_options['autocommit'] : 1;
		$this->publication_admission_probe->last_error       = $this->last_error;
		$this->publication_admission_probe->transaction_open = $this->transaction_open;
		try {
			return $this->publication_admission_probe->{$method}( ...$arguments );
		} finally {
			$this->last_error       = $this->publication_admission_probe->last_error;
			$this->transaction_open = $this->publication_admission_probe->transaction_open;
		}
	}

	/**
	 * Run the actual shared owner control while retaining business durability.
	 *
	 * @param string $query Exact owner SQL.
	 * @param mixed  $result Legacy fixture control result.
	 * @return mixed Shared SQL-aware result.
	 */
	private function publication_control_call( string $query, $result ) {
		$event   = 'START TRANSACTION' === $query ? 'start' : ( 'COMMIT AND NO CHAIN NO RELEASE' === $query ? 'commit' : 'rollback' );
		$options = $this->publication_probe_options;
		if ( ! array_key_exists( $event . '_result', $options ) ) {
			$this->publication_probe_options[ $event . '_result' ] = $result;
		}
		$was_open = $this->transaction_open;
		try {
			return $this->publication_probe_call( 'query', $query );
		} finally {
			$this->publication_probe_options = $options;
			if ( 'start' === $event && ! $was_open && $this->transaction_open ) {
				$this->publication_business_preimage = array();
				foreach ( array( 'courses', 'revisions', 'jobs', 'course_overrides', 'revision_rows', 'job_rows' ) as $field ) {
					if ( property_exists( $this, $field ) ) {
						$this->publication_business_preimage[ $field ] = $this->{$field};
					}
				}
			} elseif ( 'commit' === $event && $was_open && ! $this->transaction_open ) {
				$this->publication_business_preimage = null;
			} elseif ( 'rollback' === $event && $was_open && ! $this->transaction_open ) {
				foreach ( $this->publication_business_preimage ?? array() as $field => $value ) {
					$this->{$field} = $value;
				}
				$this->publication_business_preimage = null;
			}
		}
	}

	/**
	 * Expose actual owner admission evidence to the shared fault protocol.
	 *
	 * @return array Actual schema census receipts.
	 */
	public function publication_admission_evidence(): array {
		return null === $this->publication_admission_probe ? array() : $this->publication_admission_probe->admission_queries;
	}

	/**
	 * Preserve error suppression across the actual connection-state probe.
	 *
	 * @param bool $suppress Requested suppression state.
	 * @return bool Previous suppression state.
	 */
	public function suppress_errors( $suppress = true ): bool {
		return $this->publication_probe_call( 'suppress_errors', $suppress );
	}
}
