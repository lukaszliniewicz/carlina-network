<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Trusted, explicitly invoked maintenance; no boot-time migration or data writes. */
final class IARF_Profile_Maintenance_Command {
	private ?IARF_Profile_Manager_Module $module = null;

	public static function register_hooks(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'iarf profile', self::class );
		}
	}

	/** Read configuration and definition revisions without member values. */
	public function status( array $args, array $options ): void {
		$this->admit();
		$this->print_result( $this->module()->forms()->read_admin_state() );
	}

	/**
	 * Explicitly install the registration journal and approval cutoff.
	 * @synopsis [--yes]
	 */
	public function install( array $args, array $options ): void {
		$this->admit( $options, true );
		$this->print_result( IARF_Profile_Manager_Module::install() );
	}

	/**
	 * Export a valid draft to a new private file.
	 * @synopsis --configuration-revision=<revision> --native-signature=<signature> --output=<path>
	 */
	public function export( array $args, array $options ): void {
		$this->admit();
		$result = $this->checked( $this->module()->imports()->export(
			$this->required( $options, 'configuration-revision' ), $this->required( $options, 'native-signature' )
		) );
		$this->write_private( $this->required( $options, 'output' ), $result['bundle'] );
		$this->print_result( [ 'exported' => true, 'configuration_revision' => $result['configuration_revision'], 'native_signature' => $result['native_signature'] ] );
	}

	/**
	 * Prepare a reviewed, revision-pinned import file; no writes to WordPress.
	 * @subcommand import-preview
	 * @synopsis --bundle=<path> --map=<path> --configuration-revision=<revision> --native-signature=<signature> --output=<path>
	 */
	public function import_preview( array $args, array $options ): void {
		$this->admit();
		$bundle = $this->read_private( $this->required( $options, 'bundle' ) );
		$map = $this->read_private( $this->required( $options, 'map' ) );
		$result = $this->checked( $this->module()->imports()->preview_import(
			$bundle, $map, $this->required( $options, 'configuration-revision' ), $this->required( $options, 'native-signature' )
		) );
		$this->write_private( $this->required( $options, 'output' ), [ 'bundle' => $bundle, 'field_map' => $map, 'preview' => $result ] );
		$this->print_result( [ 'previewed' => true, 'impact_token' => $result['impact_token'], 'compiled_revision' => $this->compiled_revision( $result['compiled_schema'] ?? null ) ] );
	}

	/**
	 * Apply the reviewed import as a closed draft, without publishing it.
	 * @subcommand import-apply
	 * @synopsis --preview=<path> [--yes]
	 */
	public function import_apply( array $args, array $options ): void {
		$this->admit( $options, true );
		$input = $this->read_private( $this->required( $options, 'preview' ) );
		$preview = $input['preview'] ?? null;
		if ( ! is_array( $input['bundle'] ?? null ) || ! is_array( $input['field_map'] ?? null ) || ! is_array( $preview ) ) {
			WP_CLI::error( 'The reviewed import file is invalid.' );
		}
		$this->print_result( $this->module()->imports()->apply_import(
			$input['bundle'], $input['field_map'],
			$this->required( $preview, 'base_configuration_revision' ), $this->required( $preview, 'base_native_signature' ),
			$this->required( $preview, 'impact_token' )
		) );
	}

	/**
	 * Publish the current reviewed draft; preserves its open/closed setting.
	 * @synopsis --configuration-revision=<revision> --native-signature=<signature> [--yes]
	 */
	public function publish( array $args, array $options ): void {
		$this->admit( $options, true );
		$this->print_result( $this->module()->forms()->publish(
			$this->required( $options, 'configuration-revision' ), $this->required( $options, 'native-signature' ), get_current_user_id()
		) );
	}

	/**
	 * Close registration using exact current revisions.
	 * @synopsis --configuration-revision=<revision> --native-signature=<signature> [--yes]
	 */
	public function close( array $args, array $options ): void {
		$this->set_enabled( false, $options );
	}

	/**
	 * Open a valid published form using exact current revisions.
	 * @synopsis --configuration-revision=<revision> --native-signature=<signature> [--yes]
	 */
	public function open( array $args, array $options ): void {
		$this->set_enabled( true, $options );
	}

	/**
	 * Prepare a private required-value witness for an interrupted pending account.
	 * @subcommand recovery-preview
	 * @synopsis --owner-id=<id> --output=<path>
	 */
	public function recovery_preview( array $args, array $options ): void {
		$this->admit();
		$witness = $this->recovery_witness( $this->owner_id( $options ) );
		$this->write_private( $this->required( $options, 'output' ), $witness );
		$this->print_result( [ 'review_ready' => true, 'state_hash' => $witness['state_hash'] ] );
	}

	/**
	 * Clear the interruption marker after explicit administrator review.
	 * @subcommand recovery-complete
	 * @synopsis --review=<path> [--yes]
	 */
	public function recovery_complete( array $args, array $options ): void {
		$this->admit( $options, true );
		$review = $this->read_private( $this->required( $options, 'review' ) );
		if ( ! is_int( $review['owner_id'] ?? null ) || $review['owner_id'] <= 0 || ! is_string( $review['state_hash'] ?? null ) || ! preg_match( '/\A[a-f0-9]{64}\z/D', $review['state_hash'] ) ) {
			WP_CLI::error( 'The account review witness is invalid.' );
		}
		$current = $this->recovery_witness( $review['owner_id'] );
		if ( ! hash_equals( $review['state_hash'], $current['state_hash'] ) ) {
			WP_CLI::error( 'The account or profile changed after review. Prepare a fresh review.' );
		}
		update_user_meta( $review['owner_id'], 'iarf_registration_incomplete', '0', '1' );
		if ( '0' !== get_user_meta( $review['owner_id'], 'iarf_registration_incomplete', true ) ) {
			WP_CLI::error( 'The interruption marker could not be confirmed. Read the account before retrying.' );
		}
		$this->print_result( [ 'review_complete' => true, 'approval_status' => (string) get_user_meta( $review['owner_id'], 'iarf_approval_status', true ) ] );
	}

	/**
	 * A sign-up interrupted while the account was pending, or under automatic approval, which records the account as approved at once.
	 */
	private function recoverable_account( int $owner_id ): bool {
		$status                 = get_user_meta( $owner_id, 'iarf_approval_status', true );
		$approved_automatically = 'approved' === $status && 'automatic' === get_user_meta( $owner_id, 'iarf_registration_approval_mode', true );
		return ( 'pending' === $status || $approved_automatically ) && '1' === get_user_meta( $owner_id, 'iarf_registration_incomplete', true );
	}

	/** The operator separately reviews conditional answers and consent records. */
	private function recovery_witness( int $owner_id ): array {
		$owner = get_userdata( $owner_id );
		if ( ! $owner || ! is_email( $owner->user_email ) || ! $this->recoverable_account( $owner_id ) ) {
			WP_CLI::error( 'Select an interrupted account, pending or approved automatically, with a valid account email.' );
		}
		$catalogue = $this->checked( $this->module()->catalogue()->snapshot() );
		$state = $this->checked( $this->module()->forms()->read_admin_state() );
		$schema = $state['active_compilation']['schema'] ?? null;
		if ( ! is_array( $schema ) || $catalogue['configuration_revision'] !== $state['configuration_revision'] || $catalogue['native_signature'] !== $state['native_signature'] ) {
			WP_CLI::error( 'A valid published form and stable catalogue are required for recovery.' );
		}
		$adapter = new IARF_BuddyPress_Field_Adapter();
		$required = [];
		foreach ( $catalogue['fields'] as $key => $field ) {
			if ( $field['native_required'] && $adapter->is_applicable( $field, $owner_id ) ) $required[ $key ] = true;
		}
		foreach ( $schema['sections'] as $section ) {
			foreach ( $section['items'] as $item ) {
				if ( 'profile' === $item['kind'] && $item['required'] && null === $item['when'] ) $required[ $item['key'] ] = true;
			}
		}
		$values = [];
		foreach ( $required as $key => $unused ) {
			$field = $catalogue['fields'][ $key ] ?? null;
			if ( ! is_array( $field ) ) WP_CLI::error( 'A required profile field is unavailable.' );
			$values[ $key ] = $this->checked( $adapter->read_value( $field['source']['field_id'], $owner_id ) );
		}
		$this->checked( ( new IARF_Profile_Value_Validator( $adapter ) )->validate_values( $catalogue['fields'], $values, 'admin', array_keys( $required ), $values ) );
		$after = $this->checked( $this->module()->catalogue()->snapshot() );
		if ( $after['catalogue_revision'] !== $catalogue['catalogue_revision'] || $after['configuration_revision'] !== $catalogue['configuration_revision'] ) {
			WP_CLI::error( 'The profile configuration changed during review.' );
		}
		$witness = [
			'owner_id' => $owner_id, 'account_email_hash' => hash( 'sha256', $owner->user_email ),
			'configuration_revision' => $catalogue['configuration_revision'], 'catalogue_revision' => $catalogue['catalogue_revision'],
			'native_signature' => $catalogue['native_signature'], 'schema_revision' => $schema['revision'], 'required_values' => $values,
		];
		$witness['state_hash'] = hash( 'sha256', (string) wp_json_encode( $witness, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		return $witness;
	}

	private function owner_id( array $options ): int {
		$value = $this->required( $options, 'owner-id' );
		$id = preg_match( '/\A[1-9][0-9]*\z/D', $value ) ? filter_var( $value, FILTER_VALIDATE_INT ) : false;
		if ( ! is_int( $id ) || $id <= 0 ) WP_CLI::error( 'Use a positive account ID.' );
		return $id;
	}

	/**
	 * Remove the binding of each profile field whose BuddyPress field was deleted, with
	 * its policy. Only counts them unless --apply is given.
	 * @subcommand unbind-missing
	 * @synopsis [--apply] [--user=<id>]
	 */
	public function unbind_missing( array $args, array $options ): void {
		$this->admit( $options );
		$snapshot = $this->checked( $this->module()->catalogue()->snapshot() );
		$missing = array_values( array_filter(
			$snapshot['issues'] ?? [],
			static fn ( $issue ): bool => is_array( $issue ) && 'missing' === ( $issue['reason'] ?? null )
		) );
		if ( true !== ( $options['apply'] ?? false ) ) {
			WP_CLI::line( count( $missing ) . ' bound profile field(s) have no BuddyPress field.' );
			foreach ( $missing as $issue ) {
				WP_CLI::line( '- ' . $issue['field_key'] . ' (BuddyPress field ' . $issue['field_id'] . ')' );
			}
			if ( [] !== $missing ) {
				WP_CLI::line( 'Run again with --apply to remove these bindings and their policies.' );
			}
			return;
		}
		if ( [] === $missing ) {
			WP_CLI::success( 'No binding to remove.' );
			return;
		}
		$stored = $this->module()->configuration()->read();
		if ( empty( $stored['ok'] ) || ! is_string( $stored['revision'] ?? null ) || ! is_array( $stored['configuration'] ?? null )
			|| ! hash_equals( $stored['revision'], (string) ( $snapshot['configuration_revision'] ?? '' ) ) ) {
			WP_CLI::error( 'The profile configuration changed while it was read. Run the command again.' );
		}
		$written = $this->module()->configuration()->write( $stored, self::without_fields( $stored['configuration'], array_column( $missing, 'field_key' ) ) );
		if ( empty( $written['ok'] ) ) {
			WP_CLI::error( 'The profile configuration could not be saved.' );
		}
		WP_CLI::success( 'Removed ' . count( $missing ) . ' binding(s).' );
	}

	/**
	 * The configuration without the bindings and policies of the given field keys.
	 * @param string[] $field_keys
	 */
	public static function without_fields( array $configuration, array $field_keys ): array {
		foreach ( $field_keys as $field_key ) {
			unset( $configuration['bindings'][ $field_key ], $configuration['policies'][ $field_key ] );
		}
		return $configuration;
	}

	private function set_enabled( bool $enabled, array $options ): void {
		$this->admit( $options, true );
		$this->print_result( $this->module()->forms()->set_enabled(
			$enabled, $this->required( $options, 'configuration-revision' ), $this->required( $options, 'native-signature' )
		) );
	}

	private function admit( array $options = [], bool $mutation = false ): void {
		if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_options' ) ) {
			WP_CLI::error( 'Select an administrator with --user before running profile maintenance.' );
		}
		if ( $mutation && true !== ( $options['yes'] ?? false ) ) {
			WP_CLI::error( 'Use --yes to apply the explicitly reviewed operation.' );
		}
	}

	private function module(): IARF_Profile_Manager_Module {
		if ( null === $this->module ) {
			$this->module = new IARF_Profile_Manager_Module();
		}
		return $this->module;
	}

	private function required( array $options, string $key ): string {
		$value = $options[ $key ] ?? null;
		if ( ! is_string( $value ) || '' === $value ) {
			WP_CLI::error( 'Missing or invalid value: ' . $key . '.' );
		}
		return $value;
	}

	private function checked( mixed $result ): mixed {
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_code() . ': ' . $result->get_error_message() );
		}
		return $result;
	}

	private function print_result( mixed $result ): void {
		WP_CLI::line( (string) wp_json_encode( $this->checked( $result ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	private function compiled_revision( $compiled_schema ): ?string {
		if ( ! is_array( $compiled_schema ) || ! is_string( $compiled_schema['revision'] ?? null ) ) {
			return null;
		}
		return $compiled_schema['revision'];
	}

	/** Private files belong outside the WordPress and plugin trees. */
	private function private_directory( string $path ): string {
		$directory = realpath( dirname( $path ) );
		if ( false === $directory || '/' !== substr( $path, 0, 1 ) || '.' === basename( $path ) || '..' === basename( $path ) ) {
			WP_CLI::error( 'Use an absolute path in an existing private directory.' );
		}
		foreach ( [ ABSPATH, dirname( __DIR__, 2 ) ] as $root ) {
			$root = realpath( $root );
			if ( false !== $root && ( $directory === $root || str_starts_with( $directory . '/', $root . '/' ) ) ) {
				WP_CLI::error( 'Maintenance files must be outside the WordPress and plugin trees.' );
			}
		}
		if ( 0 !== ( fileperms( $directory ) & 0077 ) ) {
			WP_CLI::error( 'Maintenance files require a private directory (mode 0700).' );
		}
		return $directory . '/' . basename( $path );
	}

	private function read_private( string $path ): array {
		$resolved = $this->private_directory( $path );
		if ( is_link( $resolved ) || ! is_file( $resolved ) || 0 !== ( fileperms( $resolved ) & 0077 ) || filesize( $resolved ) > 2097152 ) {
			WP_CLI::error( 'Input must be a private regular JSON file, at most 2 MiB.' );
		}
		$raw = file_get_contents( $resolved );
		$value = is_string( $raw ) ? json_decode( $raw, true, 32 ) : null;
		if ( ! is_array( $value ) || JSON_ERROR_NONE !== json_last_error() ) {
			WP_CLI::error( 'The maintenance JSON file is invalid.' );
		}
		return $value;
	}

	private function write_private( string $path, mixed $value ): void {
		$resolved = $this->private_directory( $path );
		if ( file_exists( $resolved ) || is_link( $resolved ) ) {
			WP_CLI::error( 'Output must be a new private file; an existing recovery file will not be overwritten.' );
		}
		$json = wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) || strlen( $json ) > 2097152 ) {
			WP_CLI::error( 'The maintenance output could not be encoded.' );
		}
		$previous = umask( 0077 );
		$handle = fopen( $resolved, 'x' );
		umask( $previous );
		if ( false === $handle ) {
			WP_CLI::error( 'Output must be a new private file; an existing recovery file will not be overwritten.' );
		}
		$written = fwrite( $handle, $json . "\n" );
		$closed = fclose( $handle );
		if ( $written !== strlen( $json ) + 1 || ! $closed || 0 !== ( fileperms( $resolved ) & 0077 ) ) {
			WP_CLI::error( 'The private maintenance file could not be confirmed.' );
		}
	}
}
