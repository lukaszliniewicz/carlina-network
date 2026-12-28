<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Closed action vocabulary used by the authorization kernel.
 */
final class IARF_Policy_Action {
    public const VIEW = 'view';
    public const LIST = 'list';
    public const CREATE = 'create';
    public const EDIT = 'edit';
    public const DELETE = 'delete';
    public const MODERATE = 'moderate';
    public const JOIN = 'join';
    public const REACT = 'react';
    public const MANAGE = 'manage';

    public static function all() {
        return [
            self::VIEW,
            self::LIST,
            self::CREATE,
            self::EDIT,
            self::DELETE,
            self::MODERATE,
            self::JOIN,
            self::REACT,
            self::MANAGE,
        ];
    }

    public static function normalize( $action ) {
        $action = strtolower( trim( (string) $action ) );
        return in_array( $action, self::all(), true ) ? $action : '';
    }

    public static function is_read( $action ) {
        return in_array( self::normalize( $action ), [ self::VIEW, self::LIST ], true );
    }
}
