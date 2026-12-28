<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Normalized result of submission to a mail transport. */
class IARF_Email_Transport_Result {
    private $success;
    private $code;
    private $message;
    private $provider_message_id;
    private $metadata;
    private $skipped;

    public function __construct( $success, $code = '', $message = '', $provider_message_id = '', $metadata = [], $skipped = false ) {
        $this->success = (bool) $success;
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->provider_message_id = (string) $provider_message_id;
        $this->metadata = is_array( $metadata ) ? $metadata : [];
        $this->skipped = (bool) $skipped;
    }

    public static function accepted( $metadata = [] ) {
        return new self( true, 'accepted', '', '', $metadata );
    }

    public static function failed( $code, $message, $metadata = [] ) {
        return new self( false, $code, $message, '', $metadata );
    }

    public static function skipped( $reason = 'suppressed', $metadata = [] ) {
        return new self( true, 'skipped', (string) $reason, '', array_merge( [ 'reason' => (string) $reason ], (array) $metadata ), true );
    }

    public function is_success() { return $this->success; }
    public function is_failure() { return ! $this->success; }
    public function is_skipped() { return $this->skipped; }
    public function is_retryable() { return ! empty( $this->metadata['retryable'] ); }
    public function code() { return $this->code; }
    public function message() { return $this->message; }
    public function provider_message_id() { return $this->provider_message_id; }
    public function metadata() { return $this->metadata; }
    public function to_bool() { return $this->success; }

    public function to_array() {
        return [
            'success' => $this->success,
            'code' => $this->code,
            'message' => $this->message,
            'provider_message_id' => $this->provider_message_id,
            'metadata' => $this->metadata,
            'skipped' => $this->skipped,
        ];
    }
}
