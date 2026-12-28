<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Privacy-safe result of one deterministic policy decision.
 */
final class IARF_Policy_Decision {
    private $allowed;
    private $reason;
    private $data_class;
    private $projection;
    private $cache_policy;
    private $policy_version;

    private function __construct(
        $allowed,
        $reason,
        $data_class,
        $projection,
        $cache_policy,
        $policy_version
    ) {
        $this->allowed = (bool) $allowed;
        $this->reason = (string) $reason;
        $this->data_class = (string) $data_class;
        $this->projection = (string) $projection;
        $this->cache_policy = (string) $cache_policy;
        $this->policy_version = (string) $policy_version;
    }

    public static function allow( $reason, $data_class, $projection, $cache_policy, $policy_version ) {
        return new self( true, $reason, $data_class, $projection, $cache_policy, $policy_version );
    }

    public static function deny( $reason, $policy_version ) {
        return new self( false, $reason, 'private', 'none', 'no-store', $policy_version );
    }

    public function is_allowed() {
        return $this->allowed;
    }

    public function reason() {
        return $this->reason;
    }

    public function data_class() {
        return $this->data_class;
    }

    public function projection() {
        return $this->projection;
    }

    public function cache_policy() {
        return $this->cache_policy;
    }

    public function policy_version() {
        return $this->policy_version;
    }

    public function to_array() {
        return [
            'allowed'        => $this->allowed,
            'reason'         => $this->reason,
            'data_class'     => $this->data_class,
            'projection'     => $this->projection,
            'cache_policy'   => $this->cache_policy,
            'policy_version' => $this->policy_version,
        ];
    }
}
