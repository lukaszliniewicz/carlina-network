<?php
/**
 * Provider contract for Network ecosystem search.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

interface IARF_Search_Provider {
    /**
     * Return an authorized descriptor, or null when unavailable/ineligible.
     */
    public function descriptor( IARF_Search_Access_Context $context, $scope, $group = null );

    /**
     * Return canonical result arrays. Exceptions are isolated by the service.
     */
    public function search( IARF_Search_Query $query, IARF_Search_Access_Context $context, $group = null );
}
