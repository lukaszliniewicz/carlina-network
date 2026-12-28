<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Canonical resource identity and pre-resolved policy facts.
 */
final class IARF_Resource_Reference {
    private $type;
    private $id;
    private $attributes;

    public function __construct( $type, $id = 0, array $attributes = [] ) {
        $type = strtolower( preg_replace( '/[^a-z0-9_.-]/', '', (string) $type ) );
        $this->type = $type !== '' ? $type : 'unknown';
        $this->id = max( 0, (int) $id );
        $this->attributes = $attributes;
    }

    public function type() {
        return $this->type;
    }

    public function id() {
        return $this->id;
    }

    public function attribute( $name, $default = null ) {
        $name = (string) $name;
        return array_key_exists( $name, $this->attributes ) ? $this->attributes[ $name ] : $default;
    }

    public function int_attribute( $name ) {
        return max( 0, (int) $this->attribute( $name, 0 ) );
    }

    public function bool_attribute( $name ) {
        return (bool) $this->attribute( $name, false );
    }

    public function with_attribute( $name, $value ) {
        $attributes = $this->attributes;
        $attributes[ (string) $name ] = $value;
        return new self( $this->type, $this->id, $attributes );
    }
}
