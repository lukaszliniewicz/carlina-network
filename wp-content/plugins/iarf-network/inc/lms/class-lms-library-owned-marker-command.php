<?php
/**
 * Private WP-CLI transport for bounded owned Library identity markers.
 *
 * @package IARF_Network
 *
 * phpcs:disable WordPress.Files.FileName -- Existing LMS command path convention.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/services/class-library-marker-maintenance-service.php';
require_once __DIR__ . '/services/class-library-youtube-alias-retirement-service.php';

/** Use private manifest transport without granting policy or preimage authority. */
final class IARF_LMS_Library_Owned_Marker_Command {
	/**
	 * Fixed internal transport family.
	 *
	 * @var bool
	 */
	private bool $aliases = false;

	/**
	 * Select the only other admitted family for the fixed wrapper.
	 *
	 * @return self
	 */
	public static function youtube_aliases(): self {
		$command          = new self();
		$command->aliases = true;
		return $command;
	}

	/**
	 * Fixed manifest family.
	 *
	 * @return string
	 */
	private function family(): string {
		return $this->aliases ? 'lms_owned_youtube_alias_retirement' : 'lms_owned_identity_markers';
	}

	/**
	 * Fixed before/after field.
	 *
	 * @return string
	 */
	private function field(): string {
		return $this->aliases ? 'youtube_id' : 'extra_data';
	}

	/**
	 * Prepare, apply, verify, or exactly restore selected owned identity markers.
	 *
	 * ## OPTIONS
	 *
	 * <phase>
	 * : Exactly one of plan, apply, verify, restore.
	 *
	 * --plan=<path>
	 * : Canonical private manifest path; new for plan, existing otherwise.
	 *
	 * [--bindings=<json>]
	 * : Bounded native identity tuple list; required only for plan.
	 *
	 * [--expected-home=<home>]
	 * : Exact current installation identity; required only for plan.
	 *
	 * [--plan-sha256=<sha256>]
	 * : Exact private manifest byte digest; required except for plan.
	 *
	 * [--yes]
	 * : Explicit mutation authorization; required only for apply or restore.
	 *
	 * [--restored]
	 * : Verify the restored preimage; permitted only for verify.
	 *
	 * @param array $args Positional arguments.
	 * @param array $assoc_args Named arguments.
	 * @throws RuntimeException On a finite validation refusal.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$mutating_dispatched = false;
		$receipt             = array(
			'status'    => 'error',
			'code'      => 'unavailable',
			'committed' => false,
		);
		try {
			$phase = $this->phase( $args, $assoc_args );
			$actor = $this->native_actor( get_current_user_id() );
			$read  = $this->required_callable( array( 'Free_Library_Private_Maintenance_Manifest_File', 'read' ) );
			$probe = $this->required_callable( array( 'Free_Library_Private_Maintenance_Manifest_File', 'is_private_output_path' ) );
			$save  = $this->required_callable( array( 'Free_Library_Private_Maintenance_Manifest_File', 'persist' ) );
			global $wpdb;
			if ( ! $wpdb instanceof wpdb ) {
				throw new RuntimeException( 'unavailable' );
			}
			$service = $this->aliases ? new IARF_LMS_Library_YouTube_Alias_Retirement_Service( $wpdb ) : new IARF_LMS_Library_Marker_Maintenance_Service( $wpdb );
			if ( 'plan' === $phase ) {
				$selection = $this->selection( $assoc_args['bindings'] );
				if ( true !== $probe( $assoc_args['plan'] ) ) {
					throw new RuntimeException( 'invalid' );
				}
				$result = $service->plan( $selection, $actor, $assoc_args['expected-home'] );
				if ( is_wp_error( $result ) ) {
					$receipt = $this->failure( $result, false );
				} else {
					$plan = $this->plan( $result );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native throwing JSON preserves exact private metadata types.
					$json = json_encode( $plan, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION ) . "\n";
					if ( strlen( $json ) > 1048576 ) {
						throw new RuntimeException( 'invalid' );
					}
					$sha = $save( $assoc_args['plan'], $json );
					if ( ! is_string( $sha ) || hash( 'sha256', $json ) !== $sha ) {
						throw new RuntimeException( 'unavailable' );
					}
					$changed = 0;
					foreach ( $plan['rows'] as $row ) {
						$changed += $row[ 'before_' . $this->field() ] !== $row[ 'after_' . $this->field() ] ? 1 : 0;
					}
					$receipt = array(
						'status'            => 'planned',
						'selected_count'    => count( $plan['rows'] ),
						'changed_count'     => $changed,
						'verified_readback' => false,
						'cache_refreshed'   => false,
						'committed'         => false,
						'plan_sha256'       => $sha,
					);
				}
			} else {
				$plan = $read( $assoc_args['plan'], $assoc_args['plan-sha256'] );
				if ( ! is_array( $plan ) ) {
					throw new RuntimeException( 'invalid' );
				}
				$plan = $this->plan( $plan );
				if ( 'verify' === $phase ) {
					$result = $service->verify( $plan, $actor, isset( $assoc_args['restored'] ) );
				} else {
					$mutating_dispatched = true;
					$result              = $service->apply( $plan, $actor, 'restore' === $phase );
				}
				$receipt                = is_wp_error( $result ) ? $this->failure( $result, $mutating_dispatched ) : $this->summary( $result, $phase, isset( $assoc_args['restored'] ) );
				$receipt['plan_sha256'] = $assoc_args['plan-sha256'];
			}
		} catch ( Throwable $error ) {
			$code    = ! $mutating_dispatched && $error instanceof RuntimeException && in_array( $error->getMessage(), array( 'invalid', 'forbidden', 'unavailable' ), true ) ? $error->getMessage() : 'unavailable';
			$receipt = array(
				'status'    => 'error',
				'code'      => $code,
				'committed' => $mutating_dispatched ? 'unknown' : false,
			);
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Receipt contains only fixed finite scalars and validated digests.
		WP_CLI::line( json_encode( $receipt, JSON_THROW_ON_ERROR ) );
		if ( 'error' === $receipt['status'] ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Admit exact native flags without coercion or arbitrary options.
	 *
	 * @param array $args Positional arguments.
	 * @param array $assoc Named arguments.
	 * @return string
	 * @throws RuntimeException On invalid CLI input.
	 */
	private function phase( array $args, array $assoc ): string {
		if ( array_keys( $args ) !== array( 0 ) || ! in_array( $args[0], array( 'plan', 'apply', 'verify', 'restore' ), true ) ) {
			throw new RuntimeException( 'invalid' );
		}
		$phase = $args[0];
		$keys  = 'plan' === $phase ? array( 'plan', 'bindings', 'expected-home' ) : array( 'plan', 'plan-sha256' );
		if ( in_array( $phase, array( 'apply', 'restore' ), true ) ) {
			$keys[] = 'yes';
		} elseif ( 'verify' === $phase && array_key_exists( 'restored', $assoc ) ) {
			$keys[] = 'restored';
		}
		$this->keys( $assoc, $keys );
		foreach ( $assoc as $key => $value ) {
			if ( in_array( $key, array( 'yes', 'restored' ), true ) ? true !== $value : ( ! is_string( $value ) || '' === $value ) ) {
				throw new RuntimeException( 'invalid' );
			}
		}
		if ( isset( $assoc['plan-sha256'] ) && 1 !== preg_match( '/^[a-f0-9]{64}$/D', $assoc['plan-sha256'] ) ) {
			throw new RuntimeException( 'invalid' );
		}
		return $phase;
	}

	/**
	 * Bound the JSON selection before the kernel validates its tuple authority.
	 *
	 * @param string $json Native JSON list.
	 * @return array
	 * @throws RuntimeException On invalid CLI input.
	 */
	private function selection( string $json ): array {
		if ( strlen( $json ) > 8192 ) {
			throw new RuntimeException( 'invalid' );
		}
		try {
			$selection = json_decode( $json, true, 32, JSON_THROW_ON_ERROR );
		} catch ( JsonException $error ) {
			throw new RuntimeException( 'invalid' );
		}
		if ( ! is_array( $selection ) || ! array_is_list( $selection ) || count( $selection ) < 1 || count( $selection ) > 32 || '[' !== ltrim( $json )[0] ) {
			throw new RuntimeException( 'invalid' );
		}
		return $selection;
	}

	/**
	 * Reject malformed plan data before serialization or kernel dispatch.
	 *
	 * @param mixed $value Actual response or decoded file.
	 * @return array
	 * @throws RuntimeException On malformed private data.
	 */
	private function plan( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		$this->keys( $value, array( 'schema', 'family', 'actor_id', 'expected_home', 'rows' ) );
		if ( 1 !== $value['schema'] || $this->family() !== $value['family'] || ! is_int( $value['actor_id'] ) || $value['actor_id'] < 1 || ! is_string( $value['expected_home'] ) || '' === $value['expected_home'] || ! is_array( $value['rows'] ) || ! array_is_list( $value['rows'] ) || count( $value['rows'] ) < 1 || count( $value['rows'] ) > 32 ) {
			throw new RuntimeException( 'invalid' );
		}
		$previous = 0;
		foreach ( $value['rows'] as $row ) {
			if ( ! is_array( $row ) ) {
				throw new RuntimeException( 'invalid' );
			}
			$keys = array( 'item_id', 'course_id', 'entity_type', 'entity_id', 'before_' . $this->field(), 'after_' . $this->field(), 'before_item_hash', 'after_item_hash', 'course_hash', 'binding_hash' );
			if ( $this->aliases ) {
				$keys[] = 'versions_hash';
			}
			$this->keys( $row, $keys );
			foreach ( array( 'item_id', 'course_id', 'entity_id' ) as $key ) {
				if ( ! is_int( $row[ $key ] ) || $row[ $key ] < 1 ) {
					throw new RuntimeException( 'invalid' );
				}
			}
			if ( ( $this->aliases && $row['item_id'] <= $previous ) || ( in_array( $row['entity_type'], array( 'course', 'course_root_alias', 'source_container' ), true ) && $row['entity_id'] !== $row['course_id'] ) ) {
				throw new RuntimeException( 'invalid' );
			}
			$previous = $row['item_id'];
			if ( ! in_array( $row['entity_type'], $this->aliases ? array( 'course', 'syllabus', 'attachment', 'course_root_alias', 'source_container' ) : array( 'course', 'syllabus', 'attachment', 'course_root_alias' ), true ) || ( $this->aliases ? ( ( null !== $row['before_youtube_id'] && ! is_string( $row['before_youtube_id'] ) ) || null !== $row['after_youtube_id'] ) : ( ! is_string( $row['before_extra_data'] ) || ! is_string( $row['after_extra_data'] ) ) ) ) {
				throw new RuntimeException( 'invalid' );
			}
			foreach ( $this->aliases ? array( 'before_item_hash', 'after_item_hash', 'course_hash', 'binding_hash', 'versions_hash' ) : array( 'before_item_hash', 'after_item_hash', 'course_hash', 'binding_hash' ) as $key ) {
				if ( ! is_string( $row[ $key ] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $row[ $key ] ) ) {
					throw new RuntimeException( 'invalid' );
				}
			}
		}
		return $value;
	}

	/**
	 * Admit exactly the six finite service receipt fields.
	 *
	 * @param mixed  $value Service response.
	 * @param string $phase Operation.
	 * @param bool   $restored Inverse verification.
	 * @return array
	 * @throws RuntimeException On malformed service response.
	 */
	private function summary( mixed $value, string $phase, bool $restored ): array {
		if ( ! is_array( $value ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		$this->keys( $value, array( 'status', 'selected_count', 'changed_count', 'verified_readback', 'cache_refreshed', 'committed' ) );
		$mutating = 'verify' !== $phase;
		$statuses = 'verify' === $phase ? array( $restored ? 'already_restored' : 'already_applied' ) : ( 'restore' === $phase ? array( 'restored', 'already_restored' ) : array( 'applied', 'already_applied' ) );
		if ( ! in_array( $value['status'], $statuses, true ) || ! is_int( $value['selected_count'] ) || $value['selected_count'] < 1 || $value['selected_count'] > 32 || ! is_int( $value['changed_count'] ) || $value['changed_count'] < 0 || $value['changed_count'] > $value['selected_count'] || true !== $value['verified_readback'] || $mutating !== $value['cache_refreshed'] || $mutating !== $value['committed'] ) {
			throw new RuntimeException( 'unavailable' );
		}
		return $value;
	}

	/**
	 * Admit the kernel's fixed error code and consistent finite status data.
	 *
	 * @param WP_Error $error Actual kernel response.
	 * @param bool     $mutating Mutation dispatched.
	 * @return array
	 * @throws RuntimeException On unknown or malformed kernel response.
	 */
	private function failure( WP_Error $error, bool $mutating ): array {
		$code     = $error->get_error_code();
		$statuses = array(
			'forbidden'           => 403,
			'invalid'             => 400,
			'conflict'            => 409,
			'unavailable'         => 503,
			'commit_unknown'      => 503,
			'rollback_unverified' => 503,
			'cache_pending'       => 503,
		);
		if ( $this->aliases ) {
			$statuses['conversion_required'] = 409;
		}
		if ( ! is_string( $code ) || ! isset( $statuses[ $code ] ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		$expected  = array( 'status' => $statuses[ $code ] );
		$committed = false;
		if ( in_array( $code, array( 'commit_unknown', 'rollback_unverified' ), true ) ) {
			$expected['reconciliation_required'] = true;
			$expected['committed']               = 'unknown';
			$committed                           = 'unknown';
		} elseif ( 'cache_pending' === $code ) {
			$expected['committed'] = true;
			$committed             = true;
		}
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || ( false !== $committed && ! $mutating ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		$this->keys( $data, array_keys( $expected ) );
		foreach ( $expected as $key => $value ) {
			if ( $value !== $data[ $key ] ) {
				throw new RuntimeException( 'unavailable' );
			}
		}
		return array(
			'status'    => 'error',
			'code'      => $code,
			'committed' => $committed,
		);
	}

	/**
	 * Compare exact keys without accepting extra fields.
	 *
	 * @param array $value Input.
	 * @param array $keys Expected fields.
	 * @throws RuntimeException On extra or missing fields.
	 */
	private function keys( array $value, array $keys ): void {
		$actual = array_keys( $value );
		sort( $actual );
		sort( $keys );
		if ( $actual !== $keys ) {
			throw new RuntimeException( 'invalid' );
		}
	}

	/**
	 * Require a native positive authenticated principal.
	 *
	 * @param mixed $actor Actual WordPress principal.
	 * @return int
	 * @throws RuntimeException On malformed principal.
	 */
	private function native_actor( mixed $actor ): int {
		if ( ! is_int( $actor ) || $actor < 1 ) {
			throw new RuntimeException( 'forbidden' );
		}
		return $actor;
	}

	/**
	 * Hold only a native-verified fixed dependency method.
	 *
	 * @param mixed $provider Fixed method name.
	 * @return callable
	 * @throws RuntimeException When the actual dependency is absent.
	 */
	private function required_callable( mixed $provider ): callable {
		if ( ! is_callable( $provider ) ) {
			throw new RuntimeException( 'unavailable' );
		}
		return $provider;
	}
}

require_once __DIR__ . '/class-lms-library-owned-youtube-alias-command.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'iarf-lms library-owned-markers', 'IARF_LMS_Library_Owned_Marker_Command' );
	WP_CLI::add_command( 'iarf-lms library-owned-youtube-aliases', 'IARF_LMS_Library_Owned_YouTube_Alias_Command' );
}
