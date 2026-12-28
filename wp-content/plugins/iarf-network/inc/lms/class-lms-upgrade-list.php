<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The LMS schema commands in the order an existing site runs them, and which of them are still waiting.
 *
 * Reading only: nothing is changed, so the dry run can say "nothing to do" on a site that has every step. The commands
 * still run one at a time, each with its own report, because they stop with WP_CLI::error. Course structure and
 * the learner note are not listed here: the registry runs them.
 *
 * A step waits when one of its stamps is not at the present version, when one of its gates is '1', or, where the
 * Library is active, when the Library's gate is '1' or 'yes'. The commands read a missing Library gate as pending, so
 * a site with the Library active and no gate stored waits for those two steps.
 */
final class IARF_LMS_Upgrade_List {
	const LOCALIZATION_GATE = 'iarf_lms_localization_migration_pending';
	const STATE_GATE        = 'iarf_lms_state_migration_pending';
	const LEARNING_GATE     = 'iarf_lms_learning_migration_pending';
	const AUTHORING_GATE    = 'iarf_lms_authoring_schema_migration_pending';

	/**
	 * Commands still waiting, in the order to run them.
	 *
	 * @param bool|null $library_active Whether the Library is active; null asks whether FREE_LIBRARY_VERSION is defined.
	 * @return string[]
	 */
	public static function waiting( $library_active = null ): array {
		$library_active = null === $library_active ? defined( 'FREE_LIBRARY_VERSION' ) : (bool) $library_active;
		$waiting        = [];
		foreach ( self::steps() as $step ) {
			if ( self::is_waiting( $step, $library_active ) ) {
				$waiting[] = $step['command'];
			}
		}
		return $waiting;
	}

	/**
	 * The steps in order. Reads the target versions from the command classes, so the command files must be loaded.
	 *
	 * @return array<int, array{command: string, stamps: array<string, string>, gates: string[], library: bool, ready?: callable}>
	 */
	public static function steps(): array {
		$document = 'IARF_LMS_Document_Resources_Migration_Command';
		$authoring = 'IARF_LMS_Authoring_Schema_Migration_Command';
		return [
			[ 'command' => 'iarf-lms migration', 'stamps' => [], 'gates' => [ self::LOCALIZATION_GATE ], 'library' => false ],
			[ 'command' => 'iarf-lms state-migration', 'stamps' => [], 'gates' => [ self::STATE_GATE ], 'library' => false ],
			[ 'command' => 'iarf-lms learning-migration', 'stamps' => [], 'gates' => [ self::LEARNING_GATE ], 'library' => false ],
			[
				'command' => 'iarf-lms document-resources',
				'stamps'  => [ $document::SUBTITLE_SCHEMA_OPTION => $document::SUBTITLE_SCHEMA_VERSION ],
				'gates'   => [ self::LOCALIZATION_GATE, self::STATE_GATE, self::LEARNING_GATE ],
				'library' => true,
			],
			[
				'command' => 'iarf-lms authoring-schema',
				'stamps'  => [
					$authoring::CATALOGUE_SCHEMA_OPTION => $authoring::CATALOGUE_SCHEMA_VERSION,
					$authoring::PREVIEW_SCHEMA_OPTION => $authoring::PREVIEW_SCHEMA_VERSION,
					$authoring::SESSION_COVER_SCHEMA_OPTION => $authoring::SESSION_COVER_SCHEMA_VERSION,
					$authoring::RESOURCE_READING_STARTS_SCHEMA_OPTION => $authoring::RESOURCE_READING_STARTS_SCHEMA_VERSION,
					$authoring::SUBTITLE_SCHEMA_OPTION => $authoring::SUBTITLE_SCHEMA_VERSION,
				],
				'gates'   => [ self::LOCALIZATION_GATE, self::STATE_GATE, self::LEARNING_GATE, self::AUTHORING_GATE ],
				'library' => true,
			],
			[ 'command' => 'iarf-lms translation-access', 'stamps' => [ IARF_LMS_Translation_Access_Command::VERSION_OPTION => IARF_LMS_Translation_Access_Command::VERSION ], 'gates' => [], 'library' => false ],
			[ 'command' => 'iarf-lms recording-plan', 'stamps' => [ IARF_LMS_Recording_Plan_Command::SCHEMA_OPTION => IARF_LMS_Recording_Plan_Command::SCHEMA_VERSION ], 'gates' => [], 'library' => false ],
			[ 'command' => 'iarf-lms session-layout-schema', 'stamps' => [ IARF_LMS_Session_Header_Layout_Schema::VERSION_OPTION => (string) IARF_LMS_Session_Header_Layout_Schema::VERSION ], 'gates' => [], 'library' => false ],
			[ 'command' => 'iarf-lms reminder-schema', 'stamps' => [ IARF_LMS_Hour_Before_Reminder_Schema::VERSION_OPTION => (string) IARF_LMS_Hour_Before_Reminder_Schema::VERSION ], 'gates' => [], 'library' => false ],
			[ 'command' => 'iarf-lms share-links-schema', 'stamps' => [], 'gates' => [], 'library' => false, 'ready' => [ 'IARF_LMS_Share_Link_Schema', 'ready' ] ],
			[
				'command' => 'iarf-lms pandrator-schema',
				'stamps'  => [
					IARF_LMS_Pandrator_Schema_Command::BINDINGS_OPTION => IARF_LMS_Pandrator_Schema_Command::BINDINGS_VERSION,
					IARF_LMS_Pandrator_Schema_Command::REVIEW_OPTION => IARF_LMS_Pandrator_Schema_Command::REVIEW_VERSION,
					IARF_LMS_Pandrator_Schema_Command::IMPORTS_OPTION => IARF_LMS_Pandrator_Schema_Command::IMPORTS_VERSION,
				],
				'gates'   => [],
				'library' => false,
			],
		];
	}

	/**
	 * @param array{stamps: array<string, string>, gates: string[], library: bool, ready?: callable} $step
	 */
	private static function is_waiting( array $step, bool $library_active ): bool {
		if ( isset( $step['ready'] ) && ! call_user_func( $step['ready'] ) ) {
			return true;
		}
		foreach ( $step['stamps'] as $option => $version ) {
			if ( (string) get_option( $option, '' ) !== (string) $version ) {
				return true;
			}
		}
		foreach ( $step['gates'] as $gate ) {
			if ( '1' === (string) get_option( $gate, '0' ) ) {
				return true;
			}
		}
		return $step['library'] && $library_active
			&& in_array( (string) get_option( IARF_LMS_Document_Resources_Migration_Command::LIBRARY_PENDING_OPTION, 'yes' ), [ '1', 'yes' ], true );
	}
}
