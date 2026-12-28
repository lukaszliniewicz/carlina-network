<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Keeps registration consent and Newsletter provider state in sync without
 * allowing Newsletter WPUsers to subscribe the account while BuddyPress is
 * activating it.
 */
class IARF_Registration_Newsletter_Service {

    private static $active_context = null;

    public static function register_hooks(): void {
        add_action( 'deleted_user', [ self::class, 'clear_deleted_user_links' ], 10, 1 );
    }

    /**
     * A deleted WordPress account leaves its Newsletter rows behind with a
     * wp_user_id nobody owns. Unlink them, so the address is free for whoever
     * registers or signs in with it next. Rows, statuses and lists stay.
     */
    public static function clear_deleted_user_links( $user_id ): void {
        global $wpdb;
        $user_id = (int) $user_id;
        if ( $user_id <= 0 || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return;
        }
        $table = defined( 'NEWSLETTER_USERS_TABLE' ) ? (string) constant( 'NEWSLETTER_USERS_TABLE' ) : $wpdb->prefix . 'newsletter';
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $found !== $table ) {
            return;
        }
        $wpdb->update( $table, [ 'wp_user_id' => 0 ], [ 'wp_user_id' => $user_id ], [ '%d' ], [ '%d' ] );
    }

    /**
     * Activate a BuddyPress signup while capturing its newsletter preference.
     *
     * @param string $activation_key BuddyPress activation key.
     * @param array  $preference     Email, boolean subscribed choice, timestamp,
     *                               and optional name.
     * @return mixed The unchanged BuddyPress activation result.
     */
    public static function activate_signup( $activation_key, array $preference, bool $integrate = true ) {
        $previous_context = self::$active_context;
        self::$active_context = [
            'email'               => self::normalize_email( $preference['email'] ?? '' ),
            'subscribed'          => ( $preference['subscribed'] ?? false ) === true,
            'recorded_at'         => is_string( $preference['recorded_at'] ?? null ) && '' !== $preference['recorded_at']
                ? $preference['recorded_at']
                : gmdate( 'Y-m-d\TH:i:s\Z' ),
            'name'                => is_string( $preference['name'] ?? null ) ? $preference['name'] : '',
            'integrate'           => $integrate,
            'user_id'             => 0,
            'suppression_created' => false,
        ];

        // Unique closures make cleanup precise even if this wrapper is nested.
        $subscription_filter = static function( $subscription, $existing_user = null ) {
            return self::filter_subscription( $subscription, $existing_user );
        };
        $user_register_capture = static function( $user_id ) {
            self::capture_user( $user_id );
        };

        add_filter( 'newsletter_subscription', $subscription_filter, PHP_INT_MAX, 2 );
        add_action( 'user_register', $user_register_capture, 1, 1 );

        try {
            $activation_result = bp_core_activate_signup( $activation_key );
            if ( ! $activation_result || is_wp_error( $activation_result ) ) {
                return $activation_result;
            }

            $user_id = (int) $activation_result;
            if ( $user_id <= 0 ) {
                return $activation_result;
            }

            self::$active_context['user_id'] = $user_id;
            if ( ! self::$active_context['integrate'] ) {
                return $activation_result;
            }
            self::persist_consent( $user_id );
            if ( self::$active_context['subscribed'] ) {
                self::sync_opt_in( $user_id );
            } else {
                self::sync_opt_out( $user_id );
            }

            return $activation_result;
        } finally {
            remove_filter( 'newsletter_subscription', $subscription_filter, PHP_INT_MAX );
            remove_action( 'user_register', $user_register_capture, 1 );
            self::$active_context = $previous_context;
        }
    }

    /** Read the member's current provider status without reconciling writes. */
    public static function get_member_subscription( int $user_id ) : array {
        $state = self::inspect_member_subscription( $user_id );
        return $state['projection'];
    }

    /** Whether the Newsletter plugin is present. Without it a site has no newsletter to offer. */
    public static function is_installed(): bool {
        return class_exists( 'Newsletter' ) && is_callable( [ 'Newsletter', 'instance' ] );
    }

    /**
     * Apply an explicit member choice to Newsletter, preserving every field
     * outside the provider status and recording a separate consent event.
     *
     * @return true|WP_Error
     */
    /**
     * A choice to subscribe made at sign-up is carried out when the administrator approves the account. An account
     * that is never approved keeps the choice unused, so the newsletter never receives it.
     */
    public static function apply_approved_intent( int $user_id ): void {
        $intent = get_user_meta( $user_id, 'iarf_newsletter_intent', true );
        if ( ! is_array( $intent ) || true !== ( $intent['subscribed'] ?? false ) ) {
            return;
        }
        delete_user_meta( $user_id, 'iarf_newsletter_intent' );
        self::update_member_subscription( $user_id, true );
    }

    public static function update_member_subscription( int $user_id, bool $subscribed ) {
        $state = self::inspect_member_subscription( $user_id );
        $projection = $state['projection'];
        if ( 'unavailable' === $projection['source'] ) {
            return new WP_Error( 'newsletter_provider_unavailable', 'Newsletter preferences are temporarily unavailable.', [ 'status' => 503, 'retryable' => true ] );
        }
        if ( 'identity_conflict' === $projection['reason'] ) {
            return new WP_Error( 'newsletter_subscription_conflict', 'This newsletter subscription cannot be changed safely.', [ 'status' => 409 ] );
        }
        if ( in_array( $projection['provider_status'] ?? '', [ 'B', 'P' ], true ) ) {
            if ( ! $subscribed ) {
                return true;
            }
            $reason = 'P' === $projection['provider_status'] ? 'newsletter_subscription_complained' : 'newsletter_subscription_bounced';
            return new WP_Error( $reason, 'This newsletter subscription cannot be enabled.', [ 'status' => 409 ] );
        }
        if ( empty( $projection['configurable'] ) ) {
            return new WP_Error( 'newsletter_subscription_conflict', 'This newsletter subscription cannot be changed safely.', [ 'status' => 409 ] );
        }

        $newsletter = $state['newsletter'];
        $email = $state['email'];
        $row = $state['row'];
        $existing_row_id = null === $row ? '' : self::provider_row_id( $row );
        $created_from_empty = null === $row;
        $current_status = $projection['provider_status'] ?? null;
        $target_status = $subscribed ? 'C' : 'U';

        // C->true, S->true, and U->false are provider-state no-ops.
        if (
            ( $subscribed && in_array( $current_status, [ 'C', 'S' ], true ) )
            || ( ! $subscribed && 'U' === $current_status )
        ) {
            if ( ! empty( $state['relink'] ) ) {
                try {
                    $relinked = $newsletter->save_user( [ 'id' => $existing_row_id, 'wp_user_id' => $user_id ] );
                } catch ( Throwable $error ) {
                    $relinked = false;
                }
                if ( is_wp_error( $relinked ) || ! $relinked ) {
                    return new WP_Error( 'newsletter_provider_unavailable', 'Newsletter preferences are temporarily unavailable.', [ 'status' => 503, 'retryable' => true ] );
                }
            }
            self::record_member_consent( $user_id, $subscribed );
            return true;
        }

        try {
            if ( null === $row && ! $subscribed ) {
                $fresh_lookup = self::lookup_subscribers( $newsletter, $email, $user_id );
                if ( ! $fresh_lookup['ok'] ) {
                    return new WP_Error( 'newsletter_provider_unavailable', 'Newsletter preferences are temporarily unavailable.', [ 'status' => 503, 'retryable' => true ] );
                }
                if ( self::has_existing_subscriber( $fresh_lookup ) ) {
                    return new WP_Error( 'newsletter_subscription_conflict', 'This newsletter subscription changed while you were updating it.', [ 'status' => 409 ] );
                }
                $result = $newsletter->save_user( [
                    'email'      => $email,
                    'status'     => 'U',
                    'wp_user_id' => $user_id,
                ] );
            } elseif ( null === $row && $subscribed ) {
                // This branch needs the same provider-default list mapping as
                // registration; it is populated through the shared mapper.
                $new_row = self::new_confirmed_provider_user(
                    $newsletter,
                    $email,
                    '',
                    $user_id,
                    'network_notification_settings'
                );
                if ( ! $new_row ) {
                    return new WP_Error( 'newsletter_provider_unavailable', 'Newsletter preferences are temporarily unavailable.', [ 'status' => 503, 'retryable' => true ] );
                }
                $fresh_lookup = self::lookup_subscribers( $newsletter, $email, $user_id );
                if ( ! $fresh_lookup['ok'] ) {
                    return new WP_Error( 'newsletter_provider_unavailable', 'Newsletter preferences are temporarily unavailable.', [ 'status' => 503, 'retryable' => true ] );
                }
                if ( self::has_existing_subscriber( $fresh_lookup ) ) {
                    return new WP_Error( 'newsletter_subscription_conflict', 'This newsletter subscription changed while you were updating it.', [ 'status' => 409 ] );
                }
                $result = $newsletter->save_user( $new_row );
            } else {
                $row_id = self::provider_row_id( $row );
                if ( '' === $row_id ) {
                    return new WP_Error( 'newsletter_subscription_conflict', 'This newsletter subscription cannot be changed safely.', [ 'status' => 409 ] );
                }
                // The provider updates only status for an existing row. This
                // preserves its lists, names, profile fields, and identity; a
                // row whose linked account was deleted is linked to this member.
                $changes = [ 'id' => $row_id, 'status' => $target_status ];
                if ( ! empty( $state['relink'] ) ) {
                    $changes['wp_user_id'] = $user_id;
                }
                $result = $newsletter->save_user( $changes );
            }

            if ( is_wp_error( $result ) || ! $result ) {
                return self::resolve_member_save_failure( $user_id, $subscribed, $email, $result, $existing_row_id, $created_from_empty );
            }

            $verified = self::inspect_member_subscription( $user_id );
            if ( 'provider' !== $verified['projection']['source'] || ( $verified['projection']['provider_status'] ?? null ) !== $target_status ) {
                return self::resolve_member_save_failure( $user_id, $subscribed, $email, false, $existing_row_id, $created_from_empty );
            }

            self::record_member_consent( $user_id, $subscribed );
            return true;
        } catch ( Throwable $error ) {
            return self::resolve_member_save_failure( $user_id, $subscribed, $email, false, $existing_row_id, $created_from_empty );
        }
    }

    /**
     * Move the newsletter subscriber linked to this member to the member's new
     * confirmed address, through Newsletter's own save. Only a subscription that
     * carries the member's choice moves (confirmed or unsubscribed): a bounce or
     * complaint stays with the address it happened on. When another subscriber
     * already holds the new address, both rows are left as they are.
     */
    public static function move_member_subscriber( int $user_id, string $new_email ): bool {
        $new_email = self::normalize_email( $new_email );
        if ( $user_id <= 0 || '' === $new_email ) {
            return false;
        }
        try {
            $newsletter = self::newsletter_instance();
            if ( ! $newsletter ) {
                return false;
            }
            $lookup = self::lookup_subscribers( $newsletter, $new_email, $user_id );
            if ( ! $lookup['ok'] ) {
                return false;
            }
            $linked = $lookup['by_wp_user_id'];
            if ( empty( $linked ) ) {
                return true;
            }
            if ( self::normalize_email( self::provider_row_value( $linked, 'email', '' ) ) === $new_email ) {
                return true;
            }
            $status = strtoupper( trim( (string) self::provider_row_value( $linked, 'status', '' ) ) );
            $row_id = self::provider_row_id( $linked );
            if ( ! in_array( $status, [ 'C', 'U' ], true ) || '' === $row_id || ! empty( $lookup['by_email'] ) ) {
                return false;
            }
            $result = $newsletter->save_user( [ 'id' => $row_id, 'email' => $new_email ] );
            return ! is_wp_error( $result ) && (bool) $result;
        } catch ( Throwable $error ) {
            return false;
        }
    }

    /** Capture consent before Newsletter WPUsers' user_register callback. */
    private static function capture_user( $user_id ) {
        if ( ! is_array( self::$active_context ) ) {
            return;
        }

        $user_id = (int) $user_id;
        if ( $user_id <= 0 || ! function_exists( 'get_userdata' ) ) {
            return;
        }

        $user = get_userdata( $user_id );
        if ( ! $user || self::normalize_email( $user->user_email ?? '' ) !== self::$active_context['email'] ) {
            return;
        }

        self::$active_context['user_id'] = $user_id;
        if ( ! self::$active_context['integrate'] ) {
            return;
        }
        self::persist_consent( $user_id, 'pending' );

        if ( ! self::$active_context['subscribed'] ) {
            self::sync_opt_out( $user_id );
        }
    }

    /** Prevent target auto-add during activation; unrelated subscribers pass through. */
    private static function filter_subscription( $subscription, $existing_user ) {
        if ( ! is_array( self::$active_context ) || ! is_object( $subscription ) || ! isset( $subscription->data ) || ! is_object( $subscription->data ) ) {
            return $subscription;
        }

        $email = self::normalize_email( $subscription->data->email ?? '' );
        if ( '' === $email || $email !== self::$active_context['email'] ) {
            return $subscription;
        }
        // Raw provider saves below do not run subscription filters. Keeping
        // this target-only veto active for the full wrapper also prevents a
        // nested Newsletter callback from re-subscribing during activation.
        return null;
    }

    private static function persist_consent( $user_id, $initial_status = null ) {
        $subscribed = (bool) self::$active_context['subscribed'];
        $consent = [
            'subscribed'  => $subscribed,
            'source'      => 'network_registration',
            'recorded_at' => self::$active_context['recorded_at'],
            'version'     => 1,
        ];

        update_user_meta( $user_id, 'iarf_newsletter_subscribed', $subscribed );
        update_user_meta( $user_id, 'iarf_newsletter_registration_consent', $consent );
        if ( null !== $initial_status ) {
            self::set_sync_status( $user_id, $initial_status );
        }
    }

    private static function sync_opt_in( $user_id ) {
        $email = self::$active_context['email'];
        $newsletter = null;
        try {
            $newsletter = self::newsletter_instance();
            if (
                ! $newsletter
                || ! method_exists( $newsletter, 'save_user' )
                || ! class_exists( 'TNP_User' )
                || ! class_exists( 'NewsletterSubscription' )
                || ! is_callable( [ 'NewsletterSubscription', 'instance' ] )
            ) {
                self::set_sync_status( $user_id, 'unavailable' );
                return;
            }

            $lookup = self::lookup_subscribers( $newsletter, $email, $user_id );
            if ( ! $lookup['ok'] ) {
                self::set_sync_status( $user_id, 'failed' );
                return;
            }
            if ( self::has_existing_subscriber( $lookup ) ) {
                self::set_sync_status( $user_id, 'preserved' );
                return;
            }

            $provider_user = self::new_confirmed_provider_user(
                $newsletter,
                $email,
                self::$active_context['name'],
                $user_id,
                'network_registration'
            );
            if ( ! $provider_user ) {
                self::set_sync_status( $user_id, 'failed' );
                return;
            }
            $fresh_lookup = self::lookup_subscribers( $newsletter, $email, $user_id );
            if ( ! $fresh_lookup['ok'] ) {
                self::set_sync_status( $user_id, 'failed' );
                return;
            }
            if ( self::has_existing_subscriber( $fresh_lookup ) ) {
                self::set_sync_status( $user_id, 'preserved' );
                return;
            }
            $result = $newsletter->save_user( $provider_user );

            if ( is_wp_error( $result ) || ! $result ) {
                self::set_status_after_opt_in_failure( $newsletter, $user_id, $email );
                return;
            }

            self::set_sync_status( $user_id, 'subscribed' );
        } catch ( Throwable $error ) {
            if ( $newsletter ) {
                self::set_status_after_opt_in_failure( $newsletter, $user_id, $email );
            } else {
                self::set_sync_status( $user_id, 'failed' );
            }
        }
    }

    private static function sync_opt_out( $user_id ) {
        $email = self::$active_context['email'];
        try {
            $newsletter = self::newsletter_instance();
            if ( ! $newsletter || ! method_exists( $newsletter, 'save_user' ) ) {
                self::set_sync_status( $user_id, 'unavailable' );
                return;
            }

            $lookup = self::lookup_subscribers( $newsletter, $email, $user_id );
            if ( ! $lookup['ok'] ) {
                self::set_sync_status( $user_id, 'failed' );
                return;
            }
            if ( self::has_existing_subscriber( $lookup ) ) {
                self::set_sync_status(
                    $user_id,
                    ! empty( self::$active_context['suppression_created'] ) ? 'declined' : 'preserved'
                );
                return;
            }

            $result = $newsletter->save_user( [
                'email'      => $email,
                'status'     => 'U',
                'wp_user_id' => (int) $user_id,
            ] );
            if ( is_wp_error( $result ) || ! $result ) {
                self::set_status_after_opt_out_failure( $newsletter, $user_id, $email );
                return;
            }

            self::$active_context['suppression_created'] = true;
            self::set_sync_status( $user_id, 'declined' );
        } catch ( Throwable $error ) {
            if ( isset( $newsletter ) && $newsletter ) {
                self::set_status_after_opt_out_failure( $newsletter, $user_id, $email );
            } else {
                self::set_sync_status( $user_id, 'failed' );
            }
        }
    }

    private static function set_status_after_opt_in_failure( $newsletter, $user_id, $email ) {
        try {
            $lookup = self::lookup_subscribers( $newsletter, $email, $user_id );
            if ( $lookup['ok'] && self::has_existing_subscriber( $lookup ) ) {
                self::set_sync_status( $user_id, 'preserved' );
                return;
            }
        } catch ( Throwable $error ) {
            // The original provider failure remains the useful status.
        }
        self::set_sync_status( $user_id, 'failed' );
    }

    private static function set_status_after_opt_out_failure( $newsletter, $user_id, $email ) {
        try {
            $lookup = self::lookup_subscribers( $newsletter, $email, $user_id );
            if ( $lookup['ok'] && self::has_existing_subscriber( $lookup ) ) {
                self::set_sync_status( $user_id, 'preserved' );
                return;
            }
        } catch ( Throwable $error ) {
            // The original provider failure remains the useful status.
        }
        self::set_sync_status( $user_id, 'failed' );
    }

    private static function newsletter_instance() {
        if ( ! self::is_installed() ) {
            return null;
        }
        $newsletter = Newsletter::instance();
        if (
            ! is_object( $newsletter )
            || ! method_exists( $newsletter, 'get_user' )
            || ! method_exists( $newsletter, 'get_user_by_wp_user_id' )
            || ! method_exists( $newsletter, 'save_user' )
        ) {
            return null;
        }
        return $newsletter;
    }

    private static function lookup_subscribers( $newsletter, $email, $user_id ) {
        $by_email = $newsletter->get_user( $email );
        $by_wp_user_id = (int) $user_id > 0 ? $newsletter->get_user_by_wp_user_id( (int) $user_id ) : null;
        if ( is_wp_error( $by_email ) || is_wp_error( $by_wp_user_id ) ) {
            return [ 'ok' => false, 'by_email' => null, 'by_wp_user_id' => null ];
        }
        return [ 'ok' => true, 'by_email' => $by_email, 'by_wp_user_id' => $by_wp_user_id ];
    }

    private static function has_existing_subscriber( array $lookup ) {
        return ! empty( $lookup['by_email'] ) || ! empty( $lookup['by_wp_user_id'] );
    }

    private static function set_sync_status( $user_id, $status ) {
        update_user_meta( $user_id, 'iarf_newsletter_registration_sync_status', $status );
    }

    private static function inspect_member_subscription( $user_id ) {
        $user_id = (int) $user_id;
        $user = $user_id > 0 && function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : null;
        $email = $user ? self::normalize_email( $user->user_email ?? '' ) : '';
        if ( '' === $email ) {
            return [
                'projection' => self::member_unavailable_projection(),
                'newsletter' => null,
                'email' => '',
                'row' => null,
            ];
        }

        try {
            $newsletter = self::newsletter_instance();
            if ( ! $newsletter ) {
                return [
                    'projection' => self::member_unavailable_projection(),
                    'newsletter' => null,
                    'email' => $email,
                    'row' => null,
                ];
            }

            $lookup = self::lookup_subscribers( $newsletter, $email, $user_id );
            if ( ! $lookup['ok'] ) {
                return [
                    'projection' => self::member_unavailable_projection(),
                    'newsletter' => null,
                    'email' => $email,
                    'row' => null,
                ];
            }

            $rows = [];
            $relink = false;
            foreach ( [ $lookup['by_email'], $lookup['by_wp_user_id'] ] as $candidate ) {
                if ( empty( $candidate ) ) {
                    continue;
                }
                $valid_email = self::normalize_email( self::provider_row_value( $candidate, 'email', '' ) );
                $linked_user_id = (int) self::provider_row_value( $candidate, 'wp_user_id', 0 );
                $status = strtoupper( trim( (string) self::provider_row_value( $candidate, 'status', '' ) ) );
                // A link to an account that no longer exists is stale, not
                // someone else's: the row counts as unlinked and is linked to
                // this member on their next save. A link to another existing
                // account stays a conflict.
                $stale_link = $linked_user_id > 0 && $linked_user_id !== $user_id && ! self::wp_user_exists( $linked_user_id );
                // A row linked to this member is theirs even while it still holds the
                // address they had before an email change.
                $owned = $linked_user_id === $user_id;
                if (
                    '' === $valid_email
                    || ( $valid_email !== $email && ! $owned )
                    || ( $linked_user_id > 0 && $linked_user_id !== $user_id && ! $stale_link )
                    || ! in_array( $status, [ 'C', 'S', 'U', 'B', 'P' ], true )
                    || '' === self::provider_row_id( $candidate )
                ) {
                    return [
                        'projection' => self::member_conflict_projection( $status ),
                        'newsletter' => $newsletter,
                        'email' => $email,
                        'row' => null,
                    ];
                }
                $relink = $relink || $stale_link;
                $rows[] = $candidate;
            }

            if ( count( $rows ) > 1 && ! self::same_provider_row( $rows[0], $rows[1] ) ) {
                // Another subscriber may already hold the current address. It is left
                // alone, and the member manages the one linked to them.
                $owned_rows = array_values( array_filter(
                    $rows,
                    static fn( $candidate ) => (int) self::provider_row_value( $candidate, 'wp_user_id', 0 ) === $user_id
                ) );
                if ( 1 !== count( $owned_rows ) ) {
                    return [
                        'projection' => self::member_conflict_projection( '' ),
                        'newsletter' => $newsletter,
                        'email' => $email,
                        'row' => null,
                    ];
                }
                $rows = $owned_rows;
            }

            $row = $rows[0] ?? null;
            $status = $row ? strtoupper( trim( (string) self::provider_row_value( $row, 'status', '' ) ) ) : null;
            return [
                'projection' => self::member_projection_for_status( $status ),
                'newsletter' => $newsletter,
                'email' => $email,
                'row' => $row,
                'relink' => $relink && null !== $row,
            ];
        } catch ( Throwable $error ) {
            return [
                'projection' => self::member_unavailable_projection(),
                'newsletter' => null,
                'email' => $email,
                'row' => null,
            ];
        }
    }

    private static function member_unavailable_projection() {
        return [
            'configurable' => false,
            'enabled' => false,
            'effective_enabled' => false,
            'protected' => false,
            'source' => 'unavailable',
            'reason' => 'provider_unavailable',
        ];
    }

    private static function member_conflict_projection( $status ) {
        $projection = [
            'configurable' => false,
            'enabled' => false,
            'effective_enabled' => false,
            'protected' => true,
            'source' => 'provider',
            'reason' => 'identity_conflict',
        ];
        if ( '' !== $status ) {
            $projection['provider_status'] = $status;
        }
        return $projection;
    }

    private static function member_projection_for_status( $status ) {
        if ( null === $status ) {
            return [
                'configurable' => true,
                'enabled' => false,
                'effective_enabled' => false,
                'protected' => false,
                'source' => 'provider',
                'reason' => 'not_subscribed',
            ];
        }

        $projection = [
            'configurable' => ! in_array( $status, [ 'B', 'P' ], true ),
            'enabled' => in_array( $status, [ 'C', 'S' ], true ),
            'effective_enabled' => 'C' === $status,
            'protected' => in_array( $status, [ 'B', 'P' ], true ),
            'source' => 'provider',
            'reason' => [
                'C' => 'confirmed',
                'S' => 'confirmation_pending',
                'U' => 'unsubscribed',
                'B' => 'bounced',
                'P' => 'complained',
            ][ $status ],
            'provider_status' => $status,
        ];
        return $projection;
    }

    private static function wp_user_exists( int $user_id ): bool {
        // Without a way to check, assume the account exists and keep the conflict.
        if ( ! function_exists( 'get_userdata' ) ) {
            return true;
        }
        return (bool) get_userdata( $user_id );
    }

    private static function provider_row_value( $row, $key, $default ) {
        if ( is_array( $row ) ) {
            return array_key_exists( $key, $row ) ? $row[ $key ] : $default;
        }
        return is_object( $row ) && isset( $row->$key ) ? $row->$key : $default;
    }

    private static function provider_row_id( $row ) {
        $id = self::provider_row_value( $row, 'id', '' );
        if ( '' === $id || null === $id ) {
            $id = self::provider_row_value( $row, 'ID', '' );
        }
        if ( ( ! is_int( $id ) && ! ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id <= 0 ) {
            return '';
        }
        return (int) $id;
    }

    private static function same_provider_row( $left, $right ) {
        if ( $left === $right ) {
            return true;
        }
        $left_id = self::provider_row_id( $left );
        $right_id = self::provider_row_id( $right );
        if ( '' !== $left_id && '' !== $right_id ) {
            return $left_id === $right_id;
        }
        return self::normalize_email( self::provider_row_value( $left, 'email', '' ) )
                === self::normalize_email( self::provider_row_value( $right, 'email', '' ) )
            && (int) self::provider_row_value( $left, 'wp_user_id', 0 ) === (int) self::provider_row_value( $right, 'wp_user_id', 0 )
            && strtoupper( (string) self::provider_row_value( $left, 'status', '' ) ) === strtoupper( (string) self::provider_row_value( $right, 'status', '' ) );
    }

    private static function new_confirmed_provider_user( $newsletter, $email, $name, $user_id, $referrer ) {
        if (
            ! is_object( $newsletter )
            || ! class_exists( 'TNP_User' )
            || ! class_exists( 'NewsletterSubscription' )
            || ! is_callable( [ 'NewsletterSubscription', 'instance' ] )
        ) {
            return null;
        }

        $subscription_service = NewsletterSubscription::instance();
        if ( ! is_object( $subscription_service ) || ! method_exists( $subscription_service, 'get_default_subscription' ) ) {
            return null;
        }
        $defaults = $subscription_service->get_default_subscription();
        if ( ! is_object( $defaults ) || ! isset( $defaults->data ) || ! is_object( $defaults->data ) || ! method_exists( $defaults->data, 'merge_in' ) ) {
            return null;
        }

        $defaults->data->email = $email;
        $defaults->data->name = (string) $name;
        $defaults->data->wp_user_id = (int) $user_id;
        $defaults->data->referrer = $referrer;

        $settings = function_exists( 'get_option' ) ? get_option( 'newsletter_wpusers', [] ) : [];
        $selected_lists = is_array( $settings ) && is_array( $settings['lists'] ?? null ) ? $settings['lists'] : [];
        if ( ! isset( $defaults->data->lists ) || ! is_array( $defaults->data->lists ) ) {
            $defaults->data->lists = [];
        }
        $max_list_id = defined( 'NEWSLETTER_LIST_MAX' ) ? (int) constant( 'NEWSLETTER_LIST_MAX' ) : PHP_INT_MAX;
        foreach ( $selected_lists as $list_id ) {
            if ( ! is_int( $list_id ) && !( is_string( $list_id ) && ctype_digit( $list_id ) ) ) {
                continue;
            }
            $list_id = (int) $list_id;
            if ( $list_id > 0 && $list_id <= $max_list_id ) {
                $defaults->data->lists[ $list_id ] = 1;
            }
        }

        $row = new TNP_User();
        if ( ! is_object( $row ) || ! method_exists( $defaults->data, 'merge_in' ) ) {
            return null;
        }
        $defaults->data->merge_in( $row );
        $row->status = 'C';
        $row->wp_user_id = (int) $user_id;
        return $row;
    }

    private static function record_member_consent( $user_id, $subscribed ) {
        $recorded_at = gmdate( 'Y-m-d\TH:i:s\Z' );
        update_user_meta( $user_id, 'iarf_newsletter_subscribed', (bool) $subscribed );
        update_user_meta( $user_id, 'iarf_newsletter_preference_consent', [
            'subscribed'  => (bool) $subscribed,
            'source'      => 'network_notification_settings',
            'recorded_at' => $recorded_at,
            'version'     => 1,
        ] );
    }

    private static function resolve_member_save_failure( $user_id, $subscribed, $email, $original_result, $existing_row_id = '', $created_from_empty = false ) {
        $verified = self::inspect_member_subscription( $user_id );
        if ( 'identity_conflict' === $verified['projection']['reason'] ) {
            return new WP_Error( 'newsletter_subscription_conflict', 'This newsletter subscription cannot be changed safely.', [ 'status' => 409 ] );
        }

        $expected_status = $subscribed ? 'C' : 'U';
        if (
            'provider' === $verified['projection']['source']
            && ( $verified['projection']['provider_status'] ?? null ) === $expected_status
            && self::normalize_email( $verified['email'] ) === self::normalize_email( $email )
            && ( '' === $existing_row_id || self::provider_row_id( $verified['row'] ) === $existing_row_id )
            && ( ! $created_from_empty || (int) self::provider_row_value( $verified['row'], 'wp_user_id', 0 ) === (int) $user_id )
        ) {
            self::record_member_consent( $user_id, $subscribed );
            return true;
        }

        $data = [ 'status' => 503, 'retryable' => true ];
        $code = is_wp_error( $original_result ) ? $original_result->get_error_code() : 'newsletter_provider_save_failed';
        return new WP_Error( $code ?: 'newsletter_provider_save_failed', 'Newsletter preferences are temporarily unavailable.', $data );
    }

    private static function normalize_email( $email ) {
        $email = strtolower( trim( (string) $email ) );
        if ( function_exists( 'sanitize_email' ) ) {
            $email = strtolower( trim( sanitize_email( $email ) ) );
        }
        return $email;
    }
}
