<?php

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Admin_Command_Context {
    private $actor_id;
    private $source;
    private $nonce_verified;
    private $idempotency_key;
    private $capability_checker;

    public function __construct(
        $actor_id,
        $source,
        $nonce_verified,
        $idempotency_key,
        $capability_checker
    ) {
        $this->actor_id = (int) $actor_id;
        $this->source = preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $source ) );
        $this->nonce_verified = (bool) $nonce_verified;
        $this->idempotency_key = trim( (string) $idempotency_key );
        $this->capability_checker = is_callable( $capability_checker )
            ? $capability_checker
            : static fn() => false;
    }

    public function actor_id() { return $this->actor_id; }
    public function source() { return $this->source; }
    public function nonce_verified() { return $this->nonce_verified; }
    public function idempotency_key() { return $this->idempotency_key; }
    public function can( $capability ) {
        return (bool) call_user_func( $this->capability_checker, (string) $capability );
    }
}

final class IARF_Admin_Command_Definition {
    private $name;
    private $capability;
    private $validate;
    private $preview;
    private $execute;
    private $destructive;
    private $idempotent;
    private $transactional;

    public function __construct( $name, array $options ) {
        $name = preg_replace( '/[^a-zA-Z0-9_.:-]/', '', (string) $name );
        if (
            $name === ''
            || ! isset( $options['validate'], $options['execute'] )
            || ! is_callable( $options['validate'] )
            || ! is_callable( $options['execute'] )
        ) {
            throw new InvalidArgumentException( 'Invalid administrative command definition.' );
        }
        $this->name = $name;
        $this->capability = (string) ( $options['capability'] ?? 'manage_options' );
        $this->validate = $options['validate'];
        $this->preview = isset( $options['preview'] ) && is_callable( $options['preview'] )
            ? $options['preview']
            : static fn( array $payload ) => [ 'payload' => $payload ];
        $this->execute = $options['execute'];
        $this->destructive = isset( $options['destructive'] ) && is_callable( $options['destructive'] )
            ? $options['destructive']
            : ! empty( $options['destructive'] );
        $this->idempotent = ! array_key_exists( 'idempotent', $options ) || (bool) $options['idempotent'];
        $this->transactional = ! empty( $options['transactional'] );
    }

    public function name() { return $this->name; }
    public function capability() { return $this->capability; }
    public function destructive( array $payload = [] ) {
        return is_callable( $this->destructive )
            ? (bool) call_user_func( $this->destructive, $payload )
            : (bool) $this->destructive;
    }
    public function idempotent() { return $this->idempotent; }
    public function transactional() { return $this->transactional; }
    public function validate( array $payload ) { return call_user_func( $this->validate, $payload ); }
    public function preview( array $payload ) { return call_user_func( $this->preview, $payload ); }
    public function execute( array $payload, IARF_Admin_Command_Context $context ) {
        return call_user_func( $this->execute, $payload, $context );
    }
}

/**
 * Short-lived, payload-bound and one-shot destructive confirmation.
 */
final class IARF_Admin_Command_Confirmation {
    private $secret;
    private $clock;
    private $claim;
    private $random;

    public function __construct( $secret, $clock = null, $claim = null, $random = null ) {
        $this->secret = is_callable( $secret ) ? $secret : static fn() => (string) $secret;
        $this->clock = is_callable( $clock ) ? $clock : static fn() => time();
        $this->claim = is_callable( $claim ) ? $claim : static function( $nonce, $ttl ) {
            return function_exists( 'iarf_claim_replay_nonce' )
                && iarf_claim_replay_nonce( 'admin_confirmation', $nonce, $ttl );
        };
        $this->random = is_callable( $random ) ? $random : static fn( $bytes ) => random_bytes( $bytes );
    }

    public static function wordpress_default() {
        return new self( static function() {
            return function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : '';
        } );
    }

    public function issue( $command, $actor_id, $payload_hash, $ttl = 600 ) {
        $secret = (string) call_user_func( $this->secret );
        if ( strlen( $secret ) < 32 ) {
            return new WP_Error(
                'admin_confirmation_unavailable',
                'Administrative confirmation is unavailable.',
                [ 'status' => 503 ]
            );
        }
        $ttl = max( 60, min( 900, (int) $ttl ) );
        $expires = (int) call_user_func( $this->clock ) + $ttl;
        try {
            $bytes = call_user_func( $this->random, 16 );
        } catch ( Throwable $error ) {
            $bytes = '';
        }
        if ( ! is_string( $bytes ) || strlen( $bytes ) !== 16 ) {
            return new WP_Error(
                'admin_confirmation_unavailable',
                'Administrative confirmation is unavailable.',
                [ 'status' => 503 ]
            );
        }
        $nonce = bin2hex( $bytes );
        $signature = hash_hmac(
            'sha256',
            $this->payload( $command, $actor_id, $payload_hash, $expires, $nonce ),
            $secret
        );
        return $expires . '.' . $nonce . '.' . $signature;
    }

    public function verify( $token, $command, $actor_id, $payload_hash ) {
        if ( ! preg_match(
            '/^(\d{10})\.([a-f0-9]{32})\.([a-f0-9]{64})$/',
            (string) $token,
            $matches
        ) ) {
            return new WP_Error(
                'admin_command_confirmation_required',
                'A valid destructive-action confirmation is required.',
                [ 'status' => 409 ]
            );
        }
        $now = (int) call_user_func( $this->clock );
        $expires = (int) $matches[1];
        $secret = (string) call_user_func( $this->secret );
        if (
            strlen( $secret ) < 32
            || $expires <= $now
            || $expires > $now + 900
        ) {
            return new WP_Error(
                'admin_command_confirmation_expired',
                'The destructive-action confirmation has expired.',
                [ 'status' => 409 ]
            );
        }
        $expected = hash_hmac(
            'sha256',
            $this->payload( $command, $actor_id, $payload_hash, $expires, $matches[2] ),
            $secret
        );
        if ( ! hash_equals( $expected, $matches[3] ) ) {
            return new WP_Error(
                'admin_command_confirmation_required',
                'A valid destructive-action confirmation is required.',
                [ 'status' => 409 ]
            );
        }
        return [
            'nonce' => $matches[2],
            'ttl'   => max( 60, $expires - $now ),
        ];
    }

    public function consume( array $verified ) {
        $nonce = (string) ( $verified['nonce'] ?? '' );
        $ttl = (int) ( $verified['ttl'] ?? 0 );
        return $nonce !== '' && (bool) call_user_func( $this->claim, $nonce, $ttl );
    }

    private function payload( $command, $actor_id, $payload_hash, $expires, $nonce ) {
        return implode( "\n", [
            'IARF-ADMIN-CONFIRM-V1',
            (string) $command,
            (string) (int) $actor_id,
            (string) $payload_hash,
            (string) (int) $expires,
            (string) $nonce,
        ] );
    }
}

/**
 * Typed administrative mutation boundary with capability, CSRF,
 * confirmation, idempotency, transaction, validation and audit policy.
 */
final class IARF_Admin_Command_Bus {
    private $events;
    private $confirmation;
    private $transactions;
    private $commands = [];

    public function __construct(
        IARF_Webhook_Event_Store $events,
        IARF_Admin_Command_Confirmation $confirmation,
        ?IARF_Webhook_Transaction_Boundary $transactions = null
    ) {
        $this->events = $events;
        $this->confirmation = $confirmation;
        $this->transactions = $transactions ?: new IARF_Null_Webhook_Transaction_Boundary();
    }

    public function register( IARF_Admin_Command_Definition $definition ) {
        if ( isset( $this->commands[ $definition->name() ] ) ) {
            throw new LogicException( 'Administrative command is already registered.' );
        }
        $this->commands[ $definition->name() ] = $definition;
        return $this;
    }

    public function has( $name ) {
        return isset( $this->commands[ (string) $name ] );
    }

    public function preview( $name, array $payload, IARF_Admin_Command_Context $context ) {
        $definition = $this->authorize( $name, $context );
        if ( is_wp_error( $definition ) ) return $definition;
        [ $payload ] = $this->strip_reserved( $payload );
        $payload = $definition->validate( $payload );
        if ( is_wp_error( $payload ) ) return $payload;
        if ( ! is_array( $payload ) ) return $this->error( 'invalid_command_payload', 400 );

        $preview = $definition->preview( $payload );
        if ( is_wp_error( $preview ) ) return $preview;
        if ( ! is_array( $preview ) ) return $this->error( 'admin_command_preview_failed', 500 );

        $result = [
            'command' => $definition->name(),
            'preview' => $preview,
        ];
        if ( $definition->destructive( $payload ) ) {
            $token = $this->confirmation->issue(
                $definition->name(),
                $context->actor_id(),
                $this->payload_hash( $payload )
            );
            if ( is_wp_error( $token ) ) return $token;
            $result['confirmation_token'] = $token;
        }
        return $result;
    }

    public function execute( $name, array $payload, IARF_Admin_Command_Context $context ) {
        $definition = $this->authorize( $name, $context );
        if ( is_wp_error( $definition ) ) return $definition;
        [ $payload, $confirmation_token ] = $this->strip_reserved( $payload );
        $payload = $definition->validate( $payload );
        if ( is_wp_error( $payload ) ) return $payload;
        if ( ! is_array( $payload ) ) return $this->error( 'invalid_command_payload', 400 );
        $payload_hash = $this->payload_hash( $payload );

        $verified_confirmation = null;
        if ( $definition->destructive( $payload ) ) {
            if ( $confirmation_token === '' ) {
                return $this->error( 'admin_command_confirmation_required', 409 );
            }
            $verified_confirmation = $this->confirmation->verify(
                $confirmation_token,
                $definition->name(),
                $context->actor_id(),
                $payload_hash
            );
            if ( is_wp_error( $verified_confirmation ) ) return $verified_confirmation;
        }

        $idempotency_key = $context->idempotency_key();
        if (
            $definition->idempotent()
            && ! preg_match( '/^[A-Za-z0-9_.:-]{16,128}$/', $idempotency_key )
        ) {
            return $this->error( 'admin_command_idempotency_required', 400 );
        }
        if ( ! $definition->idempotent() ) {
            $idempotency_key = 'one-shot-' . bin2hex( random_bytes( 16 ) );
        }

        $claim = $this->events->claim(
            'admin_command',
            implode( '|', [ $context->actor_id(), $definition->name(), $idempotency_key ] ),
            $definition->name(),
            (string) $context->actor_id(),
            $payload_hash
        );
        if ( is_wp_error( $claim ) ) return $claim;
        if ( $claim->is_idempotent() ) return $claim->result();

        if (
            is_array( $verified_confirmation )
            && ! $this->confirmation->consume( $verified_confirmation )
        ) {
            $this->events->release( $claim );
            return $this->error( 'admin_command_confirmation_used', 409 );
        }

        $transaction_started = false;
        if ( $definition->transactional() ) {
            $transaction_started = (bool) $this->transactions->begin();
            if ( ! $transaction_started ) {
                $this->events->release( $claim );
                return $this->error( 'admin_command_unavailable', 503 );
            }
        }

        try {
            $result = $definition->execute( $payload, $context );
            if ( is_wp_error( $result ) ) {
                if ( $transaction_started ) $this->transactions->rollback();
                $data = method_exists( $result, 'get_error_data' ) ? $result->get_error_data() : [];
                $status = is_array( $data ) ? (int) ( $data['status'] ?? 500 ) : 500;
                if ( $status >= 400 && $status < 500 ) {
                    if ( ! $this->events->reject( $claim, $result ) ) {
                        $this->events->release( $claim );
                    }
                } else {
                    $this->events->release( $claim );
                }
                $this->audit( $definition, $context, 'rejected' );
                return $result;
            }
            if ( ! is_array( $result ) ) {
                throw new RuntimeException( 'Administrative command handlers must return an array or WP_Error.' );
            }
            if ( ! $this->events->complete( $claim, $result ) ) {
                throw new RuntimeException( 'Administrative command result could not be persisted.' );
            }
            if ( $transaction_started && ! $this->transactions->commit() ) {
                throw new RuntimeException( 'Administrative command transaction could not commit.' );
            }
        } catch ( Throwable $error ) {
            if ( $transaction_started ) $this->transactions->rollback();
            $this->events->release( $claim );
            $this->audit( $definition, $context, 'failed' );
            return $this->error( 'admin_command_failed', 500 );
        }

        $this->audit( $definition, $context, 'success' );
        return $result;
    }

    private function authorize( $name, IARF_Admin_Command_Context $context ) {
        $definition = $this->commands[ (string) $name ] ?? null;
        if ( ! $definition instanceof IARF_Admin_Command_Definition ) {
            return $this->error( 'admin_command_unknown', 404 );
        }
        if ( $context->actor_id() <= 0 || ! $context->can( $definition->capability() ) ) {
            return $this->error( 'admin_command_forbidden', 403 );
        }
        if ( ! $context->nonce_verified() ) {
            return $this->error( 'admin_command_nonce_required', 403 );
        }
        return $definition;
    }

    private function strip_reserved( array $payload ) {
        $confirmation = isset( $payload['_confirmation_token'] )
            ? (string) $payload['_confirmation_token']
            : '';
        unset( $payload['_confirmation_token'] );
        return [ $payload, $confirmation ];
    }

    private function payload_hash( array $payload ) {
        $canonical = $this->canonicalize( $payload );
        $encoded = function_exists( 'wp_json_encode' )
            ? wp_json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
            : json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        return hash( 'sha256', is_string( $encoded ) ? $encoded : '' );
    }

    private function canonicalize( array $value ) {
        if ( ! array_is_list( $value ) ) ksort( $value, SORT_STRING );
        foreach ( $value as $key => $item ) {
            if ( is_array( $item ) ) $value[ $key ] = $this->canonicalize( $item );
        }
        return $value;
    }

    private function audit(
        IARF_Admin_Command_Definition $definition,
        IARF_Admin_Command_Context $context,
        $result
    ) {
        if ( ! function_exists( 'iarf_security_audit_event' ) ) return;
        iarf_security_audit_event( 'admin_command', [
            'actor_id' => $context->actor_id(),
            'source'   => $context->source(),
            'command'  => $definition->name(),
            'result'   => (string) $result,
        ] );
    }

    private function error( $code, $status ) {
        $messages = [
            'admin_command_unknown'               => 'The administrative command is not registered.',
            'admin_command_forbidden'             => 'You are not allowed to run this command.',
            'admin_command_nonce_required'        => 'A valid administrative request nonce is required.',
            'admin_command_idempotency_required'  => 'A valid idempotency key is required.',
            'admin_command_confirmation_required' => 'Preview and confirm this destructive command before applying it.',
            'admin_command_confirmation_used'     => 'This destructive-action confirmation has already been used.',
            'invalid_command_payload'             => 'The administrative command payload is invalid.',
            'admin_command_preview_failed'        => 'The command preview could not be produced.',
            'admin_command_unavailable'           => 'The administrative command service is unavailable.',
            'admin_command_failed'                => 'The administrative command could not be completed.',
        ];
        return new WP_Error(
            $code,
            $messages[ $code ] ?? 'The administrative command could not be completed.',
            [ 'status' => (int) $status ]
        );
    }
}
