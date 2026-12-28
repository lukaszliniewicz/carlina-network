<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Search_Provider_Group_Documents extends IARF_Search_Provider_Drive {
    protected $key = 'documents';
    protected $order = 70;
    protected $scopes = [ 'group' ];
    protected $default_enabled = true;

    protected function display_label( $scope ) {
        unset( $scope );
        return _x( 'Group documents', 'search source', 'iarf-network' );
    }

    protected function is_available( IARF_Search_Access_Context $context, $scope, $group ) {
        unset( $context, $scope );
        if ( ! $group || ! class_exists( 'IARF_GDrive_Service' ) ) return false;
        $enabled = groups_get_groupmeta( (int) $group->id, 'iarf_docs_enabled', true );
        $service = new IARF_GDrive_Service();
        return IARF_Group_Service::documents_switched_on( $enabled )
            && $service->is_active()
            && ! empty( $service->get_group_folders( (int) $group->id ) );
    }

    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null ) {
        unset( $context );
        if ( ! $group ) return [];
        $service = new IARF_GDrive_Service();
        $folders = $service->get_group_folders( (int) $group->id );
        $roots = array_values( array_filter( array_map( static function( $folder ) {
            return is_array( $folder ) ? ( $folder['id'] ?? '' ) : '';
        }, (array) $folders ) ) );
        $files = method_exists( $service, 'search_within_roots' )
            ? $service->search_within_roots( $query->strongest_term(), $roots, min( 24, $query->candidate_limit() ) )
            : [];
        $this->truncated = $service->last_search_was_truncated();
        if ( is_wp_error( $files ) ) return $files;
        return $this->format_files( $files, $query );
    }
}
