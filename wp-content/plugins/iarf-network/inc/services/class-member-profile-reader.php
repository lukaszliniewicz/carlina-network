<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/profile-field-aliases.php';

require_once dirname( __DIR__ ) . '/profiles/class-profile-visibility.php';
require_once dirname( __DIR__ ) . '/profiles/class-profile-label-localiser.php';
require_once dirname( __DIR__ ) . '/directory/class-directory-configuration.php';
require_once dirname( __DIR__ ) . '/directory/class-directory-schema.php';
require_once dirname( __DIR__ ) . '/directory/class-directory-value-rules.php';
require_once dirname( __DIR__ ) . '/profiles/class-profile-link-values.php';
require_once dirname( __DIR__ ) . '/profiles/class-buddypress-field-adapter.php';
require_once dirname( __DIR__ ) . '/profiles/class-profile-books.php';
require_once dirname( __DIR__ ) . '/profiles/class-profile-cover.php';
require_once __DIR__ . '/class-member-type-labels.php';

class IARF_Member_Profile_Reader {
    private ?IARF_Profile_Manager_Module $profile_manager = null;
    private ?IARF_Profile_Label_Localiser $localiser = null;

    public function __construct( ?IARF_Profile_Manager_Module $profile_manager = null, ?IARF_Profile_Label_Localiser $localiser = null ) {
        $this->profile_manager = $profile_manager;
        $this->localiser = $localiser;
    }

    public function get_full_profile($request, bool $complete_admin_fields = false) {
        $read = fn() => $this->read_full_profile( $request, $complete_admin_fields );
        if ( class_exists( 'IARF_BuddyPress_Field_Adapter' ) ) {
            // Native field constructors attach write callbacks even during
            // reads. Scope the entire projection, including options and the
            // admin completion pass, so those callbacks cannot affect a later
            // read or write in this request.
            return IARF_BuddyPress_Field_Adapter::with_native_wordpress_setters( $read );
        }
        return $read();
    }

    private function read_full_profile($request, bool $complete_admin_fields) {
        $subject = $this->profile_subject( $request );
        if ( is_wp_error( $subject ) ) return $subject;
        [ $user_id, $user_data, $viewer_id ] = $subject;

        $view_as = $this->view_as( $request, $user_id, $viewer_id );
        if ( is_wp_error( $view_as ) ) return $view_as;
        $can_view_private = null === $view_as && $viewer_id > 0
            && ( $viewer_id === $user_id || iarf_user_is_site_administrator( $viewer_id ) );
        if (
            ! $can_view_private
            && function_exists( 'iarf_user_is_approved' )
            && ! iarf_user_is_approved( $user_id )
        ) {
            return new WP_Error( 'not_found', __( 'Member not found', 'iarf-network' ), [ 'status' => 404 ] );
        }

        $hidden_field_ids = $this->hidden_field_ids( $user_id, $viewer_id, $view_as, $can_view_private );
        $collected = $this->collect_profile_fields(
            $this->read_profile_groups( $user_id, $hidden_field_ids, $can_view_private ),
            $user_id,
            $can_view_private,
            array_fill_keys( $hidden_field_ids, true )
        );
        $projection_data = $this->project_profile_fields(
            $collected['groups'], $user_id, $viewer_id, $can_view_private, $complete_admin_fields
        );
        $formatted_groups = $this->with_safe_links( $projection_data['xprofile_groups'], $collected['values_by_id'] );
        $visible_roles = $this->visible_roles( $formatted_groups, $collected['values_by_id'] );
        $semantics_managed = $projection_data['profile_semantics_managed'];
        $visible_values = $collected['values'];

        $stored_values = $collected['values_by_id'];
        foreach ( $formatted_groups as $group ) {
            foreach ( $group['fields'] as $field ) {
                $field_id = (int) $field['id'];
                if ( ! array_key_exists( $field_id, $stored_values ) && array_key_exists( 'raw_value', $field ) ) {
                    $stored_values[ $field_id ] = $field['raw_value'];
                }
            }
        }
        $directory = $this->directory_metadata( $user_id, $formatted_groups, $stored_values );
        if ( null !== $directory ) {
            $formatted_groups = $this->with_value_is_status( $formatted_groups, $directory['value_is_status'] );
        }

        $xprofile_simple = [
            'bio'      => self::visible_value( 'bio', [ 'Bio', 'Biography', 'About Me' ], $visible_values, $visible_roles, $semantics_managed ),
            'location' => self::visible_value( 'country', [ 'Location', 'Country' ], $visible_values, $visible_roles, $semantics_managed ),
        ];
        [ $profile_email_visible, $profile_email ] = $this->profile_email_state(
            $user_id, $can_view_private, $hidden_field_ids, $visible_values, $visible_roles, $semantics_managed
        );
        $entity_links = $this->entity_links( $visible_values, $visible_roles, $semantics_managed, $viewer_id );

        [ $friendship_status, $friendship_id ] = $view_as['friendship'] ?? $this->friendship( $viewer_id, $user_id );

        $response = [
            'id' => $user_id,
            'name' => $user_data->display_name,
            'slug' => $user_data->user_nicename,
            'avatar' => $this->has_avatar( $user_id ) ? get_avatar_url( $user_id, ['size' => 300] ) : '',
            'xprofile' => $xprofile_simple,
            'xprofile_groups' => $formatted_groups,
            'friendship_status' => $friendship_status,
            'friendship_id' => $friendship_id,
            'entity_links' => $entity_links
        ];
        foreach ( [ 'profile_catalogue', 'profile_catalogue_available', 'profile_semantics_managed' ] as $metadata_key ) {
            if ( array_key_exists( $metadata_key, $projection_data ) ) $response[ $metadata_key ] = $projection_data[ $metadata_key ];
        }
        if ( $profile_email_visible ) {
            $response['profile_email'] = $profile_email;
        }
        if ( $can_view_private ) {
            $account_email = (string) $user_data->user_email;
            $response['account_email'] = $account_email;
            // Backwards compatibility for existing profile/account settings UI.
            $response['email'] = $account_email;
        }
        if ( null !== $directory ) {
            $response['member_badges'] = $directory['member_badges'];
            $response['member_types_display'] = $directory['member_types_display'];
        }
        $response['cover'] = IARF_Profile_Cover::read( $user_id, $viewer_id );
        $books = IARF_Profile_Books::read( $user_id, $view_as['relationship'] ?? IARF_Profile_Visibility::relationship( $user_id, $viewer_id ) );
        if ( null !== $books ) $response['recommended_books'] = $books;

        return rest_ensure_response( $response );
    }

    private function profile_subject( $request ) {
        $slug = $request['slug'];
        $viewer_id = (int) get_current_user_id();
        if ( $slug === 'me' ) {
            $user_id = $viewer_id;
            if ( ! $user_id ) {
                return new WP_Error( 'not_logged_in', __( 'You must be logged in to view this profile', 'iarf-network' ), [ 'status' => 401 ] );
            }
            $user_data = get_userdata( $user_id );
        } else {
            $user = get_user_by( 'slug', $slug );
            if ( ! $user ) {
                return new WP_Error( 'not_found', __( 'Member not found', 'iarf-network' ), [ 'status' => 404 ] );
            }
            $user_id = (int) $user->ID;
            $user_data = get_userdata( $user_id );
        }
        return [ $user_id, $user_data, $viewer_id ];
    }

    private function hidden_field_ids( int $user_id, int $viewer_id, ?array $view_as, bool $can_view_private ): array {
        $hidden_field_ids = $view_as['hidden_field_ids'] ?? [];
        if ( null === $view_as && ! $can_view_private && function_exists( 'bp_xprofile_get_hidden_fields_for_user' ) ) {
            $hidden_field_ids = array_map(
                'intval',
                (array) bp_xprofile_get_hidden_fields_for_user( $user_id, $viewer_id )
            );
        }
        return $hidden_field_ids;
    }

    private function read_profile_groups( int $user_id, array $hidden_field_ids, bool $can_view_private ): array {
        $profile_args = [
            'user_id'                => $user_id,
            'fetch_fields'           => true,
            'fetch_field_data'       => true,
            'hide_empty_groups'      => false,
            'hide_empty_fields'      => false,
        ];
        if ( ! $can_view_private ) {
            $profile_args['exclude_fields'] = $hidden_field_ids;
        }
        return bp_xprofile_get_groups( $profile_args );
    }

    private function collect_profile_fields( array $groups, int $user_id, bool $can_view_private, array $hidden_field_lookup ): array {
        $formatted_groups = [];
        $visible_values = [];
        $visible_values_by_id = [];
        foreach ( $groups as $group ) {
            $fields = [];
            if ( ! empty( $group->fields ) ) {
                foreach ( $group->fields as $field ) {
                    $field_id = (int) $field->id;
                    if ( ! $can_view_private ) {
                        if ( isset( $hidden_field_lookup[ $field_id ] ) ) continue;
                        if ( ! function_exists( 'bp_xprofile_get_hidden_fields_for_user' ) ) {
                            // Fail closed if BuddyPress cannot calculate viewer-specific
                            // visibility. A known explicit public level is the only fallback.
                            if (
                                ! function_exists( 'xprofile_get_field_visibility_level' )
                                || xprofile_get_field_visibility_level( $field_id, $user_id ) !== 'public'
                            ) {
                                continue;
                            }
                        }
                    }

                    $raw_db_value = is_object( $field->data ?? null ) && property_exists( $field->data, 'value' )
                        ? $field->data->value : '';
                    $unserialized_value = IARF_BuddyPress_Field_Adapter::canonical_stored_value(
                        (string) ( $field->type ?? '' ),
                        maybe_unserialize( $raw_db_value )
                    );
                    $rendered_value = bp_get_profile_field_data( [ 'field' => $field_id, 'user_id' => $user_id ] );
                    $field_name = stripslashes( $field->name );
                    $visible_values[ strtolower( trim( $field_name ) ) ] = $unserialized_value;
                    $visible_values_by_id[ $field_id ] = $unserialized_value;

                    $projected_field = [
                        'id'          => $field_id,
                        'name'        => stripslashes( $field->name ),
                        'description' => stripslashes( $field->description ),
                        'type'        => $field->type,
                        'value'       => $rendered_value,
                        'is_required' => (bool) $field->is_required,
                    ];
                    if ( $can_view_private ) {
                        $options = $field->get_children();
                        if ( ! empty( $options ) && is_array( $options ) ) {
                            foreach ( $options as &$opt ) {
                                $opt->name = stripslashes( $opt->name );
                            }
                            unset( $opt );
                        }
                        $projected_field['raw_value'] = $unserialized_value;
                        $projected_field['options'] = $options;
                    }

                    $fields[] = $projected_field;
                }
            }
            if ( ! empty( $fields ) ) {
                $formatted_groups[] = [
                    'id'     => $group->id,
                    'name'   => $group->name,
                    'fields' => $fields
                ];
            }
        }
        return [ 'groups' => $formatted_groups, 'values' => $visible_values, 'values_by_id' => $visible_values_by_id ];
    }

    private function project_profile_fields( array $formatted_groups, int $user_id, int $viewer_id, bool $can_view_private, bool $complete_admin_fields ): array {
        $projection_data = [ 'xprofile_groups' => $formatted_groups ];
        if ( $complete_admin_fields && $can_view_private && current_user_can( 'manage_options' ) ) {
            $projection_data = $this->complete_admin_profile_fields( $projection_data, $user_id );
        }
        $projection_data = $this->decorate_profile_fields(
            $projection_data,
            $user_id,
            $can_view_private ? ( iarf_user_is_site_administrator( $viewer_id ) ? 'admin' : 'profile' ) : 'public'
        );
        if ( $can_view_private && $projection_data['profile_catalogue_available'] ) {
            $projection_data['xprofile_groups'] = $this->attach_profile_visibility(
                $projection_data['xprofile_groups'], $user_id, $viewer_id
            );
        }
        return $projection_data;
    }

    /** An address stored before links were checked is shown cleaned, or not at all if it cannot be. */
    private function with_safe_links( array $groups, array $stored_values ): array {
        foreach ( $groups as &$group ) {
            foreach ( $group['fields'] as &$field ) {
                $role = $field['semantic_role'] ?? null;
                if ( ! IARF_Profile_Link_Values::is_link_role( $role ) ) continue;
                $stored = $stored_values[ $field['id'] ] ?? '';
                if ( IARF_Profile_Link_Values::stored_value_is_valid( $role, $stored ) ) continue;
                $cleaned = IARF_Profile_Link_Values::clean( $role, $stored );
                $field['value'] = $cleaned['ok'] ? esc_html( $cleaned['value'] ) : '';
            }
            unset( $field );
        }
        return $groups;
    }

    private function visible_roles( array $formatted_groups, array $visible_values_by_id ): array {
        $visible_roles = [];
        foreach ( $formatted_groups as $group ) {
            foreach ( $group['fields'] as $field ) {
                if ( is_string( $field['semantic_role'] ?? null ) ) {
                    $visible_roles[ $field['semantic_role'] ] = $visible_values_by_id[ $field['id'] ] ?? ( $field['raw_value'] ?? $field['value'] );
                }
            }
        }
        return $visible_roles;
    }

    private static function visible_value( string $role, array $names, array $visible_values, array $visible_roles, bool $semantics_managed ): string {
        if ( $semantics_managed ) {
            $value = $visible_roles[ $role ] ?? '';
            if ( is_array( $value ) ) return implode( ', ', array_map( 'strval', $value ) );
            return is_scalar( $value ) ? (string) $value : '';
        }
        foreach ( $names as $name ) {
            $needle = strtolower( trim( (string) $name ) );
            foreach ( $visible_values as $field_name => $value ) {
                if ( $field_name === $needle || str_starts_with( $field_name, $needle . ' ' ) || str_starts_with( $field_name, $needle . ' (' ) ) {
                    if ( is_array( $value ) ) return implode( ', ', array_map( 'strval', $value ) );
                    return is_scalar( $value ) ? (string) $value : '';
                }
            }
        }
        return '';
    }

    private function profile_email_state( int $user_id, bool $can_view_private, array $hidden_field_ids, array $visible_values, array $visible_roles, bool $semantics_managed ): array {
        $hidden_field_lookup = array_fill_keys( $hidden_field_ids, true );
        // The profile/contact email is distinct from the WordPress account
        // address. Read it explicitly because BuddyPress may omit an empty or
        // visibility-scoped field from the generic grouped projection.
        $profile_email_visible = false;
        $profile_email = '';
        $profile_email_field_id = ! $semantics_managed && function_exists( 'iarf_get_xprofile_field_id' )
            ? iarf_get_xprofile_field_id( [ 'Email', 'Public Email', 'Contact Email' ] )
            : 0;
        if ( $semantics_managed && array_key_exists( 'profile_email', $visible_roles ) ) {
            $profile_email_visible = true;
            $profile_email = sanitize_email( self::visible_value( 'profile_email', [], $visible_values, $visible_roles, $semantics_managed ) );
        }
        if ( $profile_email_field_id > 0 ) {
            if ( $can_view_private ) {
                $profile_email_visible = true;
            } elseif ( function_exists( 'bp_xprofile_get_hidden_fields_for_user' ) ) {
                $profile_email_visible = ! isset( $hidden_field_lookup[ $profile_email_field_id ] );
            } elseif ( function_exists( 'xprofile_get_field_visibility_level' ) ) {
                // Preserve the existing fail-closed fallback used for grouped
                // XProfile fields when viewer-specific visibility is unavailable.
                $profile_email_visible = 'public' === xprofile_get_field_visibility_level( $profile_email_field_id, $user_id );
            }

            if ( $profile_email_visible && function_exists( 'xprofile_get_field_data' ) ) {
                $profile_email_value = xprofile_get_field_data( $profile_email_field_id, $user_id );
                if ( is_scalar( $profile_email_value ) ) {
                    $profile_email = sanitize_email( stripslashes( (string) $profile_email_value ) );
                }
            }
        }
        return [ $profile_email_visible, $profile_email ];
    }

    private function entity_links( array $visible_values, array $visible_roles, bool $semantics_managed, int $viewer_id ): array {
        $entity_links = [
            'chapter' => null,
            'organisation' => null
        ];
        if ( function_exists( 'iarf_get_entity_url_by_name' ) ) {
            $chapter_val = self::visible_value( 'chapter', iarf_profile_field_aliases( 'chapter' ), $visible_values, $visible_roles, $semantics_managed );
            if ( $chapter_val ) $entity_links['chapter'] = iarf_get_entity_url_by_name( $chapter_val, $viewer_id );

            $org_val = self::visible_value( 'organisation', iarf_profile_field_aliases( 'organisation' ), $visible_values, $visible_roles, $semantics_managed );
            if ( $org_val ) $entity_links['organisation'] = iarf_get_entity_url_by_name( $org_val, $viewer_id );
        }
        return $entity_links;
    }

    private function has_avatar( int $user_id ): bool {
        return function_exists( 'bp_get_user_has_avatar' ) ? bp_get_user_has_avatar( $user_id ) : true;
    }

    private function directory_metadata( int $user_id, array $formatted_groups, array $stored_values_by_id ): ?array {
        $context = $this->directory_context();
        if ( null === $context ) return null;
        $fields = $context['catalogue']['fields'] ?? null;
        $composition = $context['composition'] ?? null;
        if ( ! is_array( $fields ) || ! is_array( $composition ) ) return null;
        $rules = IARF_Directory_Schema::rules( $composition );
        $localiser = $this->localiser ?? IARF_Profile_Label_Localiser::for_request();

        $visible_field_ids = [];
        foreach ( $formatted_groups as $group ) {
            foreach ( $group['fields'] as $field ) $visible_field_ids[ (int) $field['id'] ] = true;
        }
        $values = [];
        $rules_by_field_id = [];
        foreach ( $rules as $key => $rule ) {
            $field = $fields[ $key ] ?? null;
            $field_id = is_array( $field ) ? ( $field['source']['field_id'] ?? null ) : null;
            if ( ! is_int( $field_id ) || $field_id < 1 ) continue;
            $rules_by_field_id[ $field_id ] = $rule;
            if ( [] !== $rule['badges'] ) {
                $values[ $key ] = isset( $visible_field_ids[ $field_id ] )
                    ? self::stored_values( $stored_values_by_id[ $field_id ] ?? null )
                    : [];
            }
        }
        $status = [];
        foreach ( $rules_by_field_id as $field_id => $rule ) {
            if ( ! isset( $visible_field_ids[ $field_id ] ) ) continue;
            $field_values = self::stored_values( $stored_values_by_id[ $field_id ] ?? null );
            if ( IARF_Directory_Value_Rules::is_status( $rule, $field_values ) ) $status[ $field_id ] = true;
        }
        $labels = IARF_Member_Type_Labels::for_member( $user_id );
        $member_types = array_values( array_map(
            static fn( string $label ): string => $localiser->text( IARF_Directory_Schema::plain( $label ) ),
            array_filter( $labels, 'is_string' )
        ) );
        return [
            'member_badges' => IARF_Directory_Value_Rules::badges( $rules, $values, $localiser ),
            'value_is_status' => $status,
            'member_types_display' => $member_types,
        ];
    }

    private function directory_context(): ?array {
        try {
            $context = ( $this->profile_manager ??= new IARF_Profile_Manager_Module() )->directory_settings()->current();
        } catch ( Throwable $error ) {
            return null;
        }
        if ( is_wp_error( $context ) || ! is_array( $context ) ) return null;
        $fields = $context['catalogue']['fields'] ?? null;
        $composition = $context['composition'] ?? null;
        $member_types = $context['member_types'] ?? null;
        if (
            ! is_array( $fields )
            || ! is_array( $composition )
            || ! is_array( $member_types )
            || [] !== IARF_Directory_Configuration::validate( $composition )
        ) {
            return null;
        }
        return $context;
    }

    private static function stored_values( $value ): array {
        if ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) $value = [ (string) $value ];
        if ( ! is_array( $value ) || ! array_is_list( $value ) ) return [];
        return array_values( array_unique( array_filter( $value, static fn( $item ) => is_string( $item ) && '' !== $item ) ) );
    }

    private function with_value_is_status( array $groups, array $status ): array {
        if ( [] === $status ) return $groups;
        foreach ( $groups as $group_index => $group ) {
            foreach ( $group['fields'] as $field_index => $field ) {
                if ( isset( $status[ (int) $field['id'] ] ) ) {
                    $groups[ $group_index ]['fields'][ $field_index ]['value_is_status'] = true;
                }
            }
        }
        return $groups;
    }

    /**
     * A member may look at their own profile as another member or a friend sees it.
     *
     * @return array{relationship:string, hidden_field_ids:int[], friendship:array{?string, null}}|WP_Error|null Null for an ordinary read.
     */
    private function view_as( $request, int $owner_id, int $viewer_id ): array|WP_Error|null {
        $relationship = $request['view_as'] ?? null;
        if ( null === $relationship ) return null;
        if ( $viewer_id <= 0 || $viewer_id !== $owner_id ) {
            return new WP_Error( 'profile_view_as_owner_only', __( 'Only the profile owner may preview this view.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $as_friend = IARF_Profile_Visibility::FRIEND === $relationship;
        if ( $as_friend && ! bp_is_active( 'friends' ) ) {
            return new WP_Error( 'profile_view_as_unavailable', __( 'Friendships are not available on this site.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        $hidden = IARF_Profile_Visibility::hidden_fields_as( [ $owner_id ], $as_friend ? IARF_Profile_Visibility::FRIEND : IARF_Profile_Visibility::MEMBER )[ $owner_id ];
        // An almost empty profile would look like the answer.
        if ( null === $hidden ) {
            return new WP_Error( 'profile_view_as_unavailable', __( 'This view could not be prepared.', 'iarf-network' ), [ 'status' => 503 ] );
        }
        // Asked about the owner, the shared rule hides nothing: what is left comes from other plugins.
        if ( IARF_Profile_Visibility::has_other_filter() ) {
            $hidden = array_values( array_unique( array_merge( $hidden, array_map( 'intval', (array) bp_xprofile_get_hidden_fields_for_user( $owner_id, $viewer_id ) ) ) ) );
        }
        $status = $as_friend ? 'is_friend' : ( function_exists( 'friends_check_friendship_status' ) ? 'not_friends' : null );
        return [ 'relationship' => $as_friend ? IARF_Profile_Visibility::FRIEND : IARF_Profile_Visibility::MEMBER, 'hidden_field_ids' => $hidden, 'friendship' => [ $status, null ] ];
    }

    /** @return array{?string, ?int} Status and ID. */
    private function friendship( int $viewer_id, int $user_id ): array {
        if ( $viewer_id <= 0 || $viewer_id === $user_id || ! function_exists( 'friends_check_friendship_status' ) ) return [ null, null ];
        $status = friends_check_friendship_status( $viewer_id, $user_id );
        if ( 'pending' === $status && in_array( $user_id, (array) friends_get_friendship_request_user_ids( $viewer_id ) ) ) {
            $status = 'awaiting_response';
        }
        return [ $status, friends_get_friendship_id( $viewer_id, $user_id ) ];
    }

    /** Decorate authorized values once; an unavailable catalogue disables editing. */
    private function decorate_profile_fields( array $profile_data, int $user_id, string $context ): array {
        try {
            $this->profile_manager ??= new IARF_Profile_Manager_Module();
            $projection = $this->profile_manager->projections()->project_visible_groups(
                $profile_data['xprofile_groups'], $user_id, $context
            );
        } catch ( Throwable $error ) {
            $projection = null;
        }
        if ( ! is_array( $projection ) ) {
            $profile_data['profile_catalogue_available'] = false;
            $profile_data['profile_semantics_managed'] = true;
            foreach ( $profile_data['xprofile_groups'] as &$group ) {
                // Without the catalogue the retired-field rule cannot run, so only administrators see the raw fields.
                if ( 'admin' !== $context ) $group['fields'] = [];
                foreach ( $group['fields'] as &$field ) $field['editable'] = false;
                unset( $field );
            }
            unset( $group );
            return $profile_data;
        }
        $profile_data['xprofile_groups'] = $projection['groups'];
        $profile_data['profile_catalogue_available'] = true;
        $profile_data['profile_semantics_managed'] = $projection['semantics_managed'];
        if ( 'public' !== $context ) {
            $profile_data['profile_catalogue'] = [
                'catalogue_revision' => $projection['catalogue_revision'],
                'native_signature' => $projection['native_signature'],
            ];
        }
        return $profile_data;
    }

    /** Attach the shared visibility rule's metadata for the owner or an administrator. */
    private function attach_profile_visibility( array $groups, int $owner_id, int $viewer_id ): array {
        if ( ! class_exists( 'IARF_Profile_Visibility' ) ) return $groups;
        $roles = [];
        foreach ( $groups as $group ) {
            if ( ! is_array( $group ) || ! is_array( $group['fields'] ?? null ) ) continue;
            foreach ( $group['fields'] as $field ) {
                if ( ! is_array( $field ) || ! is_int( $field['id'] ?? null ) ) continue;
                $roles[ $field['id'] ] = is_string( $field['semantic_role'] ?? null ) ? $field['semantic_role'] : null;
            }
        }
        try {
            $visibility = IARF_Profile_Visibility::metadata( $roles, $owner_id, $viewer_id );
        } catch ( Throwable $error ) {
            $visibility = null;
        }
        if ( ! is_array( $visibility ) ) return $groups;
        foreach ( $groups as $group_index => $group ) {
            if ( ! is_array( $group ) || ! is_array( $group['fields'] ?? null ) ) continue;
            foreach ( $group['fields'] as $field_index => $field ) {
                $field_id = is_array( $field ) && is_int( $field['id'] ?? null ) ? $field['id'] : 0;
                if ( isset( $visibility[ $field_id ] ) ) {
                    $field['visibility'] = $visibility[ $field_id ];
                    $groups[ $group_index ]['fields'][ $field_index ] = $field;
                }
            }
        }
        return $groups;
    }

    public function admin_get_user( $request, ?callable $get_full_profile = null ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new WP_Error( 'forbidden', __( 'Administrator access is required.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $user_id = (int) $request->get_param( 'id' );
        $user = $user_id > 0 ? get_userdata( $user_id ) : false;
        if ( ! $user ) {
            return new WP_Error( 'member_not_found', __( 'Member not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        $profile = $get_full_profile
            ? $get_full_profile( [ 'slug' => (string) $user->user_nicename ], true )
            : $this->get_full_profile( [ 'slug' => (string) $user->user_nicename ], true );
        if ( is_wp_error( $profile ) ) return $profile;

        $profile_data = is_object( $profile ) && method_exists( $profile, 'get_data' )
            ? $profile->get_data()
            : $profile;
        if ( ! is_array( $profile_data ) ) {
            return new WP_Error( 'profile_unavailable', __( 'Member profile could not be read.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        $approval_status = function_exists( 'iarf_user_approval_status' )
            ? iarf_user_approval_status( $user_id )
            : (string) get_user_meta( $user_id, 'iarf_approval_status', true );
        if ( '' === $approval_status ) $approval_status = 'approved';

        $profile_data['id'] = $user_id;
        $profile_data['slug'] = (string) $user->user_nicename;
        $profile_data['login'] = (string) $user->user_login;
        $profile_data['name'] = (string) $user->display_name;
        $profile_data['email'] = (string) $user->user_email;
        $profile_data['account_email'] = (string) $user->user_email;
        $profile_data['registered'] = (string) $user->user_registered;
        $profile_data['approval_status'] = $approval_status;
        $profile_data['approval_email_status'] = function_exists( 'iarf_account_email_status' )
            ? iarf_account_email_status( 'account_approved', $user_id, $user_id )
            : '';
        $profile_data['registration_incomplete'] = get_user_meta( $user_id, 'iarf_registration_incomplete', true ) === '1';
        $profile_data['extended'] = function_exists( 'iarf_get_extended_member_data' )
            ? iarf_get_extended_member_data( $user_id, get_current_user_id() )
            : [];
        $profile_data['approved_by'] = IARF_Sign_Up_Review_Service::approved_by( $user_id );
        $profile_data += IARF_Account_Suspension::admin_view( $user_id, get_current_user_id() );

        if ( is_object( $profile ) && method_exists( $profile, 'set_data' ) ) {
            $profile->set_data( $profile_data );
            return $profile;
        }

        return rest_ensure_response( $profile_data );
    }

    /** Add configured field definitions missing from an admin's owner-specific profile projection. */
    private function complete_admin_profile_fields( $profile_data, $user_id ) {
        if ( ! function_exists( 'bp_xprofile_get_groups' ) || ! is_array( $profile_data['xprofile_groups'] ?? null ) ) {
            return $profile_data;
        }

        $configured_groups = bp_xprofile_get_groups( [
            'user_id'           => 0,
            'fetch_fields'      => true,
            'fetch_field_data'  => false,
            'hide_empty_groups' => false,
            'hide_empty_fields' => false,
            'exclude_fields'    => [],
        ] );
        if ( ! is_array( $configured_groups ) ) return $profile_data;

        $groups = array_values( $profile_data['xprofile_groups'] );
        $group_positions = [];
        foreach ( $configured_groups as $position => $configured_group ) {
            $group_id = (int) ( $configured_group->id ?? 0 );
            if ( $group_id > 0 && ! isset( $group_positions[ $group_id ] ) ) {
                $group_positions[ $group_id ] = $position;
            }
        }

        foreach ( $configured_groups as $group_position => $configured_group ) {
            $group_id = (int) ( $configured_group->id ?? 0 );
            $configured_fields = isset( $configured_group->fields ) && is_array( $configured_group->fields )
                ? array_values( $configured_group->fields )
                : [];
            if ( $group_id < 1 || ! $configured_fields ) continue;

            $field_positions = [];
            foreach ( $configured_fields as $position => $configured_field ) {
                $field_id = (int) ( $configured_field->id ?? 0 );
                if ( $field_id > 0 && ! isset( $field_positions[ $field_id ] ) ) {
                    $field_positions[ $field_id ] = $position;
                }
            }

            $existing_group_index = null;
            foreach ( $groups as $index => $group ) {
                if ( is_array( $group ) && (int) ( $group['id'] ?? 0 ) === $group_id ) {
                    $existing_group_index = $index;
                    break;
                }
            }

            $project_missing_field = function( $field ) use ( $user_id ) {
                $field_id = (int) ( $field->id ?? 0 );
                if ( $field_id < 1 ) return null;

                if ( class_exists( 'BP_XProfile_ProfileData' ) && method_exists( 'BP_XProfile_ProfileData', 'get_value_byid' ) ) {
                    $raw_db_value = BP_XProfile_ProfileData::get_value_byid( $field_id, $user_id );
                } elseif ( function_exists( 'xprofile_get_field_data' ) ) {
                    $raw_db_value = xprofile_get_field_data( $field_id, $user_id );
                } else {
                    $raw_db_value = '';
                }

                $raw_value = function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $raw_db_value ) : $raw_db_value;
                if ( false === $raw_value || null === $raw_value ) $raw_value = '';
                $raw_value = IARF_BuddyPress_Field_Adapter::canonical_stored_value( (string) ( $field->type ?? '' ), $raw_value );
                $rendered_value = function_exists( 'bp_get_profile_field_data' )
                    ? bp_get_profile_field_data( [ 'field' => $field_id, 'user_id' => $user_id ] )
                    : '';
                $options = method_exists( $field, 'get_children' ) ? $field->get_children() : [];
                if ( is_array( $options ) ) {
                    foreach ( $options as &$option ) {
                        if ( is_object( $option ) && isset( $option->name ) ) {
                            $option->name = stripslashes( (string) $option->name );
                        }
                    }
                    unset( $option );
                } else {
                    $options = [];
                }

                return [
                    'id'          => $field_id,
                    'name'        => stripslashes( (string) ( $field->name ?? '' ) ),
                    'description' => stripslashes( (string) ( $field->description ?? '' ) ),
                    'type'        => (string) ( $field->type ?? '' ),
                    'value'       => $rendered_value,
                    'is_required' => (bool) ( $field->is_required ?? false ),
                    'raw_value'   => $raw_value,
                    'options'     => $options,
                ];
            };

            if ( null === $existing_group_index ) {
                $fields = [];
                foreach ( $configured_fields as $configured_field ) {
                    $projected_field = $project_missing_field( $configured_field );
                    if ( null !== $projected_field ) $fields[] = $projected_field;
                }
                if ( ! $fields ) continue;

                $new_group = [
                    'id'     => $group_id,
                    'name'   => $configured_group->name ?? '',
                    'fields' => $fields,
                ];
                $insert_at = count( $groups );
                foreach ( $groups as $index => $group ) {
                    $existing_group_id = is_array( $group ) ? (int) ( $group['id'] ?? 0 ) : 0;
                    if ( isset( $group_positions[ $existing_group_id ] ) && $group_positions[ $existing_group_id ] > $group_position ) {
                        $insert_at = $index;
                        break;
                    }
                }
                array_splice( $groups, $insert_at, 0, [ $new_group ] );
                continue;
            }

            if ( ! isset( $groups[ $existing_group_index ]['fields'] ) || ! is_array( $groups[ $existing_group_index ]['fields'] ) ) {
                $groups[ $existing_group_index ]['fields'] = [];
            }
            foreach ( $configured_fields as $configured_field ) {
                $field_id = (int) ( $configured_field->id ?? 0 );
                if ( $field_id < 1 ) continue;

                $field_exists = false;
                foreach ( $groups[ $existing_group_index ]['fields'] as $existing_field ) {
                    if ( is_array( $existing_field ) && (int) ( $existing_field['id'] ?? 0 ) === $field_id ) {
                        $field_exists = true;
                        break;
                    }
                }
                if ( $field_exists ) continue;

                $projected_field = $project_missing_field( $configured_field );
                if ( null === $projected_field ) continue;
                $insert_at = count( $groups[ $existing_group_index ]['fields'] );
                foreach ( $groups[ $existing_group_index ]['fields'] as $index => $existing_field ) {
                    $existing_field_id = is_array( $existing_field ) ? (int) ( $existing_field['id'] ?? 0 ) : 0;
                    if (
                        isset( $field_positions[ $existing_field_id ] )
                        && $field_positions[ $existing_field_id ] > $field_positions[ $field_id ]
                    ) {
                        $insert_at = $index;
                        break;
                    }
                }
                array_splice( $groups[ $existing_group_index ]['fields'], $insert_at, 0, [ $projected_field ] );
            }
        }

        $profile_data['xprofile_groups'] = $groups;
        return $profile_data;
    }
}
