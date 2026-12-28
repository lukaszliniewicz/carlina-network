<?php

declare( strict_types = 1 );
function iarf_network_name(): string { return 'IARF Network'; }

// Google sign-in and web push use the library copies PHP loads. A copy that lacks a call, or is not the 7.x line
// Google sign-in was built for, switches the feature off and is reported to administrators, never left silent.

$root   = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network';
define( 'ABSPATH', $plugin . '/' );

require $plugin . '/vendor/autoload.php';

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	}
}

function __( string $text, string $domain = '' ): string { return $text; }
function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_html__( string $text, string $domain = '' ): string { return esc_html( $text ); }
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }

function library_fit_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Library fit test failed: {$message}\n" );
		exit( 1 );
	}
}

// Section 1 (fails on the old code): a library problem switches switched-on Google sign-in off, and keeps the reason.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once $plugin . '/inc/identity/class-google-identity-configuration.php';
$settings    = array( 'schema_version' => 1, 'enabled' => true, 'required_fields' => array(), 'apply_to_existing' => false );
$credentials = array( 'client_id' => 'client.apps.googleusercontent.com', 'client_secret' => 'secret' );
$urls        = array(
	'site'     => 'https://members.example.org/',
	'callback' => 'https://members.example.org/wp-json/iarf/v1/identity/google/callback',
	'start'    => 'https://members.example.org/wp-json/iarf/v1/identity/google/start',
);
$configuration = static fn( string $library ): IARF_Google_Identity_Configuration => new IARF_Google_Identity_Configuration(
	static fn() => $settings,
	static fn() => $credentials,
	static fn() => $urls,
	static fn() => $library
);
$reason  = 'Google sign-in needs firebase/php-jwt 7.x, and the copy loaded on this site is 6.11.1.';
$blocked = $configuration( $reason )->read();
library_fit_assert(
	is_array( $blocked ) && false === $blocked['enabled'] && true === $blocked['configured'] && $reason === $blocked['library_problem'],
	'a library problem switches switched-on Google sign-in off, and keeps the reason'
);
$fitting = $configuration( '' )->read();
library_fit_assert( is_array( $fitting ) && true === $fitting['enabled'], 'a library that fits leaves switched-on Google sign-in on' );

require_once $plugin . '/inc/class-library-fit.php';
require_once $plugin . '/inc/identity/class-google-id-token-validator.php';

/** A php-jwt copy in its own folder, with a Composer record and the calls the sign-in makes (all but $omit). */
function library_fit_copy( string $namespace, string $version, string $omit = '' ): string {
	$root = sys_get_temp_dir() . '/iarf-library-fit-' . bin2hex( random_bytes( 6 ) );
	$src  = $root . '/vendor/firebase/php-jwt/src';
	mkdir( $src, 0700, true );
	mkdir( $root . '/vendor/composer', 0700, true );
	file_put_contents(
		$root . '/vendor/composer/installed.json',
		json_encode( array( 'packages' => array( array( 'name' => 'firebase/php-jwt', 'version' => 'v' . $version, 'version_normalized' => $version . '.0' ) ) ) )
	);
	$jwt = <<<'PHP'
<?php
namespace __NS__;
class JWT {
	public static $leeway = 0;
	public static function decode( string $jwt, $keyOrKeyArray, ?\stdClass &$headers = null ): \stdClass { return new \stdClass(); }
}
PHP;
	$jwk = <<<'PHP'
<?php
namespace __NS__;
class JWK {
	public static function parseKey( array $jwk, ?string $alg = null ): ?Key { return null; }
	public static function parseKeySet( array $jwks, string $defaultAlg = '' ): array { return array(); }
}
PHP;
	$key = <<<'PHP'
<?php
namespace __NS__;
class Key {
	public function __construct( private $material, private string $algorithm ) {}
__KEY_METHOD__}
PHP;
	$method = 'getKeyMaterial' === $omit ? '' : "\tpublic function getKeyMaterial() { return \$this->material; }\n";
	file_put_contents( $src . '/JWT.php', str_replace( '__NS__', $namespace, $jwt ) );
	file_put_contents( $src . '/JWK.php', str_replace( '__NS__', $namespace, $jwk ) );
	file_put_contents( $src . '/Key.php', str_replace( array( '__NS__', '__KEY_METHOD__' ), array( $namespace, $method ), $key ) );
	foreach ( array( 'JWT', 'JWK', 'Key' ) as $class ) {
		require_once $src . '/' . $class . '.php';
	}
	return $root;
}

function library_fit_remove( string $root ): void {
	foreach ( array( '/vendor/firebase/php-jwt/src/JWT.php', '/vendor/firebase/php-jwt/src/JWK.php', '/vendor/firebase/php-jwt/src/Key.php', '/vendor/composer/installed.json' ) as $file ) {
		@unlink( $root . $file );
	}
	foreach ( array( '/vendor/firebase/php-jwt/src', '/vendor/firebase/php-jwt', '/vendor/firebase', '/vendor/composer', '/vendor', '' ) as $dir ) {
		@rmdir( $root . $dir );
	}
}

// Section 2: the vendored php-jwt fits, and copies that differ are reported with their reason.
library_fit_assert( '' === IARF_Library_Fit::php_jwt_problem(), 'the vendored php-jwt 7.x has every call the sign-in makes' );

$current = library_fit_copy( 'IarfLibraryFitCurrent', '7.2.1' );
library_fit_assert(
	'' === IARF_Library_Fit::php_jwt_check( 'IarfLibraryFitCurrent\\JWT', 'IarfLibraryFitCurrent\\JWK', 'IarfLibraryFitCurrent\\Key' ),
	'a whole 7.x copy with every call fits, from its own folder'
);

$gap = library_fit_copy( 'IarfLibraryFitGap', '7.2.1', 'getKeyMaterial' );
$gapReason = IARF_Library_Fit::php_jwt_check( 'IarfLibraryFitGap\\JWT', 'IarfLibraryFitGap\\JWK', 'IarfLibraryFitGap\\Key' );
library_fit_assert( str_contains( $gapReason, 'Key::getKeyMaterial()' ), 'a 7.x copy without a call the sign-in makes is reported by that call' );

$old = library_fit_copy( 'IarfLibraryFitOld', '6.11.1' );
$oldReason = IARF_Library_Fit::php_jwt_check( 'IarfLibraryFitOld\\JWT', 'IarfLibraryFitOld\\JWK', 'IarfLibraryFitOld\\Key' );
library_fit_assert( str_contains( $oldReason, '6.11.1' ), 'an older line is reported with the version the administrator needs to see' );

$mixedReason = IARF_Library_Fit::php_jwt_check( 'IarfLibraryFitCurrent\\JWT', 'IarfLibraryFitGap\\JWK', 'IarfLibraryFitCurrent\\Key' );
library_fit_assert( str_contains( $mixedReason, 'do not all come from the same folder' ), 'classes from two copies are reported as mixed' );

$missingReason = IARF_Library_Fit::php_jwt_check( 'IarfLibraryFitCurrent\\JWT', 'IarfLibraryFitNone\\JWK', 'IarfLibraryFitCurrent\\Key' );
library_fit_assert( str_contains( $missingReason, 'IarfLibraryFitNone\\JWK' ) && str_contains( $missingReason, 'is not loaded' ), 'a missing class is reported by name' );

library_fit_remove( $current );
library_fit_remove( $gap );
library_fit_remove( $old );

// Section 3: Site Health says what administrators need, and is critical only where a switched-on feature is blocked.
$good = IARF_Library_Fit::health_result( 'Google sign-in', true, '', 'iarf_network_google_library' );
library_fit_assert( 'good' === $good['status'] && 'iarf_network_google_library' === $good['test'], 'a fitting library is reported as good under its test name' );

$critical = IARF_Library_Fit::health_result( 'Google sign-in', true, 'PROBLEM-TEXT', 'iarf_network_google_library' );
library_fit_assert( 'critical' === $critical['status'] && str_contains( $critical['description'], 'PROBLEM-TEXT' ), 'a switched-on feature with a blocked library is critical and names the problem' );

$off = IARF_Library_Fit::health_result( 'Google sign-in', false, 'PROBLEM-TEXT', 'iarf_network_google_library' );
library_fit_assert( 'recommended' === $off['status'], 'a blocked feature that is switched off is only a recommendation' );

// Section 4: web push. The vendored copy fits; an older WebPush that takes no named client is reported by that argument.
function library_fit_push_copy( string $namespace, bool $named_clients ): string {
	$root        = sys_get_temp_dir() . '/iarf-push-fit-' . bin2hex( random_bytes( 6 ) );
	mkdir( $root, 0700, true );
	$constructor = $named_clients
		? 'public function __construct( array $auth = array(), array $defaultOptions = array(), ?Client $client = null, ?HttpFactory $requestFactory = null, ?HttpFactory $streamFactory = null ) {}'
		: 'public function __construct( array $auth = array(), array $defaultOptions = array(), ?int $timeout = null ) {}';
	$templates   = array(
		'WebPush.php'           => <<<'PHP'
<?php
namespace __NS__;
class WebPush {
	__CONSTRUCTOR__
	public function queueNotification( $subscription, $payload = null, array $options = array() ): void {}
	public function flush(): \Generator { yield from array(); }
}
PHP,
		'Subscription.php'      => <<<'PHP'
<?php
namespace __NS__;
class Subscription {
	public static function create( array $associativeArray ): static { return new static(); }
}
PHP,
		'MessageSentReport.php' => <<<'PHP'
<?php
namespace __NS__;
class MessageSentReport {
	public function isSuccess(): bool { return true; }
	public function isSubscriptionExpired(): bool { return false; }
	public function getRequest() { return null; }
}
PHP,
		'Client.php'            => "<?php\nnamespace __NS__;\nclass Client {}\n",
		'HttpFactory.php'       => "<?php\nnamespace __NS__;\nclass HttpFactory {}\n",
	);
	foreach ( $templates as $file => $template ) {
		file_put_contents( $root . '/' . $file, str_replace( array( '__NS__', '__CONSTRUCTOR__' ), array( $namespace, $constructor ), $template ) );
		require_once $root . '/' . $file;
	}
	return $root;
}

function library_fit_push_remove( string $root ): void {
	foreach ( array( 'WebPush.php', 'Subscription.php', 'MessageSentReport.php', 'Client.php', 'HttpFactory.php' ) as $file ) {
		@unlink( $root . '/' . $file );
	}
	@rmdir( $root );
}

library_fit_assert( '' === IARF_Library_Fit::push_problem(), 'the vendored web-push and Guzzle have every call the sender makes' );

$pushCurrent = library_fit_push_copy( 'IarfPushFitCurrent', true );
library_fit_assert(
	'' === IARF_Library_Fit::push_check( 'IarfPushFitCurrent\\WebPush', 'IarfPushFitCurrent\\Subscription', 'IarfPushFitCurrent\\MessageSentReport', 'IarfPushFitCurrent\\Client', 'IarfPushFitCurrent\\HttpFactory' ),
	'a web-push copy with the named clients and every call fits'
);
library_fit_push_remove( $pushCurrent );

$pushOld       = library_fit_push_copy( 'IarfPushFitOld', false );
$pushOldReason = IARF_Library_Fit::push_check( 'IarfPushFitOld\\WebPush', 'IarfPushFitOld\\Subscription', 'IarfPushFitOld\\MessageSentReport', 'IarfPushFitOld\\Client', 'IarfPushFitOld\\HttpFactory' );
library_fit_assert( str_contains( $pushOldReason, '$client' ), 'an older WebPush without the client argument is reported by that argument' );
library_fit_push_remove( $pushOld );

// Section 5: with no web-push copy loaded, the sender sends nothing, changes no device, and says why in the log.
$sender = <<<'PHP'
define( 'ABSPATH', '/' );
function __( $text, $domain = '' ) { return $text; }
function esc_html( $text ) { return $text; }
function get_user_meta( $user_id, $key = '', $single = false ) { return ''; }
function sanitize_key( $value ) { return strtolower( (string) $value ); }
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function get_option( $name, $default = false ) { return 'admin@example.test'; }
function iarf_vapid_public_key() { return 'public-key'; }
function iarf_vapid_private_key() { return 'private-key'; }
class IARF_Push_Device_Service {
	public function transport_devices( $user_id, $device_ids = array() ) { return array( array( 'id' => 7, 'endpoint' => 'https://push.example.test/7', 'keys' => array( 'p256dh' => 'a', 'auth' => 'b' ), 'contentEncoding' => 'aes128gcm' ) ); }
	public function record_delivery( ...$args ) {}
	public static function device_id( $endpoint ) { return 7; }
}
if ( is_file( __PLUGIN_FIT__ ) ) { require __PLUGIN_FIT__; }
require __PLUGIN_SUSPENSION__;
require __PLUGIN_PUSH__;
echo json_encode( iarf_web_push_deliver( 1, array( 'title' => 'x' ) ) );
PHP;
$sender  = str_replace(
	array( '__PLUGIN_FIT__', '__PLUGIN_SUSPENSION__', '__PLUGIN_PUSH__' ),
	array( var_export( $plugin . '/inc/class-library-fit.php', true ), var_export( $plugin . '/inc/security/class-account-suspension.php', true ), var_export( $plugin . '/inc/notifications/push.php', true ) ),
	$sender
);
$process = proc_open( array( PHP_BINARY, '-d', 'error_log=', '-r', $sender ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
library_fit_assert( is_resource( $process ), 'the sender can run in a separate process' );
$senderOut = stream_get_contents( $pipes[1] );
$senderErr = stream_get_contents( $pipes[2] );
fclose( $pipes[1] );
fclose( $pipes[2] );
proc_close( $process );
library_fit_assert( '{"accepted":[],"failed":[7]}' === trim( $senderOut ), 'without a fitting web-push copy the device is reported as not sent, and no device is changed' );
library_fit_assert( str_contains( $senderErr, 'iarf-network: Web Push not sent: ' ), 'the log says why nothing was sent' );

echo "Library fit test passed.\n";
