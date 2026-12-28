<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The write gate of the LMS localisation migration.
 *
 * LMS writes wait until the migration has cleared its pending flag and the schema has reached
 * the version the authoring writers need. The controllers ask here, so the rule lives in one place.
 */
final class IARF_LMS_Migration_Gate {

	const MIN_SCHEMA_VERSION = '1.11.1';

	/**
	 * The refusal names no command. The migration commands that once cleared this gate no longer
	 * apply to the schemas that run now, so naming one would send an administrator to a dead end.
	 */
	const MESSAGE = 'LMS writes are paused until the required migration completes.';

	public static function writes_enabled(): bool {
		// Isolated contract tests and CLI tools load only the service layer; WordPress always defines get_option().
		if ( ! function_exists( 'get_option' ) ) return true;
		return get_option( 'iarf_lms_localization_migration_pending', '1' ) !== '1'
			&& version_compare( get_option( 'iarf_lms_db_version', '0' ), self::MIN_SCHEMA_VERSION, '>=' );
	}
}
