<?php
/**
 * LMS upgrade list: the schema commands an existing site still has to run, in order. A site with every stamp at its
 * present version and no gate pending has nothing waiting, and the Library is read only where it is active.
 */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

if ( ! class_exists( 'WP_CLI' ) ) {
	class WP_CLI {
		public static function add_command( ...$args ): void {}
	}
}

$GLOBALS['options'] = [];

function get_option( string $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default;
}

function update_option( string $name, $value, $autoload = null ): bool {
	$GLOBALS['options'][ $name ] = $value;
	return true;
}

$lms = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/';
foreach (
	[
		'class-lms-document-resources-migration-command.php',
		'class-lms-authoring-schema-migration-command.php',
		'class-lms-translation-access-command.php',
		'class-lms-recording-plan-command.php',
		'class-lms-pandrator-schema-command.php',
		'services/class-session-header-layout-schema.php',
		'services/class-hour-before-reminder-schema.php',
		'services/class-share-link-schema.php',
		'class-lms-upgrade-list.php',
	] as $file
) {
	require_once $lms . $file;
}

$checks = 0;
$check  = static function ( bool $ok, string $message ) use ( &$checks ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "LMS upgrade list test failed: {$message}\n" );
		exit( 1 );
	}
	++$checks;
};

$steps    = IARF_LMS_Upgrade_List::steps();
$commands = array_column( $steps, 'command' );
$check(
	$commands === [
		'iarf-lms migration',
		'iarf-lms state-migration',
		'iarf-lms learning-migration',
		'iarf-lms document-resources',
		'iarf-lms authoring-schema',
		'iarf-lms translation-access',
		'iarf-lms recording-plan',
		'iarf-lms session-layout-schema',
		'iarf-lms reminder-schema',
		'iarf-lms share-links-schema',
		'iarf-lms pandrator-schema',
	],
	'the list holds the eleven schema commands in the order they run'
);

// A site that has every step: each stamp at its present version, each gate '0', and the Library's gate answered.
$current = static function () use ( $steps ): void {
	$GLOBALS['options'] = [];
	foreach ( $steps as $step ) {
		foreach ( $step['stamps'] as $option => $version ) {
			$GLOBALS['options'][ $option ] = (string) $version;
		}
		foreach ( $step['gates'] as $gate ) {
			$GLOBALS['options'][ $gate ] = '0';
		}
	}
	$GLOBALS['options'][ IARF_LMS_Share_Link_Schema::OPTION ]                                       = IARF_LMS_Share_Link_Schema::VERSION;
	$GLOBALS['options'][ IARF_LMS_Document_Resources_Migration_Command::LIBRARY_PENDING_OPTION ] = '0';
};

$current();
$check( [] === IARF_LMS_Upgrade_List::waiting( true ), 'a site with every step done has nothing waiting while the Library is active' );
$check( [] === IARF_LMS_Upgrade_List::waiting( false ), 'a site with every step done has nothing waiting without the Library' );

$current();
$GLOBALS['options']['iarf_lms_state_migration_pending'] = '1';
$GLOBALS['options'][ IARF_LMS_Translation_Access_Command::VERSION_OPTION ] = '1.14.5';
$check(
	[ 'iarf-lms state-migration', 'iarf-lms document-resources', 'iarf-lms authoring-schema', 'iarf-lms translation-access' ]
		=== IARF_LMS_Upgrade_List::waiting( false ),
	'a pending state gate and a stale translation stamp list those commands in order, and the steps held by the gate follow it'
);

$current();
unset( $GLOBALS['options'][ IARF_LMS_Document_Resources_Migration_Command::LIBRARY_PENDING_OPTION ] );
$check( [] === IARF_LMS_Upgrade_List::waiting( false ), 'without the Library active its gate is not asked, so a missing marker is not a waiting step' );
$check(
	[ 'iarf-lms document-resources', 'iarf-lms authoring-schema' ] === IARF_LMS_Upgrade_List::waiting( true ),
	'with the Library active a missing marker is pending (the commands read it as yes), and both steps that need it wait'
);

$current();
$GLOBALS['options'][ IARF_LMS_Document_Resources_Migration_Command::LIBRARY_PENDING_OPTION ] = '1';
$check(
	[ 'iarf-lms document-resources', 'iarf-lms authoring-schema' ] === IARF_LMS_Upgrade_List::waiting( true ),
	'a Library marker of 1 holds the two steps that need it while the Library is active'
);

$current();
unset( $GLOBALS['options'][ IARF_LMS_Share_Link_Schema::OPTION ] );
$check( [ 'iarf-lms share-links-schema' ] === IARF_LMS_Upgrade_List::waiting( false ), 'share links that are not ready are listed' );

$current();
$GLOBALS['options']['iarf_lms_localization_migration_pending'] = '1';
$GLOBALS['options']['iarf_lms_learning_migration_pending']     = '1';
$check(
	[ 'iarf-lms migration', 'iarf-lms learning-migration', 'iarf-lms document-resources', 'iarf-lms authoring-schema' ]
		=== IARF_LMS_Upgrade_List::waiting( false ),
	'pending localisation and learning gates list their migrations first and the steps they hold after them'
);

echo "LMS upgrade list test passed ({$checks} checks).\n";
