<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Switching the plugin off stops its recurring jobs and removes its rewrite rules. Its data, its settings, its single
 * jobs and the jobs of other code stay where they are. Switching it on again runs iarf_network_activate(), which asks
 * every recurring job again and registers the rules.
 */
function iarf_network_deactivate(): void {
	iarf_network_unschedule_recurring_jobs( iarf_network_plugin_hook_names() );
	iarf_network_remove_plugin_rewrite_rules();
}

/**
 * Cancels the recurring WP-Cron events and recurring pending Action Scheduler actions of the hooks given. Single jobs
 * stay, although a single job that comes due while the plugin is off runs with no callback, so WP-Cron drops it and
 * Action Scheduler fails it and keeps it in the failed list.
 */
function iarf_network_unschedule_recurring_jobs( array $hooks ): void {
	foreach ( $hooks as $hook ) {
		iarf_network_unschedule_recurring_cron_events( $hook );
		iarf_network_unschedule_recurring_actions( $hook );
	}
}

/**
 * Removes the recurring WP-Cron events of one hook. An event with schedule false is a single event, and it stays. The
 * cron array also holds a version number under its own key, which has no hook entries, so the loops skip it.
 */
function iarf_network_unschedule_recurring_cron_events( string $hook ): void {
	foreach ( _get_cron_array() as $timestamp => $hooks ) {
		foreach ( $hooks[ $hook ] ?? array() as $event ) {
			if ( false !== $event['schedule'] ) {
				wp_unschedule_event( $timestamp, $hook, $event['args'] );
			}
		}
	}
}

/**
 * Cancels the recurring pending Action Scheduler actions of one hook. The IDs are read page by page in ID order, so no
 * page shifts under the reader, and the cancellations come after the last page.
 */
function iarf_network_unschedule_recurring_actions( string $hook ): void {
	if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler' ) ) {
		return;
	}
	$recurring = array();
	for ( $offset = 0; ; $offset += 100 ) {
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'status'   => 'pending',
				'orderby'  => 'action_id',
				'order'    => 'ASC',
				'per_page' => 100,
				'offset'   => $offset,
			),
			'ids'
		);
		foreach ( $ids as $id ) {
			if ( ActionScheduler::store()->fetch_action( (int) $id )->get_schedule()->is_recurring() ) {
				$recurring[] = (int) $id;
			}
		}
		if ( count( $ids ) < 100 ) {
			break;
		}
	}
	foreach ( $recurring as $id ) {
		ActionScheduler::store()->cancel_action( $id );
	}
}

/**
 * The hooks this plugin alone listens to: at least one callback from the plugin's own code, and none from other code.
 * Callbacks in the bundled libraries under vendor/ are left out of the count, so Action Scheduler's queue runner, which
 * serves every plugin on the site, is not taken for one of this plugin's hooks.
 */
function iarf_network_plugin_hook_names(): array {
	$names = array();
	foreach ( (array) ( $GLOBALS['wp_filter'] ?? array() ) as $name => $hook ) {
		$ours   = false;
		$others = false;
		foreach ( (array) ( is_object( $hook ) ? ( $hook->callbacks ?? array() ) : array() ) as $callbacks ) {
			foreach ( (array) $callbacks as $callback ) {
				$origin = iarf_network_callback_origin( $callback['function'] ?? null );
				$ours   = $ours || 'plugin' === $origin;
				$others = $others || 'other' === $origin;
			}
		}
		if ( $ours && ! $others ) {
			$names[] = (string) $name;
		}
	}
	return $names;
}

/** Where a registered callback's code lives: this plugin, its bundled libraries under vendor/, or anywhere else. */
function iarf_network_callback_origin( $function ): string {
	$file = iarf_network_callback_file( $function );
	if ( null === $file ) {
		return 'other';
	}
	$file   = wp_normalize_path( $file );
	$vendor = iarf_network_real_folder( dirname( __DIR__ ) . '/vendor' );
	if ( '' !== $vendor && str_starts_with( $file, $vendor ) ) {
		return 'vendor';
	}
	$plugin = iarf_network_real_folder( dirname( __DIR__ ) );
	return '' !== $plugin && str_starts_with( $file, $plugin ) ? 'plugin' : 'other';
}

/** The file a registered callback is defined in, or null for a callback that cannot be read, such as a core function name. */
function iarf_network_callback_file( $function ): ?string {
	try {
		if ( is_array( $function ) && 2 === count( $function ) ) {
			$reflection = new ReflectionMethod( is_object( $function[0] ) ? $function[0] : (string) $function[0], (string) $function[1] );
		} elseif ( is_string( $function ) && str_contains( $function, '::' ) ) {
			$reflection = new ReflectionMethod( $function );
		} elseif ( $function instanceof Closure || is_string( $function ) ) {
			$reflection = new ReflectionFunction( $function );
		} else {
			return null;
		}
	} catch ( ReflectionException $error ) {
		return null;
	}
	$file = $reflection->getFileName();
	return is_string( $file ) ? $file : null;
}

/** A folder's real path with forward slashes and a trailing slash, or '' when the folder does not exist. */
function iarf_network_real_folder( string $path ): string {
	$real = realpath( $path );
	return false === $real ? '' : trailingslashit( wp_normalize_path( $real ) );
}

/** Removes this plugin's rules from the rules WordPress is about to write, then writes them. Other rules stay. */
function iarf_network_remove_plugin_rewrite_rules(): void {
	global $wp_rewrite;
	if ( ! is_object( $wp_rewrite ) ) {
		return;
	}
	foreach ( array( 'extra_rules_top', 'extra_rules' ) as $property ) {
		if ( isset( $wp_rewrite->$property ) && is_array( $wp_rewrite->$property ) ) {
			$wp_rewrite->$property = array_filter(
				$wp_rewrite->$property,
				static fn( $target ): bool => ! iarf_network_rewrite_target_is_plugin( (string) $target )
			);
		}
	}
	flush_rewrite_rules( false );
}

/** The rules that carry one of this plugin's query variables, including the calendar's event and roster routes. */
function iarf_network_rewrite_target_is_plugin( string $target ): bool {
	return 1 === preg_match( '/[?&](iarf_network_app|iarf_network_content_language|iarf_network_course_slug|iarf_pwa_sw|iarf_pwa_manifest|iarf_cal_event|iarf_cal_roster_token)=/', $target );
}
