<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Checks the copies of third-party libraries that PHP loads on this site before a feature uses them.
 *
 * Another plugin may ship an older copy of the same package without a namespace prefix, and PHP loads whichever copy its
 * autoloader finds first. A feature whose library does not fit is switched off, and administrators are told why: on
 * Tools > Site Health and in an admin notice. Nothing fails silently.
 */
final class IARF_Library_Fit {
	/** Why Google sign-in cannot use the php-jwt copy PHP loads, or '' when it can. */
	public static function php_jwt_problem(): string {
		return self::php_jwt_check( 'Firebase\\JWT\\JWT', 'Firebase\\JWT\\JWK', 'Firebase\\JWT\\Key' );
	}

	/**
	 * The php-jwt check, with the class names given so that a test can pass other copies. The three classes must come from
	 * one folder, that copy's Composer record must say 7.x, and the copy must have each call the validator makes.
	 */
	public static function php_jwt_check( string $jwt, string $jwk, string $key ): string {
		$classes = array( $jwt, $jwk, $key );
		foreach ( $classes as $class ) {
			if ( ! class_exists( $class ) ) {
				/* translators: %s: a class of the firebase/php-jwt package, such as Firebase\JWT\JWK. */
				return sprintf( __( 'Google sign-in needs firebase/php-jwt, and its class %s is not loaded on this site.', 'iarf-network' ), $class );
			}
		}

		$folders = array_map( array( self::class, 'class_folder' ), $classes );
		if ( in_array( null, $folders, true ) || 1 !== count( array_unique( $folders ) ) ) {
			return __( 'Google sign-in needs one copy of firebase/php-jwt, and its classes do not all come from the same folder on this site.', 'iarf-network' );
		}

		$version = IARF_Google_ID_Token_Validator::installed_php_jwt_version( dirname( (string) $folders[0], 3 ) . '/composer/installed.json' );
		if ( null === $version ) {
			return __( 'Google sign-in needs firebase/php-jwt 7.x, and the copy loaded on this site has no readable version record.', 'iarf-network' );
		}
		if ( version_compare( $version, '7.0.0', '<' ) || version_compare( $version, '8.0.0', '>=' ) ) {
			/* translators: %s: the firebase/php-jwt version loaded on this site, such as 6.11.1. */
			return sprintf( __( 'Google sign-in needs firebase/php-jwt 7.x, and the copy loaded on this site is %s.', 'iarf-network' ), implode( '.', array_slice( explode( '.', $version ), 0, 3 ) ) );
		}

		$missing = self::missing_php_jwt_call( $jwt, $jwk, $key );
		if ( '' !== $missing ) {
			/* translators: %s: a call of the firebase/php-jwt package, such as JWT::decode(). */
			return sprintf( __( 'Google sign-in needs firebase/php-jwt 7.x, and the copy loaded on this site has no %s, which the sign-in calls.', 'iarf-network' ), $missing );
		}

		return '';
	}

	/** The first call of the validator that the loaded php-jwt copy does not have, or ''. */
	private static function missing_php_jwt_call( string $jwt, string $jwk, string $key ): string {
		$calls = array(
			'JWT::decode()'         => static fn(): bool => self::static_method( $jwt, 'decode', 2 ),
			'JWT::$leeway'          => static fn(): bool => self::static_property( $jwt, 'leeway' ),
			'JWK::parseKey()'       => static fn(): bool => self::static_method( $jwk, 'parseKey', 2 ),
			'JWK::parseKeySet()'    => static fn(): bool => self::static_method( $jwk, 'parseKeySet', 2 ),
			'Key::getKeyMaterial()' => static fn(): bool => self::instance_method( $key, 'getKeyMaterial' ),
		);
		foreach ( $calls as $name => $present ) {
			if ( ! $present() ) {
				return $name;
			}
		}
		return '';
	}

	/** The folder a loaded class's file is in, or null when PHP does not know where it is. */
	private static function class_folder( string $class ): ?string {
		$file = ( new ReflectionClass( $class ) )->getFileName();
		$real = is_string( $file ) ? realpath( $file ) : false;
		return false === $real ? null : dirname( $real );
	}

	private static function static_method( string $class, string $method, int $parameters ): bool {
		try {
			$reflection = new ReflectionMethod( $class, $method );
		} catch ( ReflectionException $error ) {
			return false;
		}
		return $reflection->isPublic() && $reflection->isStatic() && $reflection->getNumberOfParameters() >= $parameters;
	}

	private static function instance_method( string $class, string $method ): bool {
		try {
			$reflection = new ReflectionMethod( $class, $method );
		} catch ( ReflectionException $error ) {
			return false;
		}
		return $reflection->isPublic() && ! $reflection->isStatic();
	}

	private static function static_property( string $class, string $property ): bool {
		try {
			$reflection = new ReflectionProperty( $class, $property );
		} catch ( ReflectionException $error ) {
			return false;
		}
		return $reflection->isPublic() && $reflection->isStatic();
	}

	/** Why web push cannot use the web-push and Guzzle copies PHP loads, or '' when it can. */
	public static function push_problem(): string {
		return self::push_check( 'Minishlink\\WebPush\\WebPush', 'Minishlink\\WebPush\\Subscription', 'Minishlink\\WebPush\\MessageSentReport', 'GuzzleHttp\\Client', 'GuzzleHttp\\Psr7\\HttpFactory' );
	}

	/**
	 * The web-push check, with the class names given so that a test can pass other copies. It checks the calls the sender
	 * makes: WebPush takes its clients by name, queues and flushes notifications, and each report says whether a device
	 * accepted it.
	 */
	public static function push_check( string $web_push, string $subscription, string $report, string $client, string $http_factory ): string {
		foreach ( array( $web_push, $subscription, $report, $client, $http_factory ) as $class ) {
			if ( ! class_exists( $class ) ) {
				/* translators: %s: a class of the web-push or Guzzle packages, such as Minishlink\WebPush\WebPush. */
				return sprintf( __( 'Web push needs minishlink/web-push and Guzzle, and its class %s is not loaded on this site.', 'iarf-network' ), $class );
			}
		}

		$parameters = self::constructor_parameters( $web_push );
		foreach ( array( 'auth', 'client', 'requestFactory', 'streamFactory' ) as $name ) {
			if ( ! in_array( $name, $parameters, true ) ) {
				/* translators: %s: an argument of the WebPush constructor, such as $client. */
				return sprintf( __( 'Web push needs minishlink/web-push, and the copy loaded on this site has no %s argument in WebPush::__construct().', 'iarf-network' ), '$' . $name );
			}
		}

		$calls = array(
			'WebPush::queueNotification()'               => static fn(): bool => self::instance_method( $web_push, 'queueNotification' ),
			'WebPush::flush()'                           => static fn(): bool => self::instance_method( $web_push, 'flush' ),
			'Subscription::create()'                     => static fn(): bool => self::static_method( $subscription, 'create', 1 ),
			'MessageSentReport::isSuccess()'             => static fn(): bool => self::instance_method( $report, 'isSuccess' ),
			'MessageSentReport::isSubscriptionExpired()' => static fn(): bool => self::instance_method( $report, 'isSubscriptionExpired' ),
			'MessageSentReport::getRequest()'            => static fn(): bool => self::instance_method( $report, 'getRequest' ),
		);
		foreach ( $calls as $name => $present ) {
			if ( ! $present() ) {
				/* translators: %s: a call of the web-push package, such as WebPush::flush(). */
				return sprintf( __( 'Web push needs minishlink/web-push, and the copy loaded on this site has no %s, which the sender calls.', 'iarf-network' ), $name );
			}
		}

		return '';
	}

	/** @return string[] The parameter names of a class's constructor, or none when it declares none. */
	private static function constructor_parameters( string $class ): array {
		try {
			$reflection = new ReflectionMethod( $class, '__construct' );
		} catch ( ReflectionException $error ) {
			return array();
		}
		return array_map( static fn( ReflectionParameter $parameter ): string => $parameter->getName(), $reflection->getParameters() );
	}

	/** Push is in use when the site has its VAPID keys; the sender sends nothing without them. */
	private static function push_in_use(): bool {
		return function_exists( 'iarf_vapid_public_key' ) && function_exists( 'iarf_vapid_private_key' )
			&& '' !== iarf_vapid_public_key() && '' !== iarf_vapid_private_key();
	}

	public static function push_site_health(): array {
		return self::health_result(
			/* translators: the feature that sends notifications to members' browsers and phones. */
			__( 'Web push notifications', 'iarf-network' ),
			self::push_in_use(),
			self::push_problem(),
			'iarf_network_push_library'
		);
	}

	/**
	 * The Site Health answer for one feature. $in_use says whether an administrator has switched the feature on; a problem
	 * only blocks anything when it is on.
	 *
	 * @return array<string,mixed>
	 */
	public static function health_result( string $feature, bool $in_use, string $problem, string $test ): array {
		if ( '' === $problem ) {
			return array(
				/* translators: %s: a feature of the Network, such as Google sign-in. */
				'label'       => sprintf( __( '%s can use the library loaded on this site', 'iarf-network' ), $feature ),
				'status'      => 'good',
				'badge'       => array( 'label' => iarf_network_name(), 'color' => 'blue' ),
				'description' => '<p>' . sprintf( /* translators: %s: name of the Network. */ esc_html__( 'The library loaded on this site has every call %s makes to it.', 'iarf-network' ), esc_html( iarf_network_name() ) ) . '</p>',
				'actions'     => '',
				'test'        => $test,
			);
		}

		$advice = __( 'Another plugin may load an older copy of this library. Remove that copy, or ask that plugin to prefix its own libraries.', 'iarf-network' );
		if ( ! $in_use ) {
			return array(
				/* translators: %s: a feature of the Network, such as Google sign-in. */
				'label'       => sprintf( __( '%s is off, and the library loaded on this site would not support it', 'iarf-network' ), $feature ),
				'status'      => 'recommended',
				'badge'       => array( 'label' => iarf_network_name(), 'color' => 'orange' ),
				'description' => '<p>' . esc_html( $problem . ' ' . $advice ) . '</p>',
				'actions'     => '',
				'test'        => $test,
			);
		}

		return array(
			/* translators: %s: a feature of the Network, such as Google sign-in. */
			'label'       => sprintf( __( '%s cannot run with the library loaded on this site', 'iarf-network' ), $feature ),
			'status'      => 'critical',
			'badge'       => array( 'label' => iarf_network_name(), 'color' => 'red' ),
			'description' => '<p>' . esc_html( $problem . ' ' . $advice ) . '</p>',
			'actions'     => '',
			'test'        => $test,
		);
	}

	public static function register_hooks(): void {
		add_filter( 'site_status_tests', array( self::class, 'add_site_health_tests' ) );
		add_action( 'admin_notices', array( self::class, 'render_admin_notice' ) );
	}

	public static function add_site_health_tests( array $tests ): array {
		$tests['direct']['iarf_network_google_library'] = array(
			'label' => /* translators: %s: name of the Network. */ sprintf( __( '%s Google sign-in library', 'iarf-network' ), iarf_network_name() ),
			'test'  => array( self::class, 'google_site_health' ),
		);
		$tests['direct']['iarf_network_push_library'] = array(
			'label' => /* translators: %s: name of the Network. */ sprintf( __( '%s web push library', 'iarf-network' ), iarf_network_name() ),
			'test'  => array( self::class, 'push_site_health' ),
		);
		return $tests;
	}

	public static function google_site_health(): array {
		return self::health_result(
			/* translators: the feature that signs members in with their Google account. */
			__( 'Google sign-in', 'iarf-network' ),
			self::google_in_use(),
			self::php_jwt_problem(),
			'iarf_network_google_library'
		);
	}

	/** Shown to administrators on every admin screen while a switched-on feature is blocked by its library. */
	public static function render_admin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$problems = array();
		if ( self::google_in_use() && '' !== self::php_jwt_problem() ) {
			$problems[] = self::php_jwt_problem();
		}
		if ( self::push_in_use() && '' !== self::push_problem() ) {
			$problems[] = self::push_problem();
		}
		if ( array() === $problems ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html(
			/* translators: %s: one or more sentences naming the library problem on this site. */
			sprintf( /* translators: 1: name of the Network, 2: the detail that follows. */ __( 'A feature of %1$s that is switched on cannot run with the library loaded on this site. %2$s Check Tools > Site Health for details.', 'iarf-network' ), iarf_network_name(), implode( ' ', $problems ) )
		) . '</p></div>';
	}

	private static function google_in_use(): bool {
		$settings = get_option( IARF_Google_Identity_Configuration::OPTION, array() );
		if ( is_string( $settings ) ) {
			$settings = json_decode( $settings, true );
		}
		return is_array( $settings ) && ! empty( $settings['enabled'] );
	}
}
