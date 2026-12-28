<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/services/class-group-slug-visibility.php';
require_once __DIR__ . '/services/class-member-type-labels.php';

/**
 * Register Custom Member Types and Group Types from Options
 */
add_action( 'bp_register_member_types', function() {
    $types = get_option( 'iarf_member_types', [] );
    foreach ( $types as $slug => $data ) {
        bp_register_member_type( $slug, [
            'labels' => [
                'name' => $data['name'],
                'singular_name' => $data['singular_name']
            ],
            'has_directory' => false,
            'show_in_list'  => true,
            'show_label'    => isset($data['show_label']) ? $data['show_label'] : false
        ] );
    }
}, 100 );

add_action( 'bp_groups_register_group_types', function() {
    // 1. Register 'Archived' system type
    bp_groups_register_group_type( 'archived', [
        'labels' => ['name' => 'Archived', 'singular_name' => 'Archived'],
        'show_in_list' => false,
        'show_in_create_screen' => false
    ] );

    // 2. Register managed subgroup type
    bp_groups_register_group_type( 'subgroup', [
        'labels' => ['name' => 'Subgroups', 'singular_name' => 'Subgroup'],
        'show_in_list' => true,
        'show_in_create_screen' => false
    ] );

    // 3. Register Custom Types
    $types = get_option( 'iarf_group_types', [] );
    foreach ( $types as $slug => $data ) {
        if ( in_array( $slug, [ 'archived', 'subgroup' ], true ) ) continue;
        bp_groups_register_group_type( $slug, [
            'labels' => [
                'name' => $data['name'],
                'singular_name' => $data['singular_name']
            ],
            'has_directory' => $slug,
            'show_in_create_screen' => true,
            'show_in_list' => true
        ] );
    }
}, 100 );

/**
 * Filter Group Directory to exclude 'archived' groups by default
 * and ensure slug parameter is handled correctly for BP 14.0+
 */
add_filter( 'bp_rest_groups_get_items_query_args', function( $args, $request ) {
    // 1. Slug handling (Headless Support)
    // If slug is provided as a string, ensure it's passed correctly to BP_Groups_Group::get()
    $slug = $request->get_param('slug');
    if ( ! empty($slug) ) {
        $args['slug'] = (array) $slug;
    }

    // 2. Hidden groups
    // A hidden group opens by its address only for people who may know it exists.
    if ( ! empty($args['slug']) ) {
        $args = IARF_Group_Slug_Visibility::prepare( $args );
    }

    // 3. Archived Filter
    // An archived group opens by its address; the lists leave it out unless a type is asked for.
    if ( empty( $args['slug'] ) && empty( $args['group_type'] ) && empty( $args['group_type__in'] ) ) {
        $existing_not_in = isset($args['group_type__not_in']) ? (array)$args['group_type__not_in'] : [];
        $existing_not_in[] = 'archived';
        $args['group_type__not_in'] = $existing_not_in;
    }
    return $args;
}, 20, 2 );

/**
 * Inject Member Types (with 'show_label' check) into REST Response
 */
add_filter( 'bp_rest_members_prepare_value', function( $response, $request, $item ) {
    $data = $response->get_data();
    $user_id = isset($data['id']) ? $data['id'] : 0;

    if ( $user_id ) {
        $data['member_types_display'] = IARF_Member_Type_Labels::for_member( (int) $data['id'] );
    }

    $response->set_data($data);
    return $response;
}, 20, 3 );

/**
 * Inject Group Types into REST Response
 */
add_filter( 'bp_rest_groups_prepare_value', function( $response, $request, $group ) {
    $data = $response->get_data();
    $group_id = isset($data['id']) ? $data['id'] : 0;
    
    if ( $group_id ) {
        $types = bp_groups_get_group_type( $group_id, false );
        $display_labels = [];
        $is_archived = false;

        if ( is_array( $types ) ) {
            foreach ( $types as $slug ) {
                if ( $slug === 'archived' ) $is_archived = true;
                
                $obj = bp_groups_get_group_type_object( $slug );
                if ( $obj && $slug !== 'archived' ) {
                    $display_labels[] = $obj->labels['singular_name'];
                }
            }
        }
        
        $data['group_types_display'] = $display_labels;
        $data['is_archived'] = $is_archived;
    }
    
    $response->set_data($data);
    return $response;
}, 20, 3 );
