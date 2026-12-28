<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Operational, non-content email checks.
 *
 * These commands deliberately report configuration shape and schema metadata,
 * never suppression rows, recipient addresses, tokens, hashes, credentials,
 * or provider identifiers. "blocked" answers for one address that the operator
 * already has, and repeats neither the address nor its hash.
 *
 *   wp iarf-email status
 *   wp iarf-email smoke
 *   wp iarf-email blocked --email=<address> [--lift]
 *   wp iarf-email migration preflight
 *   wp iarf-email migration apply --yes
 *   wp iarf-email migration verify
 */
final class IARF_Email_CLI_Command {
    private $suppressions;

    public function __construct( $suppressions = null ) { $this->suppressions = $suppressions; }

    public function status( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $this->print_report( self::status_report() );
    }

    /**
     * Read-only by default. This intentionally does not send a message: a
     * transport acceptance test belongs in the admin-only test endpoint,
     * where the current administrator recipient boundary is available.
     */
    public function smoke( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = self::status_report();
        $report['smoke'] = [
            'mutated' => false,
            'transport_submission_attempted' => false,
            'manual_steps_remaining' => [
                'Confirm the From/Reply-To and List-Unsubscribe headers on a raw message.',
                'Verify SPF, DKIM, DMARC alignment and provider authentication.',
                'Exercise the one-click POST and confirm one idempotent suppression change.',
                'Exercise post-by-reply with a real capability and confirm one inbound mutation.',
                'Check provider delivery, bounce, complaint, and inbox-placement telemetry separately.',
            ],
        ];
        $this->print_report( $report );
        if ( class_exists( 'WP_CLI' ) ) WP_CLI::success( 'Email smoke completed. No message was sent and no data was changed.' );
    }

    public static function status_report() {
        $schema = class_exists( 'IARF_Email_Schema' ) ? IARF_Email_Schema::inspect() : [
            'schema_ready' => false,
            'database_available' => false,
            'query_error' => false,
            'tables' => [],
        ];
        $warnings = [
            'app_readiness' => [],
            'submission_transport' => [],
            'inbound_reply' => [],
            'authentication_dns' => [],
            'inbox_placement' => [],
        ];
        $identities = [];
        $identity_errors = [];
        $stream_identities = [];
        $streams = class_exists( 'IARF_Email_Stream_Registry' ) ? IARF_Email_Stream_Registry::all() : [];
        $configured_settings = class_exists( 'IARF_Email_Settings_Service' ) ? IARF_Email_Settings_Service::effective_settings() : [];

        foreach ( $streams as $stream_key => $stream ) {
            $stream_identities[ $stream_key ] = [
                'identity_key' => (string) ( $configured_settings['streams'][ $stream_key ]['identity'] ?? $stream['identity'] ),
                'optional' => ! empty( $stream['optional'] ),
                'one_click' => ! empty( $stream['one_click'] ),
            ];
        }
        foreach ( [ 'account', 'notifications', 'updates', 'newsletter' ] as $identity_key ) {
            if ( ! class_exists( 'IARF_Email_Identity_Resolver' ) ) continue;
            $identity = IARF_Email_Identity_Resolver::resolve( 'activity', [ 'identity_key' => $identity_key ] );
            if ( $identity instanceof IARF_Email_Identity ) {
                $visible = $identity->to_array();
                $identities[ $identity_key ] = [
                    'from_name' => (string) ( $visible['from_name'] ?? '' ),
                    'from_address' => (string) ( $visible['from_address'] ?? '' ),
                    'list_id' => (string) ( $visible['list_id'] ?? '' ),
                ];
            } else {
                $identity_errors[ $identity_key ] = class_exists( 'IARF_Email_Identity_Resolver' )
                    ? array_keys( IARF_Email_Identity_Resolver::errors() )
                    : [ 'resolver_unavailable' ];
            }
        }

        $allowed_domains = class_exists( 'IARF_Email_Identity_Resolver' ) ? IARF_Email_Identity_Resolver::allowed_domains() : [];
        $unsubscribe_enabled = class_exists( 'IARF_Email_Subscription_Service' ) && IARF_Email_Subscription_Service::enabled();
        if ( ! $schema['schema_ready'] ) $warnings['app_readiness'][] = 'Suppression/unsubscribe schema is not ready; optional delivery fails closed.';
        if ( ! $unsubscribe_enabled ) $warnings['app_readiness'][] = 'One-click unsubscribe enrichment is disabled; verify the protected feature gate before enabling optional streams.';
        if ( ! empty( $identity_errors ) ) $warnings['app_readiness'][] = 'One or more stream identities are invalid or unavailable.';

        $transport = null;
        if ( class_exists( 'IARF_Email_Delivery_Service' ) ) {
            $service = IARF_Email_Delivery_Service::instance();
            $transport = is_object( $service ) && method_exists( $service, 'transport' ) ? $service->transport() : null;
        }
        $wp_mail_available = function_exists( 'wp_mail' );
        if ( ! $wp_mail_available ) $warnings['submission_transport'][] = 'WordPress wp_mail() is unavailable.';
        elseif ( ! is_object( $transport ) ) $warnings['submission_transport'][] = 'No normalized email transport adapter is loaded.';

        $current_domain = class_exists( 'IARF_Email_Reply_Address' ) ? IARF_Email_Reply_Address::current_domain() : '';
        $accepted_domains = class_exists( 'IARF_Email_Reply_Address' ) ? IARF_Email_Reply_Address::accepted_domains() : [];
        $reply_configured = defined( 'IARF_EMAIL_REPLY_CURRENT_DOMAIN' ) && '' !== (string) $current_domain;
        if ( ! $reply_configured ) $warnings['inbound_reply'][] = 'Post-by-reply issuance is not explicitly configured; configure the current reply domain before enabling it.';
        if ( $reply_configured && empty( $accepted_domains ) ) $warnings['inbound_reply'][] = 'No accepted inbound reply domains are configured.';

        if ( empty( $allowed_domains ) ) $warnings['authentication_dns'][] = 'No protected From-domain allowlist is configured.';
        // Local configuration can never prove remote DNS or the provider's
        // actual signing/envelope behavior.
        $warnings['authentication_dns'][] = 'SPF, DKIM and DMARC alignment still require deployment/provider verification.';
        $provider_events_configured = defined( 'IARF_EMAIL_PROVIDER_EVENTS_ENABLED' );
        $provider_events_enabled = $provider_events_configured && (bool) constant( 'IARF_EMAIL_PROVIDER_EVENTS_ENABLED' );
        if ( ! $provider_events_enabled ) $warnings['inbox_placement'][] = 'Provider delivery/bounce/complaint events are not enabled; accepted by wp_mail is not delivered.';
        $warnings['inbox_placement'][] = 'Use provider Postmaster/seed-account measurements; mailbox contacts and personal allowlists are not representative.';

        $reply = [
            'current_domain' => (string) $current_domain,
            'accepted_domains' => array_values( array_map( 'strval', (array) $accepted_domains ) ),
            'issuance_configured' => $reply_configured,
            'inbound_worker_configured_separately' => true,
        ];
        $transport_report = [
            'adapter_class' => is_object( $transport ) ? get_class( $transport ) : '',
            'wp_mail_available' => $wp_mail_available,
            'wp_mail_smtp_detected' => self::wp_mail_smtp_detected(),
            'provider_credentials_managed_externally' => true,
        ];
        return [
            'status_version' => 1,
            // Post-by-reply is optional for generic/open-source deployments
            // and has its own readiness domain below.
            'ready' => $schema['schema_ready'] && $wp_mail_available && is_object( $transport ) && empty( $identity_errors ),
            'warnings' => $warnings,
            'schema' => [
                'ready' => ! empty( $schema['schema_ready'] ),
                'inspection' => $schema,
            ],
            'transport' => $transport_report,
            'streams' => $stream_identities,
            'identities' => $identities,
            'identity_errors' => $identity_errors,
            'allowed_from_domains' => array_values( array_map( 'strval', (array) $allowed_domains ) ),
            'unsubscribe' => [
                'enabled' => $unsubscribe_enabled,
                'one_click_streams' => array_values( array_keys( array_filter( $streams, static function( $stream ) { return ! empty( $stream['one_click'] ); } ) ) ),
            ],
            'reply' => $reply,
            'provider_events' => [
                'configured' => $provider_events_configured,
                'enabled' => $provider_events_enabled,
            ],
            'diagnostic_summary' => [
                'app_readiness' => empty( $warnings['app_readiness'] ),
                'submission_transport' => empty( $warnings['submission_transport'] ),
                'inbound_reply' => empty( $warnings['inbound_reply'] ),
                'authentication_dns' => empty( $warnings['authentication_dns'] ),
                'inbox_placement' => empty( $warnings['inbox_placement'] ),
            ],
        ];
    }

    private function print_report( $report ) {
        if ( class_exists( 'WP_CLI' ) && method_exists( 'WP_CLI', 'line' ) ) {
            WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
        }
    }

    /**
     * Show what keeps mail from one address. With --lift, a bounce or a complaint is lifted, for a
     * person who says that the address works. An unsubscribe or a pause is shown and stays.
     */
    public function blocked( $args, $assoc_args ) {
        unset( $args );
        $email = (string) ( $assoc_args['email'] ?? '' );
        if ( '' === IARF_Email_Suppression_Repository::hash_email( $email ) ) WP_CLI::error( 'Give one valid address: --email=<address>.' );
        $repository = $this->suppressions ?? new IARF_Email_Suppression_Repository();
        $rows = $repository->active_for_hash( IARF_Email_Suppression_Repository::hash_email( $email ) );
        if ( null === $rows ) WP_CLI::error( 'Email suppression storage could not be read. Nothing was changed.' );
        $this->print_report( array_map( static function( $row ) {
            return [ 'reason' => $row['reason'], 'scope' => $row['scope'], 'since' => $row['active_at'] ];
        }, $rows ) );
        if ( ! filter_var( $assoc_args['lift'] ?? false, FILTER_VALIDATE_BOOLEAN ) ) {
            WP_CLI::success( sprintf( '%d active record(s) for this address. Nothing was changed.', count( $rows ) ) );
            return;
        }
        $lifted = $repository->lift_delivery_blocks( $email );
        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'email_delivery_block_lifted', [
                'actor_id' => (int) get_current_user_id(),
                'result' => null === $lifted ? 'failed' : 'updated',
                'item_count' => count( $lifted ?? [] ),
            ] );
        }
        if ( null === $lifted ) WP_CLI::error( 'Email suppression storage could not be written. Look again without --lift.' );
        WP_CLI::success( sprintf( '%d delivery block(s) lifted; %d record(s) stay, which only the person can change.', count( $lifted ), count( $rows ) - count( $lifted ) ) );
    }

    /**
     * Attribute the one-click unsubscribes recorded before the account was
     * known to the account that owns their address now. Counts only unless
     * --apply is given.
     */
    public function owners( $args, $assoc_args ) {
        unset( $args );
        $repository = new IARF_Email_Suppression_Repository();
        if ( ! $repository->is_available() ) {
            if ( class_exists( 'WP_CLI' ) ) WP_CLI::error( 'Email suppression storage is not ready. Nothing was changed.' );
            return;
        }
        $accounts = [];
        foreach ( get_users( [ 'fields' => [ 'ID', 'user_email' ], 'number' => -1 ] ) as $user ) {
            $accounts[ (int) $user->ID ] = (string) $user->user_email;
        }
        $apply = ! empty( $assoc_args['apply'] );
        $report = $repository->attribute_unowned_unsubscribes( $accounts, $apply );
        if ( null === $report ) {
            if ( class_exists( 'WP_CLI' ) ) WP_CLI::error( 'Email suppression storage could not be read. Nothing was changed.' );
            return;
        }
        if ( class_exists( 'WP_CLI' ) ) {
            WP_CLI::success( sprintf(
                '%d unsubscribe(s) recorded without an account match a member address; %d attributed.%s',
                $report['matched'],
                $report['updated'],
                $apply ? '' : ' Counting only: pass --apply to attribute them.'
            ) );
        }
    }

    private static function wp_mail_smtp_detected() {
        return defined( 'WPMS_PLUGIN_VER' ) || class_exists( 'WPMailSMTP\\Core' ) || class_exists( 'WPMailSMTP\\WPMS' );
    }
}

final class IARF_Email_Migration_CLI_Command {
    public function preflight( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = IARF_Email_Schema::inspect();
        $report['operation'] = 'preflight';
        $report['read_only'] = true;
        $report['destructive_sql'] = false;
        $report['planned_action'] = 'Additive dbDelta schema installation only if explicitly applied.';
        $this->print_report( $report );
        if ( class_exists( 'WP_CLI' ) ) WP_CLI::success( 'Email migration preflight completed without changing data.' );
    }

    public function apply( $args, $assoc_args ) {
        unset( $args );
        $confirmed = filter_var( $assoc_args['yes'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) === true;
        if ( ! $confirmed ) WP_CLI::error( 'Refusing to run email schema DDL without the explicit --yes flag.' );
        $installed = IARF_Email_Schema::apply();
        $report = IARF_Email_Schema::inspect();
        $report['operation'] = 'apply';
        $report['read_only'] = false;
        $report['additive_only'] = true;
        $report['installer_result'] = (bool) $installed;
        $this->print_report( $report );
        if ( ! $installed || empty( $report['schema_ready'] ) ) WP_CLI::error( 'Email schema installation or verification failed.' );
        WP_CLI::success( 'Email schema is ready. No tables, columns, or rows were deleted or renamed.' );
    }

    public function verify( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = IARF_Email_Schema::inspect();
        $report['operation'] = 'verify';
        $report['read_only'] = true;
        $report['destructive_sql'] = false;
        $this->print_report( $report );
        if ( empty( $report['schema_ready'] ) ) WP_CLI::error( 'Email schema verification failed.' );
        WP_CLI::success( 'Email schema verification passed without changing data.' );
    }

    private function print_report( $report ) {
        if ( class_exists( 'WP_CLI' ) && method_exists( 'WP_CLI', 'line' ) ) {
            WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
        }
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
    WP_CLI::add_command( 'iarf-email', 'IARF_Email_CLI_Command' );
    WP_CLI::add_command( 'iarf-email migration', 'IARF_Email_Migration_CLI_Command' );
}
