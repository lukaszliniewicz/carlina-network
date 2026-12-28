<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Private byte staging for one kind of upload: a course cover or a page figure.
 *
 * The state record, the lock, the staged file, the reuse index and the sweep work the same way for
 * both kinds. Only the names differ, and the names are kept exactly: the option keys, the staging
 * directory prefix, the cron hook and the state fields an idempotency key is scoped by. Uploads in
 * flight therefore keep their records and their reuse index. The services keep the parts that are
 * theirs: authorisation, validation, the ticket and the import.
 */
final class IARF_LMS_Staged_Upload {
	/** @var string 'cover' or 'figure'. */
	private $kind;

	/** @var string Private staging directory. */
	private $stage_dir;

	public function __construct( $kind, $stage_dir ) {
		$this->kind      = (string) $kind;
		$this->stage_dir = (string) $stage_dir;
	}

	/**
	 * Default staging directory: one per WordPress install, blog and effective user, outside the web root.
	 *
	 * @param string $kind 'cover' or 'figure'.
	 * @return string
	 */
	public static function default_stage_dir( $kind ) {
		$wordpress_root = realpath( ABSPATH );
		if ( false === $wordpress_root ) $wordpress_root = ABSPATH;
		$blog_id       = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$effective_uid = function_exists( 'posix_geteuid' ) ? (int) posix_geteuid() : 0;
		$identity      = hash( 'sha256', $wordpress_root . "\0" . $blog_id . "\0" . $effective_uid );
		return rtrim( sys_get_temp_dir(), '/\\' ) . '/iarf-lms-' . $kind . '-staging-' . $identity;
	}

	/** Name of the cron hook that sweeps this kind's uploads. */
	public function hook() {
		return 'iarf_lms_' . $this->kind . '_upload_cleanup';
	}

	public function valid_id( $id ) {
		return is_string( $id ) && (bool) preg_match( '/\A[a-f0-9]{64}\z/D', $id );
	}

	public function path( $id ) {
		return rtrim( $this->stage_dir, '/\\' ) . '/' . $id . '.bin';
	}

	public function state_key( $id ) {
		return 'iarf_lms_' . $this->kind . '_upload_' . $id;
	}

	/**
	 * Option key of the reuse index for an idempotency key.
	 *
	 * @param array  $scope Values that scope the key, in order (actor first).
	 * @param string $key   Caller's idempotency key.
	 * @return string
	 */
	public function index_key( array $scope, $key ) {
		return 'iarf_lms_' . $this->kind . '_upload_idem_' . hash( 'sha256', implode( ':', array_merge( $scope, array( $key ) ) ) );
	}

	private function lock_key( $id ) {
		return 'iarf_lms_' . $this->kind . '_upload_lock_' . $id;
	}

	/**
	 * Take the upload's lock. An old lock may be an import in flight, so it is never stolen.
	 *
	 * @param string $id Upload id.
	 * @return string|WP_Error Owner token, or the busy error.
	 */
	public function lock( $id ) {
		$owner = bin2hex( random_bytes( 24 ) );
		if ( add_option( $this->lock_key( $id ), array( 'owner' => $owner, 'created_at' => time() ), '', 'no' ) ) return $owner;
		return new WP_Error(
			$this->kind . '_upload_busy',
			'Upload operation is in progress or needs reconciliation.',
			array( 'status' => 503, 'reconciliation_required' => true )
		);
	}

	public function unlock( $id, $owner ) {
		$current = get_option( $this->lock_key( $id ), null );
		if ( is_array( $current ) && hash_equals( (string) ( $current['owner'] ?? '' ), $owner ) ) delete_option( $this->lock_key( $id ) );
	}

	public function save( $id, $state ) {
		$state['updated_at'] = microtime( true );
		return update_option( $this->state_key( $id ), $state, false );
	}

	public function schedule( $id, $at ) {
		return function_exists( 'wp_schedule_single_event' ) && true === wp_schedule_single_event( $at, $this->hook(), array( $id ) );
	}

	/**
	 * Write the bytes to the staged file of an upload, atomically.
	 *
	 * @param string $id    Upload id.
	 * @param string $bytes Bytes that were checked.
	 * @return string|null Null when staged; otherwise 'unavailable' (the directory or temporary file could not be
	 *                     made private) or 'not_staged' (the bytes did not land).
	 */
	public function stage( $id, $bytes ) {
		if ( ! $this->prepare_directory() ) return 'unavailable';
		$path      = $this->path( $id );
		$temporary = $path . '.' . bin2hex( random_bytes( 12 ) ) . '.tmp';
		$handle    = @fopen( $temporary, 'x+b' );
		if ( false === $handle ) return 'unavailable';
		@chmod( $temporary, 0600 );
		if ( ( fileperms( $temporary ) & 0777 ) !== 0600 ) {
			fclose( $handle ); @unlink( $temporary );
			return 'unavailable';
		}
		$written = 0;
		while ( $written < strlen( $bytes ) ) {
			$chunk = fwrite( $handle, substr( $bytes, $written ) );
			if ( false === $chunk || 0 === $chunk ) break;
			$written += $chunk;
		}
		fflush( $handle );
		fclose( $handle );
		if ( $written !== strlen( $bytes ) || ! @link( $temporary, $path ) ) {
			@unlink( $temporary );
			return 'not_staged';
		}
		@unlink( $temporary );
		return null;
	}

	/** The staging directory exists, is a real private directory of this user, and is outside the web root. */
	private function prepare_directory() {
		if ( ! is_dir( $this->stage_dir ) && ! @mkdir( $this->stage_dir, 0700, true ) ) return false;
		@chmod( $this->stage_dir, 0700 );
		$real_stage   = realpath( $this->stage_dir );
		$real_webroot = realpath( ABSPATH );
		$inside_root  = false !== $real_webroot && ( $real_stage === $real_webroot || 0 === strpos( $real_stage, rtrim( $real_webroot, '/' ) . '/' ) );
		$foreign      = function_exists( 'posix_geteuid' ) && fileowner( $this->stage_dir ) !== posix_geteuid();
		return is_dir( $this->stage_dir ) && ! is_link( $this->stage_dir ) && false !== $real_stage
			&& ! $inside_root && ! $foreign && ( fileperms( $this->stage_dir ) & 0777 ) === 0700;
	}

	/**
	 * Sweep an upload: its staged file, its reuse index and its state record. An import in flight is
	 * never swept. A reconciliation ticket or a receipt is swept once its deadline has passed; the
	 * attachment and its reference stay, only the ticket and its staged bytes go.
	 *
	 * @param string   $upload_id   Upload id.
	 * @param string[] $scope_fields State fields that scope the reuse index, in the order the key is built.
	 * @return bool|WP_Error True when swept, false when nothing was swept, or the busy error.
	 */
	public function sweep( $upload_id, array $scope_fields ) {
		if ( ! $this->valid_id( $upload_id ) ) return false;
		$owner = $this->lock( $upload_id );
		if ( is_wp_error( $owner ) ) return $owner;
		try {
			$state = get_option( $this->state_key( $upload_id ), null );
			if ( ! is_array( $state ) ) return false;
			if ( 'importing' === $state['phase'] ) return false;
			$deadline = 'completed' === $state['phase'] ? (int) ( $state['receipt_expires_at'] ?? PHP_INT_MAX ) : (int) $state['expires_at'];
			if ( $deadline > time() ) {
				$this->schedule( $upload_id, $deadline + 60 );
				return false;
			}
			$path = $this->path( $upload_id );
			if ( is_file( $path ) && ! is_link( $path ) ) @unlink( $path );
			$scope = array();
			foreach ( $scope_fields as $field ) $scope[] = $state[ $field ];
			$index_key = $this->index_key( $scope, $state['params']['idempotency_key'] );
			$index     = get_option( $index_key, null );
			if ( is_array( $index ) && ( $index['upload_id'] ?? '' ) === $upload_id ) delete_option( $index_key );
			delete_option( $this->state_key( $upload_id ) );
			return true;
		} finally {
			$this->unlock( $upload_id, $owner );
		}
	}
}
