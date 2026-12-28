<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Deterministic, sandbox-friendly HTML certificate renderer. */
final class IARF_LMS_Certificate_Renderer {
    /**
     * Smaller type and margins on a narrow screen, where the certificate's own sizes run out of its frame. It follows
     * the template's styles, which are stored with each template, so issued certificates have it too. Print keeps its sizes.
     */
    private const NARROW_SCREEN_STYLES = '@media screen and (max-width:640px){.certificate{margin:12px auto;padding:32px 18px;border-width:6px;min-height:0}.certificate h1{font-size:30px;margin:10px 0 22px}.certificate h2{font-size:26px;margin:14px 0}.certificate h3{font-size:21px}.certificate h2,.certificate h3,.certificate p{overflow-wrap:anywhere}}';

    public static function default_template() {
        return [
            'title' => iarf_network_certificate_title(),
            'template_html' => '<main class="certificate"><header class="certificate-brand">{{issuer_logo}}</header><p class="eyebrow">{{credential_label}}</p><h1>Certificate of {{credential_label}}</h1><p class="lead">This certifies that</p><h2>{{recipient_name}}</h2><p>has successfully met the published criteria for</p><h3>{{course_title}}</h3><p class="date">Issued {{issued_date}}</p>{{signature_block}}<p class="issuer">{{issuer_name}}</p><p class="verification">Verify: {{verification_url}}</p></main>',
            'template_styles' => '.certificate{box-sizing:border-box;max-width:960px;min-height:680px;margin:32px auto;padding:56px 72px 48px;border:10px double #174a78;text-align:center;font-family:Georgia,serif;color:#16324a;background:#fff}.certificate-brand{min-height:0}.certificate-logo{display:block;max-width:190px;max-height:82px;width:auto;height:auto;margin:0 auto 20px;object-fit:contain}.eyebrow{font:600 13px/1.4 Arial,sans-serif;letter-spacing:.18em;text-transform:uppercase;color:#2674b8}.certificate h1{font-size:48px;margin:12px 0 34px}.lead{font:18px Arial,sans-serif;color:#536779}.certificate h2{font-size:40px;color:#174a78;margin:18px}.certificate h3{font-size:28px}.date,.issuer,.verification{font:15px Arial,sans-serif}.certificate-signature{min-height:0;margin:30px auto 12px}.certificate-signature-image{display:block;max-width:210px;max-height:76px;width:auto;height:auto;margin:0 auto 4px;object-fit:contain}.certificate-signatory{margin:0;font:600 15px Arial,sans-serif;color:#16324a}.verification{margin-top:30px;color:#536779}@media print{body{margin:0}.certificate{margin:0 auto;box-shadow:none}}',
            'locale' => 'en',
            'issuer_snapshot' => [
                'name' => iarf_network_organisation_name(),
                'website' => home_url( '/' ),
                'recipient_display' => 'full_name',
                'validity_days' => 0,
                'logo' => [ 'attachment_id' => 0, 'url' => '', 'alt' => '' ],
                'signature' => [ 'attachment_id' => 0, 'url' => '', 'alt' => '' ],
                'signatory_name' => '',
            ],
        ];
    }

    public static function render( array $template, array $award ) {
        $evidence = (array) ( $award['evidence_snapshot'] ?? [] );
        $issuer = (array) ( $evidence['issuer'] ?? $template['issuer_snapshot'] ?? [] );
        $logo = (array) ( $issuer['logo'] ?? [] );
        $signature = (array) ( $issuer['signature'] ?? [] );
        $logo_url = esc_url( (string) ( $logo['url'] ?? '' ) );
        $signature_url = esc_url( (string) ( $signature['url'] ?? '' ) );
        $signatory_name = (string) ( $issuer['signatory_name'] ?? '' );
        $verification_url = home_url( '/certificate/' . rawurlencode( (string) $award['public_code'] ) . '/' );
        $tokens = [
            '{{recipient_name}}' => (string) $award['recipient_name_snapshot'],
            '{{course_title}}' => (string) $award['course_title_snapshot'],
            '{{credential_label}}' => ucfirst( (string) $award['credential_mode'] ),
            '{{credential_mode}}' => ucfirst( (string) $award['credential_mode'] ),
            '{{issued_date}}' => mysql2date( get_option( 'date_format' ), get_date_from_gmt( (string) $award['issued_at'] ), true ),
            '{{issuer_name}}' => (string) ( $issuer['name'] ?? iarf_network_short_name() ),
            '{{issuer_website}}' => (string) ( $issuer['website'] ?? '' ),
            '{{issuer_logo_url}}' => $logo_url,
            '{{issuer_signature_url}}' => $signature_url,
            '{{signatory_name}}' => $signatory_name,
            '{{verification_url}}' => $verification_url,
            '{{public_code}}' => (string) $award['public_code'],
            '{{verification_code}}' => (string) $award['public_code'],
        ];
        $html = strtr( (string) $template['template_html'], array_map( 'esc_html', $tokens ) );
        $logo_markup = $logo_url
            ? '<img class="certificate-logo" src="' . esc_url( $logo_url ) . '" alt="' . esc_attr( (string) ( $logo['alt'] ?? $issuer['name'] ?? '' ) ) . '">'
            : '';
        $signature_markup = $signature_url
            ? '<img class="certificate-signature-image" src="' . esc_url( $signature_url ) . '" alt="' . esc_attr( (string) ( $signature['alt'] ?? '' ) ) . '">'
            : '';
        $signature_block = ( $signature_markup || $signatory_name )
            ? '<div class="certificate-signature">' . $signature_markup . ( $signatory_name ? '<p class="certificate-signatory">' . esc_html( $signatory_name ) . '</p>' : '' ) . '</div>'
            : '';
        $html = strtr( $html, [
            '{{issuer_logo}}' => $logo_markup,
            '{{issuer_signature}}' => $signature_markup,
            '{{signature_block}}' => $signature_block,
        ] );
        $styles = self::sanitize_styles( (string) ( $template['template_styles'] ?? '' ) );
        return '<!doctype html><html lang="' . esc_attr( (string) ( $template['locale'] ?? 'en' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( (string) $award['course_title_snapshot'] ) . ' — Certificate</title><style>' . $styles . self::NARROW_SCREEN_STYLES . '</style></head><body>' . wp_kses_post( $html ) . '</body></html>';
    }

    public static function sanitize_styles( $styles ) {
        $styles = substr( wp_strip_all_tags( (string) $styles ), 0, 20000 );
        if ( preg_match( '/(?:url\s*\(|@import|expression\s*\(|javascript:|behavior\s*:|-moz-binding)/i', $styles ) ) return '';
        return preg_replace( '/[^a-zA-Z0-9\s#.,:;{}()\-_%"\'\/]/', '', $styles );
    }
}
