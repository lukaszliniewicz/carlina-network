<?php
/**
 * Versioned actor-scoped preferences for the personal calendar workspace.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Personal_Calendar_Preferences_Service {
    const META_KEY = 'iarf_network_personal_calendar_preferences';
    const SCHEMA_VERSION = 1;
    const MAX_VIEWS = 12;

    public function get_preferences( $user_id ) {
        $user_id = absint( $user_id );
        $raw = $user_id > 0 ? get_user_meta( $user_id, self::META_KEY, true ) : array();
        return $this->normalize_preferences( $raw );
    }

    public function update_preferences( $user_id, array $params ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) {
            return new WP_Error( 'calendar_auth_required', 'Sign in to update calendar preferences.', array( 'status' => 401 ) );
        }

        $current = $this->get_preferences( $user_id );
        $expected_revision = isset( $params['expected_revision'] ) ? absint( $params['expected_revision'] ) : null;
        if ( null === $expected_revision || $expected_revision !== (int) $current['revision'] ) {
            return new WP_Error(
                'calendar_preferences_conflict',
                'Calendar preferences changed in another session. Refresh and try again.',
                array(
                    'status' => 409,
                    'current' => $current,
                )
            );
        }

        $next = $current;
        if ( array_key_exists( 'timezone', $params ) ) {
            $raw_timezone = sanitize_text_field( (string) $params['timezone'] );
            $timezone = '' !== $raw_timezone ? iarf_canonical_iana_timezone( $raw_timezone ) : '';
            if ( '' !== $raw_timezone && '' === $timezone ) {
                return new WP_Error(
                    'calendar_timezone_invalid',
                    'Choose a valid IANA time zone.',
                    array( 'status' => 422 )
                );
            }
            $next['timezone'] = $timezone;
        }
        if ( array_key_exists( 'conflict_warnings', $params ) ) {
            $next['conflict_warnings'] = (bool) rest_sanitize_boolean( $params['conflict_warnings'] );
        }
        if ( array_key_exists( 'reminder_defaults', $params ) ) {
            if ( ! is_array( $params['reminder_defaults'] ) ) {
                return new WP_Error(
                    'calendar_reminder_defaults_invalid',
                    'Reminder defaults must be an object.',
                    array( 'status' => 422 )
                );
            }
            $next['reminder_defaults'] = $this->normalize_reminder_defaults(
                array_merge( $next['reminder_defaults'], $params['reminder_defaults'] )
            );
        }
        if ( array_key_exists( 'views', $params ) ) {
            if ( ! is_array( $params['views'] ) ) {
                return new WP_Error(
                    'calendar_views_invalid',
                    'Saved views must be an array.',
                    array( 'status' => 422 )
                );
            }
            if ( count( $params['views'] ) > self::MAX_VIEWS ) {
                return new WP_Error(
                    'calendar_views_limit',
                    sprintf( 'Save no more than %d calendar views.', self::MAX_VIEWS ),
                    array( 'status' => 422, 'maximum' => self::MAX_VIEWS )
                );
            }
            $views = $this->normalize_views( $params['views'], true );
            if ( is_wp_error( $views ) ) return $views;
            $next['views'] = $views;
        }
        if ( array_key_exists( 'default_view_id', $params ) ) {
            $next['default_view_id'] = sanitize_key( (string) $params['default_view_id'] );
        }

        $view_ids = wp_list_pluck( $next['views'], 'id' );
        if ( '' !== $next['default_view_id'] && ! in_array( $next['default_view_id'], $view_ids, true ) ) {
            return new WP_Error(
                'calendar_default_view_invalid',
                'The default calendar view no longer exists.',
                array( 'status' => 422 )
            );
        }

        $next['schema_version'] = self::SCHEMA_VERSION;
        $next['revision'] = (int) $current['revision'] + 1;
        $next['updated_at'] = gmdate( DATE_ATOM );
        update_user_meta( $user_id, self::META_KEY, $next );

        if ( '' !== $next['timezone'] && $next['timezone'] !== $current['timezone'] ) {
            update_user_meta( $user_id, 'timezone_string', $next['timezone'] );
            $this->sync_calendar_subscription_timezone( $user_id, $next['timezone'] );
        } elseif ( '' === $next['timezone'] && '' !== $current['timezone'] ) {
            // Clearing the Calendar zone must not leave it in effect for messages.
            delete_user_meta( $user_id, 'timezone_string' );
        }

        return $this->get_preferences( $user_id );
    }

    public function normalize_preferences( $raw ) {
        $raw = is_array( $raw ) ? $raw : array();
        $timezone = iarf_canonical_iana_timezone( sanitize_text_field( (string) ( $raw['timezone'] ?? '' ) ) );

        $views = $this->normalize_views( (array) ( $raw['views'] ?? array() ), false );
        if ( is_wp_error( $views ) ) $views = array();
        $view_ids = wp_list_pluck( $views, 'id' );
        $default_view_id = sanitize_key( (string) ( $raw['default_view_id'] ?? '' ) );
        if ( ! in_array( $default_view_id, $view_ids, true ) ) $default_view_id = '';

        return array(
            'schema_version' => self::SCHEMA_VERSION,
            'revision' => max( 0, (int) ( $raw['revision'] ?? 0 ) ),
            'timezone' => $timezone,
            'conflict_warnings' => ! array_key_exists( 'conflict_warnings', $raw ) || (bool) $raw['conflict_warnings'],
            'reminder_defaults' => $this->normalize_reminder_defaults(
                (array) ( $raw['reminder_defaults'] ?? array() )
            ),
            'default_view_id' => $default_view_id,
            'views' => $views,
            'updated_at' => sanitize_text_field( (string) ( $raw['updated_at'] ?? '' ) ),
        );
    }

    private function normalize_views( array $views, $strict ) {
        $normalized = array();
        $names = array();
        $ids = array();

        foreach ( array_slice( $views, 0, self::MAX_VIEWS ) as $view ) {
            if ( ! is_array( $view ) ) {
                if ( $strict ) {
                    return new WP_Error( 'calendar_view_invalid', 'Each saved view must be an object.', array( 'status' => 422 ) );
                }
                continue;
            }

            $name = sanitize_text_field( (string) ( $view['name'] ?? '' ) );
            if ( function_exists( 'mb_substr' ) ) {
                $name = mb_substr( $name, 0, 60 );
            } else {
                $name = substr( $name, 0, 60 );
            }
            if ( '' === $name ) {
                if ( $strict ) {
                    return new WP_Error( 'calendar_view_name_required', 'Give the saved view a name.', array( 'status' => 422 ) );
                }
                continue;
            }
            $name_key = strtolower( $name );
            if ( isset( $names[ $name_key ] ) ) {
                if ( $strict ) {
                    return new WP_Error( 'calendar_view_name_duplicate', 'Saved view names must be unique.', array( 'status' => 422 ) );
                }
                continue;
            }

            $id = sanitize_key( (string) ( $view['id'] ?? '' ) );
            if ( ! preg_match( '/^[a-f0-9]{12}$/', $id ) || isset( $ids[ $id ] ) ) {
                $id = $this->new_view_id( $ids );
            }
            $sources = array_values( array_intersect(
                array( 'group_event', 'meeting', 'course', 'personal', 'task', 'saved' ),
                array_values( array_unique( array_map( 'sanitize_key', (array) ( $view['sources'] ?? array() ) ) ) )
            ) );
            if ( empty( $sources ) ) {
                if ( $strict ) {
                    return new WP_Error( 'calendar_view_sources_required', 'Select at least one calendar source.', array( 'status' => 422 ) );
                }
                $sources = array( 'group_event', 'meeting', 'course', 'personal', 'task', 'saved' );
            }
            $mode = sanitize_key( (string) ( $view['mode'] ?? 'calendar' ) );
            if ( ! in_array( $mode, array( 'calendar', 'list' ), true ) ) $mode = 'calendar';
            $calendar_view = $view['calendar_view'] ?? 'dayGridMonth';
            if ( ! in_array( $calendar_view, array( 'dayGridMonth', 'timeGridWeek', 'listMonth' ), true ) ) {
                $calendar_view = 'dayGridMonth';
            }

            $normalized[] = array(
                'id' => $id,
                'name' => $name,
                'mode' => $mode,
                'calendar_view' => $calendar_view,
                'sources' => $sources,
                'conflicts_only' => ! empty( $view['conflicts_only'] ),
            );
            $names[ $name_key ] = true;
            $ids[ $id ] = true;
        }

        return $normalized;
    }

    private function normalize_reminder_defaults( array $defaults ) {
        $lead_minutes = (int) ( $defaults['lead_minutes'] ?? 1440 );
        if ( ! in_array( $lead_minutes, IARF_Personal_Calendar_Reminder_Service::allowed_lead_minutes(), true ) ) {
            $lead_minutes = 1440;
        }
        $channels = array_values( array_intersect(
            array( 'email', 'push', 'in_app' ),
            array_values( array_unique( array_map( 'sanitize_key', (array) ( $defaults['channels'] ?? array( 'email', 'in_app' ) ) ) ) )
        ) );
        if ( empty( $channels ) ) $channels = array( 'email' );

        return array(
            'lead_minutes' => $lead_minutes,
            'channels' => $channels,
        );
    }

    private function new_view_id( array $existing ) {
        do {
            try {
                $id = bin2hex( random_bytes( 6 ) );
            } catch ( Exception $error ) {
                $id = strtolower( wp_generate_password( 12, false, false ) );
                $id = preg_replace( '/[^a-f0-9]/', '', $id );
                $id = str_pad( substr( $id, 0, 12 ), 12, '0' );
            }
        } while ( isset( $existing[ $id ] ) );
        return $id;
    }

    private function sync_calendar_subscription_timezone( $user_id, $timezone ) {
        $user = get_userdata( absint( $user_id ) );
        if ( ! $user || ! is_email( $user->user_email ) ) return;
        if ( class_exists( 'IARF_Events_Repository' ) ) {
            IARF_Events_Repository::sync_actor_subscription_timezone(
                absint( $user_id ),
                $user->user_email,
                $timezone
            );
        }
    }
}
