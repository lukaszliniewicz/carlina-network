<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Stable, provider-neutral public brand accessor for email templates.
 *
 * Callers should use this class rather than reading the settings option. The
 * returned values are display configuration only; provider credentials never
 * enter this object.
 */
final class IARF_Email_Brand {
    const FIELDS = [
        'organisation_name',
        'legal_name',
        'postal_address',
        'logo_url',
        'support_email',
        'preference_center_url',
    ];

    public static function effective( $effective_settings = null ) {
        $brand = [];
        if ( func_num_args() > 0 ) {
            $brand = is_array( $effective_settings['brand'] ?? null ) ? $effective_settings['brand'] : [];
        } elseif ( class_exists( 'IARF_Email_Settings_Service' ) ) {
            $settings = IARF_Email_Settings_Service::effective_settings();
            $brand = is_array( $settings['brand'] ?? null ) ? $settings['brand'] : [];
        } elseif ( class_exists( 'IARF_Email_Identity_Resolver' ) ) {
            $settings = IARF_Email_Identity_Resolver::settings();
            $brand = is_array( $settings['brand'] ?? null ) ? $settings['brand'] : [];
        }

        $defaults = self::defaults();
        $values = array_merge( $defaults, $brand );
        if ( defined( 'IARF_EMAIL_BRAND_OVERRIDE' ) && is_array( constant( 'IARF_EMAIL_BRAND_OVERRIDE' ) ) ) {
            $values = array_merge( $values, constant( 'IARF_EMAIL_BRAND_OVERRIDE' ) );
        } elseif ( function_exists( 'apply_filters' ) ) {
            /**
             * Filters the organisation names, postal address, logo and support links that emails use. Return an array
             * of the values to replace; it is not applied when IARF_EMAIL_BRAND_OVERRIDE is defined as an array.
             */
            $filtered = apply_filters( 'iarf_email_brand_override', $values );
            if ( is_array( $filtered ) ) $values = array_merge( $values, $filtered );
        }

        $out = [];
        foreach ( self::FIELDS as $field ) {
            $out[ $field ] = isset( $values[ $field ] ) && is_scalar( $values[ $field ] ) ? trim( (string) $values[ $field ] ) : '';
        }
        return $out;
    }

    public static function get() {
        return self::effective();
    }

    public static function value( $key, $fallback = '' ) {
        $brand = self::effective();
        return array_key_exists( (string) $key, $brand ) && '' !== $brand[ (string) $key ]
            ? $brand[ (string) $key ]
            : (string) $fallback;
    }

    public static function organisation_name() { return self::value( 'organisation_name', 'Network' ); }
    public static function legal_name() { return self::value( 'legal_name', self::organisation_name() ); }
    public static function logo_url() { return self::value( 'logo_url' ); }
    public static function support_email() { return self::value( 'support_email' ); }
    public static function preference_center_url() { return self::value( 'preference_center_url' ); }

    /**
     * The accent colour of the e-mails' links, rules and buttons. The brand override may set `accent_colour`; a value that
     * is not a six-digit hex colour, or no value, gives the site's own colour.
     */
    public static function accent_colour(): string {
        $own    = function_exists( 'iarf_network_theme_colour' ) ? iarf_network_theme_colour() : '#1F2937';
        $values = self::defaults() + array( 'accent_colour' => $own );
        if ( defined( 'IARF_EMAIL_BRAND_OVERRIDE' ) && is_array( constant( 'IARF_EMAIL_BRAND_OVERRIDE' ) ) ) {
            $values = array_merge( $values, constant( 'IARF_EMAIL_BRAND_OVERRIDE' ) );
        } elseif ( function_exists( 'apply_filters' ) ) {
            $filtered = apply_filters( 'iarf_email_brand_override', $values );
            if ( is_array( $filtered ) ) $values = array_merge( $values, $filtered );
        }
        $colour = is_string( $values['accent_colour'] ?? null ) ? trim( $values['accent_colour'] ) : '';
        return 1 === preg_match( '/^#[0-9a-fA-F]{6}$/', $colour ) ? $colour : $own;
    }

    public static function defaults() {
        $name = function_exists( 'get_bloginfo' ) ? trim( (string) get_bloginfo( 'name' ) ) : '';
        if ( '' === $name ) $name = 'Network';
        $admin_email = function_exists( 'get_option' ) ? trim( (string) get_option( 'admin_email', '' ) ) : '';
        if ( ! class_exists( 'IARF_Email_Identity' ) || ! IARF_Email_Identity::is_valid_address( $admin_email ) ) $admin_email = '';
        $preference = function_exists( 'home_url' )
            ? rtrim( (string) home_url(), '/' ) . '/network/members/me/settings/notifications'
            : '';
        return [
            'organisation_name' => $name,
            'legal_name' => $name,
            'postal_address' => '',
            'logo_url' => '',
            'support_email' => $admin_email,
            'preference_center_url' => $preference,
        ];
    }
}
