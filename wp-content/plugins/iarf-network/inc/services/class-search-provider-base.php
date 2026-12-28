<?php
/**
 * Convenience base for first-party and ecosystem search providers.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

abstract class IARF_Search_Provider_Base implements IARF_Search_Provider {
    protected $key = '';
    protected $label = '';
    protected $result_noun = 'result';
    protected $icon = 'search';
    protected $owner = 'iarf_network';
    protected $order = 100;
    protected $scopes = [ 'global' ];
    protected $audience = 'public';
    protected $default_enabled = true;
    protected $execution = 'local';

    public function descriptor( IARF_Search_Access_Context $context, $scope, $group = null ) {
        $scope = $scope === 'group' ? 'group' : 'global';
        if ( ! in_array( $scope, $this->scopes, true ) || ! $this->is_available( $context, $scope, $group ) ) {
            return null;
        }
        if ( $this->audience === 'member' && ! $context->has_member_access() ) return null;
        if ( $this->audience === 'admin' && ! $context->is_admin() ) return null;

        return [
            'key'             => sanitize_key( $this->key ),
            'label'           => sanitize_text_field( $this->display_label( $scope ) ),
            'result_noun'     => sanitize_text_field( $this->result_noun ),
            'icon'            => sanitize_key( $this->icon ),
            'owner'           => sanitize_key( $this->owner ),
            'contract_version'=> 1,
            'order'           => (int) $this->order,
            'default_enabled' => (bool) $this->default_enabled,
            'scope'           => $scope,
            'cache'           => 'no-store',
            'execution'       => $this->execution === 'remote' ? 'remote' : 'local',
        ];
    }

    /**
     * The source's name in the search dialog, in the request's language.
     *
     * First-party providers return a literal _x() call with the context
     * 'search source', so the catalogue extractor sees every name. The
     * untranslated `$label` is only a fallback for adapters that still set
     * the property alone.
     *
     * @param string $scope 'global' or 'group'.
     * @return string
     */
    protected function display_label( $scope ) {
        unset( $scope );
        return $this->label;
    }

    protected function is_available( IARF_Search_Access_Context $context, $scope, $group ) {
        return true;
    }

    protected function result( array $values ) {
        $values['provider'] = $this->key;
        return $values;
    }
}
