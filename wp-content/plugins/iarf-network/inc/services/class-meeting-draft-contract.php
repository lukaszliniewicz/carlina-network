<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-reminder-service.php';

/** Pure payload defaults and normalization for private group meeting drafts. */
final class IARF_Meeting_Draft_Contract {
    private const FIELDS = [
        'title',
        'description',
        'announcement',
        'type_id',
        'start_at',
        'timezone',
        'duration_minutes',
        'storage_provider',
        'gdrive_parent_id',
        'create_agenda',
        'generate_zoom',
        'zoom_join_url',
        'zoom_passcode',
        'export_to_calendar',
        'calendar_category_id',
        'calendar_audience',
        'share_zoom_with_calendar',
        'notify_all',
        'publish_activity',
        'send_notifications',
        'send_email_notifications',
        'notification_subject',
        'schedule_mode',
        'participant_user_ids',
        'notification_audience',
        'reminders',
        'poll',
        'artifacts',
        'repeat',
    ];

    private const ARTIFACT_FIELDS = [
        'kind',
        'title',
        'provider',
        'origin',
        'shared_with_calendar',
        'create_google_file',
        'google_type',
        'gdrive_file_id',
        'link_existing',
        'create_shortcut',
        'url',
    ];

    /** How often a repeated meeting takes place. The form counts the dates; here the name only travels along. */
    public const RHYTHMS = [ 'weekly', 'fortnightly', 'four_weeks', 'monthly' ];
    /** A form plans a year of monthly meetings at most. */
    public const MOST_FURTHER_DATES = 11;

    private const POLL_FIELDS = [ 'title', 'description', 'poll_options', 'settings' ];
    /** A meeting lasts a day at most. */
    public const MAX_DURATION_MINUTES = 1440;

    private const POLL_SETTING_FIELDS = [ 'require_login', 'allow_vote_editing', 'timezone', 'duration_minutes' ];
    private const POLL_OPTION_FIELDS = [ 'value', 'label', 'start_at' ];

    /** Return the complete default payload. */
    public static function defaults( string $timezone = 'UTC' ): array {
        if ( ! self::valid_timezone( $timezone ) ) $timezone = 'UTC';

        return [
            'title' => '',
            'description' => '',
            'announcement' => '',
            'type_id' => 0,
            'start_at' => null,
            'timezone' => $timezone,
            'duration_minutes' => 60,
            'storage_provider' => 'gdrive',
            'gdrive_parent_id' => '',
            'create_agenda' => false,
            'generate_zoom' => false,
            'zoom_join_url' => '',
            'zoom_passcode' => '',
            'export_to_calendar' => false,
            'calendar_category_id' => 0,
            'calendar_audience' => 'network_members',
            'share_zoom_with_calendar' => true,
            'notify_all' => false,
            'publish_activity' => true,
            'send_notifications' => true,
            'send_email_notifications' => true,
            'notification_subject' => '',
            'schedule_mode' => 'undecided',
            'participant_user_ids' => [],
            'notification_audience' => 'group',
            'reminders' => IARF_Meeting_Reminder_Service::defaults(),
            'poll' => [
                'title' => '',
                'description' => '',
                'poll_options' => [],
                'settings' => [],
            ],
            'artifacts' => [],
        ];
    }

    /** Merge and normalize a partial update without applying publication readiness rules. */
    public static function normalize( array $patch, array $existing = [] ): array|WP_Error {
        $base = self::defaults( is_string( $existing['timezone'] ?? null ) ? $existing['timezone'] : 'UTC' );

        if ( $existing ) {
            $base = self::normalize_fields( $existing, $base );
            if ( is_wp_error( $base ) ) return $base;
        }

        return self::normalize_fields( $patch, $base );
    }

    private static function normalize_fields( array $fields, array $base ): array|WP_Error {
        foreach ( $fields as $key => $value ) {
            if ( ! is_string( $key ) || ! in_array( $key, self::FIELDS, true ) ) {
                return self::invalid( is_string( $key ) ? '/' . self::pointer_part( $key ) : '/' );
            }
            $path = '/' . $key;

            switch ( $key ) {
                case 'title':
                case 'zoom_passcode':
                case 'gdrive_parent_id':
                    $normalized = self::text( $value, $path );
                    break;

                case 'description':
                    $normalized = self::html( $value, $path );
                    break;

                case 'announcement':
                    if ( ! is_string( $value ) || self::text_length( $value ) > self::announcement_limit() ) return self::invalid( $path );
                    $normalized = self::html( $value, $path );
                    break;

                case 'notification_subject':
                    $normalized = self::text( $value, $path );
                    if ( ! is_wp_error( $normalized ) && self::text_length( $normalized ) > self::subject_limit() ) {
                        return self::invalid( $path );
                    }
                    break;

                case 'type_id':
                case 'calendar_category_id':
                    $normalized = self::integer( $value, $path, false );
                    break;

                case 'duration_minutes':
                    $normalized = self::integer( $value, $path, true );
                    if ( is_int( $normalized ) && $normalized > self::MAX_DURATION_MINUTES ) $normalized = self::invalid( $path );
                    break;

                case 'start_at':
                    $normalized = self::start_at( $value, $path );
                    break;

                case 'timezone':
                    $normalized = self::timezone( $value, $path );
                    break;

                case 'storage_provider':
                    if ( ! is_string( $value ) || ! in_array( $value, [ 'gdrive', 'local' ], true ) ) {
                        return self::invalid( $path );
                    }
                    $normalized = $value;
                    break;

                case 'calendar_audience':
                    if ( ! is_string( $value ) || ! in_array( $value, [ 'network_members', 'public' ], true ) ) {
                        return self::invalid( $path );
                    }
                    $normalized = function_exists( 'iarf_meetings_sanitize_audience' )
                        ? iarf_meetings_sanitize_audience( $value )
                        : $value;
                    break;

                case 'schedule_mode':
                    if ( ! is_string( $value ) || ! in_array( $value, [ 'undecided', 'date', 'poll' ], true ) ) {
                        return self::invalid( $path );
                    }
                    $normalized = $value;
                    break;

                case 'notification_audience':
                    if ( ! is_string( $value ) || ! in_array( $value, [ 'group', 'selected' ], true ) ) {
                        return self::invalid( $path );
                    }
                    $normalized = $value;
                    break;

                case 'reminders':
                    $normalized = IARF_Meeting_Reminder_Service::normalize( $value );
                    break;

                case 'zoom_join_url':
                    $normalized = self::url( $value, $path );
                    break;

                case 'create_agenda':
                case 'generate_zoom':
                case 'export_to_calendar':
                case 'share_zoom_with_calendar':
                case 'notify_all':
                case 'publish_activity':
                case 'send_notifications':
                case 'send_email_notifications':
                    $normalized = self::boolean( $value, $path );
                    break;

                case 'participant_user_ids':
                    $normalized = self::participants( $value, $path );
                    break;

                case 'poll':
                    $normalized = self::poll( $value, is_array( $base['poll'] ?? null ) ? $base['poll'] : self::defaults()['poll'], $path );
                    break;

                case 'artifacts':
                    $normalized = self::artifacts( $value, $path );
                    break;

                case 'repeat':
                    $normalized = self::repeat( $value, $path );
                    if ( null !== $normalized ) break;
                    // Only drafts that repeat carry the field.
                    unset( $base['repeat'] );
                    continue 2;

                default:
                    return self::invalid( $path );
            }

            if ( is_wp_error( $normalized ) ) return $normalized;
            $base[ $key ] = $normalized;
        }

        return $base;
    }

    /** The further dates of a repeated meeting, or null when it takes place once. */
    private static function repeat( $value, string $path ): array|null|WP_Error {
        if ( null === $value || [] === $value ) return null;
        if ( ! is_array( $value ) || array_diff( array_keys( $value ), [ 'rhythm', 'also_at' ] ) ) return self::invalid( $path );
        if ( ! in_array( $value['rhythm'] ?? null, self::RHYTHMS, true ) ) return self::invalid( $path . '/rhythm' );
        $dates = $value['also_at'] ?? null;
        if ( ! is_array( $dates ) || ! self::is_list( $dates ) || count( $dates ) > self::MOST_FURTHER_DATES ) return self::invalid( $path . '/also_at' );
        foreach ( $dates as $index => $date ) {
            $dates[ $index ] = self::start_at( $date, $path . '/also_at/' . $index );
            if ( is_wp_error( $dates[ $index ] ) ) return $dates[ $index ];
            if ( null === $dates[ $index ] ) return self::invalid( $path . '/also_at/' . $index );
        }
        return $dates ? [ 'rhythm' => $value['rhythm'], 'also_at' => $dates ] : null;
    }

    private static function poll( $value, array $existing, string $path ): array|WP_Error {
        if ( ! is_array( $value ) ) return self::invalid( $path );
        foreach ( $value as $key => $_ ) {
            if ( ! is_string( $key ) || ! in_array( $key, self::POLL_FIELDS, true ) ) {
                return self::invalid( $path . '/' . ( is_string( $key ) ? self::pointer_part( $key ) : '' ) );
            }
        }

        $result = array_merge( [ 'title' => '', 'description' => '', 'poll_options' => [], 'settings' => [] ], $existing );
        foreach ( $value as $key => $field_value ) {
            $field_path = $path . '/' . $key;
            if ( 'title' === $key ) {
                $field_value = self::text( $field_value, $field_path );
            } elseif ( 'description' === $key ) {
                $field_value = self::html( $field_value, $field_path );
            } elseif ( 'poll_options' === $key ) {
                $field_value = self::poll_options( $field_value, $field_path );
            } elseif ( 'settings' === $key ) {
                $field_value = self::poll_settings( $field_value, is_array( $result['settings'] ?? null ) ? $result['settings'] : [], $field_path );
            }
            if ( is_wp_error( $field_value ) ) return $field_value;
            $result[ $key ] = $field_value;
        }

        return $result;
    }

    private static function poll_settings( $value, array $existing, string $path ): array|WP_Error {
        if ( ! is_array( $value ) ) return self::invalid( $path );
        foreach ( $value as $key => $_ ) {
            if ( ! is_string( $key ) || ! in_array( $key, self::POLL_SETTING_FIELDS, true ) ) {
                return self::invalid( $path . '/' . ( is_string( $key ) ? self::pointer_part( $key ) : '' ) );
            }
        }

        foreach ( $value as $key => $setting ) {
            $setting_path = $path . '/' . $key;
            if ( 'require_login' === $key || 'allow_vote_editing' === $key ) {
                $setting = self::boolean( $setting, $setting_path );
            } elseif ( 'timezone' === $key ) {
                $setting = self::timezone( $setting, $setting_path );
            } else {
                $setting = self::integer( $setting, $setting_path, true );
            }
            if ( is_wp_error( $setting ) ) return $setting;
            $existing[ $key ] = $setting;
        }

        return $existing;
    }

    private static function poll_options( $value, string $path ): array|WP_Error {
        if ( ! is_array( $value ) || ! self::is_list( $value ) ) return self::invalid( $path );
        $options = [];
        foreach ( $value as $index => $option ) {
            $option_path = $path . '/' . $index;
            if ( is_string( $option ) ) {
                $text = self::text( $option, $option_path );
                if ( is_wp_error( $text ) ) return $text;
                $options[] = $text;
                continue;
            }
            if ( ! is_array( $option ) ) return self::invalid( $option_path );
            foreach ( $option as $key => $_ ) {
                if ( ! is_string( $key ) || ! in_array( $key, self::POLL_OPTION_FIELDS, true ) ) {
                    return self::invalid( $option_path . '/' . ( is_string( $key ) ? self::pointer_part( $key ) : '' ) );
                }
            }
            $normalized = [];
            foreach ( $option as $key => $field_value ) {
                $text = self::text( $field_value, $option_path . '/' . $key );
                if ( is_wp_error( $text ) ) return $text;
                $normalized[ $key ] = $text;
            }
            $options[] = $normalized;
        }
        return $options;
    }

    private static function artifacts( $value, string $path ): array|WP_Error {
        if ( ! is_array( $value ) || ! self::is_list( $value ) ) return self::invalid( $path );
        $result = [];
        foreach ( $value as $index => $artifact ) {
            $artifact_path = $path . '/' . $index;
            if ( ! is_array( $artifact ) ) return self::invalid( $artifact_path );
            foreach ( $artifact as $key => $_ ) {
                if ( ! is_string( $key ) || ! in_array( $key, self::ARTIFACT_FIELDS, true ) ) {
                    return self::invalid( $artifact_path . '/' . ( is_string( $key ) ? self::pointer_part( $key ) : '' ) );
                }
            }

            $normalized = [];
            foreach ( $artifact as $key => $field_value ) {
                $field_path = $artifact_path . '/' . $key;
                if ( 'kind' === $key ) {
                    if ( ! is_string( $field_value ) ) return self::invalid( $field_path );
                    $kind = function_exists( 'iarf_meetings_sanitize_artifact_kind' )
                        ? iarf_meetings_sanitize_artifact_kind( $field_value )
                        : sanitize_key( $field_value );
                    if ( ! in_array( $kind, [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ], true ) ) {
                        return self::invalid( $field_path );
                    }
                    $field_value = $kind;
                } elseif ( 'provider' === $key ) {
                    if ( ! is_string( $field_value ) || ! in_array( $field_value, [ 'gdrive', 'external' ], true ) ) {
                        return self::invalid( $field_path );
                    }
                } elseif ( 'origin' === $key ) {
                    if ( ! is_string( $field_value ) ) return self::invalid( $field_path );
                    $field_value = sanitize_key( $field_value );
                } elseif ( in_array( $key, [ 'shared_with_calendar', 'create_google_file', 'link_existing', 'create_shortcut' ], true ) ) {
                    $field_value = self::boolean( $field_value, $field_path );
                } elseif ( 'google_type' === $key ) {
                    if ( ! is_string( $field_value ) || ! in_array( $field_value, [ 'doc', 'document', 'sheet', 'spreadsheet' ], true ) ) {
                        return self::invalid( $field_path );
                    }
                } elseif ( 'gdrive_file_id' === $key || 'title' === $key ) {
                    $field_value = self::text( $field_value, $field_path );
                } elseif ( 'url' === $key ) {
                    $field_value = self::url( $field_value, $field_path );
                }
                if ( is_wp_error( $field_value ) ) return $field_value;
                $normalized[ $key ] = $field_value;
            }
            $result[] = $normalized;
        }
        return $result;
    }

    private static function participants( $value, string $path ): array|WP_Error {
        if ( ! is_array( $value ) || ! self::is_list( $value ) ) return self::invalid( $path );
        $ids = [];
        foreach ( $value as $index => $item ) {
            $id = self::integer( $item, $path . '/' . $index, true );
            if ( is_wp_error( $id ) ) return $id;
            if ( ! in_array( $id, $ids, true ) ) $ids[] = $id;
        }
        return $ids;
    }

    private static function text( $value, string $path ): string|WP_Error {
        if ( ! is_string( $value ) ) return self::invalid( $path );
        return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $value ) : trim( strip_tags( $value ) );
    }

    private static function html( $value, string $path ): string|WP_Error {
        if ( ! is_string( $value ) ) return self::invalid( $path );
        $safe = function_exists( 'wp_kses_post' ) ? wp_kses_post( $value ) : strip_tags( $value, '<p><br><strong><em><a><ul><ol><li>' );
        return trim( $safe );
    }

    private static function url( $value, string $path ): string|WP_Error {
        if ( ! is_string( $value ) ) return self::invalid( $path );
        if ( '' === trim( $value ) ) return '';
        $safe = function_exists( 'esc_url_raw' ) ? esc_url_raw( $value ) : filter_var( $value, FILTER_SANITIZE_URL );
        if ( ! is_string( $safe ) || '' === $safe ) return self::invalid( $path );
        return $safe;
    }

    private static function start_at( $value, string $path ): string|null|WP_Error {
        if ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) return null;
        if ( ! is_string( $value ) ) return self::invalid( $path );
        $timestamp = strtotime( $value );
        if ( false === $timestamp ) return self::invalid( $path );
        return gmdate( 'c', $timestamp );
    }

    private static function timezone( $value, string $path ): string|WP_Error {
        if ( ! is_string( $value ) || ! self::valid_timezone( $value ) ) return self::invalid( $path );
        return $value;
    }

    private static function valid_timezone( string $timezone ): bool {
        if ( function_exists( 'iarf_is_valid_iana_timezone' ) ) return (bool) iarf_is_valid_iana_timezone( $timezone );
        if ( '' === $timezone || trim( $timezone ) !== $timezone ) return false;
        if ( 'UTC' === $timezone ) return true;
        return in_array( $timezone, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true );
    }

    private static function integer( $value, string $path, bool $positive ): int|WP_Error {
        if ( is_int( $value ) ) {
            $integer = $value;
        } elseif ( is_string( $value ) && preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) ) {
            $integer = filter_var( $value, FILTER_VALIDATE_INT );
            if ( false === $integer ) return self::invalid( $path );
        } else {
            return self::invalid( $path );
        }
        if ( $positive ? $integer < 1 : $integer < 0 ) return self::invalid( $path );
        return $integer;
    }

    private static function boolean( $value, string $path ): bool|WP_Error {
        if ( is_bool( $value ) ) return $value;
        if ( 0 === $value || '0' === $value || 'false' === $value ) return false;
        if ( 1 === $value || '1' === $value || 'true' === $value ) return true;
        return self::invalid( $path );
    }

    private static function is_list( array $value ): bool {
        if ( function_exists( 'array_is_list' ) ) return array_is_list( $value );
        return [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
    }

    public static function announcement_limit(): int {
        return defined( 'IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH' ) ? (int) IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH : 5000;
    }

    private static function subject_limit(): int {
        return defined( 'IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH' ) ? (int) IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH : 160;
    }

    private static function text_length( string $value ): int {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
    }

    private static function pointer_part( string $value ): string {
        return str_replace( [ '~', '/' ], [ '~0', '~1' ], $value );
    }

    private static function invalid( string $path ): WP_Error {
        return new WP_Error( 'meeting_draft_invalid', __( 'Invalid meeting draft.', 'iarf-network' ), [ 'status' => 400, 'path' => $path ] );
    }
}
