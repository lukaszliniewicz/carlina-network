<?php
/**
 * Approving and rejecting a sign-up, the one piece of code behind both the administrators' routes and the reviewers' routes.
 * The administrators keep their own checks and their answers; a reviewer may act only on what awaiting() lets through.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/profiles/class-profile-visibility.php';
require_once dirname( __DIR__ ) . '/profiles/class-address-confirmation.php';
require_once dirname( __DIR__ ) . '/privacy/class-media-privacy.php';

final class IARF_Sign_Up_Review_Service {
    /**
     * Approves an account, from pending or again (a repeat sends the welcome mail once more and changes nothing else).
     * The approval records who gave it, here and in the security log. Returns the route's answer, or the error the route answers with.
     *
     * @return array{success: true, email_sent: bool, email_status: string}|WP_Error
     */
    public static function approve( int $user_id, int $actor_id ): array|WP_Error {
        $user = $user_id > 0 ? get_userdata( $user_id ) : false;
        if ( ! $user ) {
            return new WP_Error( 'member_not_found', __( 'This member is unavailable.', 'iarf-network' ), [ 'status' => 404 ] );
        }
        if ( get_user_meta( $user_id, 'iarf_registration_incomplete', true ) === '1' ) {
            return new WP_Error( 'registration_incomplete', __( 'Registration was interrupted. Complete the account review before approving it.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        $approval_status = function_exists( 'iarf_user_approval_status' )
            ? iarf_user_approval_status( $user_id )
            : (string) get_user_meta( $user_id, 'iarf_approval_status', true );
        if ( 'approved' !== $approval_status && 'pending' !== $approval_status ) {
            return new WP_Error( 'approval_state_conflict', __( 'This member is not awaiting approval.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        if ( 'pending' === $approval_status ) {
            $updated = update_user_meta( $user_id, 'iarf_approval_status', 'approved', 'pending' );
            $readback = get_user_meta( $user_id, 'iarf_approval_status', true );
            if ( false === $updated ) {
                return new WP_Error( 'approval_state_conflict', __( 'This member\'s approval state changed. Please refresh and try again.', 'iarf-network' ), [ 'status' => 409 ] );
            }
            if ( 'approved' !== $readback ) {
                return new WP_Error( 'approval_unavailable', __( 'Approval could not be saved. Please refresh and try again.', 'iarf-network' ), [ 'status' => 503 ] );
            }
            update_user_meta( $user_id, 'iarf_approved_by', $actor_id );
            // Approving by hand also proves the address; the confirmation prompt says so.
            IARF_Address_Confirmation::confirm_by_administrator( $user_id );
            self::audit( 'sign_up_approved', $actor_id, $user_id );
        }

        if ( class_exists( 'IARF_Registration_Newsletter_Service' ) ) {
            IARF_Registration_Newsletter_Service::apply_approved_intent( $user_id );
        }

        $email_sent = false;
        if ( function_exists( 'iarf_send_approval_welcome_email' ) ) {
            $email_sent = true === iarf_send_approval_welcome_email( $user_id );
        }

        return [
            'success'      => true,
            'email_sent'   => $email_sent,
            'email_status' => function_exists( 'iarf_account_email_status' )
                ? iarf_account_email_status( 'account_approved', $user_id, $user_id ) : '',
        ];
    }

    /**
     * Rejects a pending account by deleting it. The status is first moved to rejected, so nobody else can act on it while it is
     * deleted, and it goes back to pending if the deletion fails.
     *
     * @return array{success: true}|WP_Error
     */
    public static function reject( int $user_id, int $actor_id ): array|WP_Error {
        $user = $user_id > 0 ? get_userdata( $user_id ) : false;
        if ( ! $user ) {
            return new WP_Error( 'member_not_found', __( 'This member is unavailable.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        $approval_status = function_exists( 'iarf_user_approval_status' )
            ? iarf_user_approval_status( $user_id )
            : (string) get_user_meta( $user_id, 'iarf_approval_status', true );
        if ( 'pending' !== $approval_status ) {
            return new WP_Error( 'approval_state_conflict', __( 'Only pending accounts can be rejected.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        $updated = update_user_meta( $user_id, 'iarf_approval_status', 'rejected', 'pending' );
        $readback = get_user_meta( $user_id, 'iarf_approval_status', true );
        if ( false === $updated || 'rejected' !== $readback ) {
            return new WP_Error( 'approval_state_conflict', __( 'This member\'s approval state changed. Please refresh and try again.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        if ( ! IARF_Media_Privacy::retain_referenced_media_for_deletion( $user_id ) ) {
            update_user_meta( $user_id, 'iarf_approval_status', 'pending', 'rejected' );
            return new WP_Error( 'delete_failed', __( 'Could not delete user', 'iarf-network' ), [ 'status' => 500 ] );
        }
        if ( ! function_exists( 'wp_delete_user' ) ) require_once ABSPATH . 'wp-admin/includes/user.php';
        try {
            $deleted = wp_delete_user( $user_id );
        } catch ( RuntimeException $error ) {
            // The erasure on delete_user keeps the account when a group cannot finish; its message says so.
            update_user_meta( $user_id, 'iarf_approval_status', 'pending', 'rejected' );
            return new WP_Error( 'delete_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        if ( $deleted ) {
            self::audit( 'sign_up_rejected', $actor_id, $user_id );
            return [ 'success' => true ];
        }

        update_user_meta( $user_id, 'iarf_approval_status', 'pending', 'rejected' );
        return new WP_Error( 'delete_failed', __( 'Could not delete user', 'iarf-network' ), [ 'status' => 500 ] );
    }

    /**
     * The account a reviewer may act on. Anything else answers as if the account did not exist: an approved or suspended member,
     * an administrator, a reviewer, the reviewer's own account, an account with a role above the ordinary one, one that has
     * published something, and one whose sign-up is not complete.
     */
    public static function awaiting( int $user_id ): WP_User|WP_Error {
        $user = self::waiting_user( $user_id );
        if ( null === $user ) {
            return new WP_Error( 'sign_up_not_found', __( 'This person is not waiting for a decision.', 'iarf-network' ), [ 'status' => 404 ] );
        }
        return $user;
    }

    public static function is_waiting( int $user_id ): bool {
        return null !== self::waiting_user( $user_id );
    }

    /**
     * The IDs of every account a reviewer may act on, the longest wait first. The stored status narrows the query; the rest of
     * the rule is checked for each candidate, so the total is exactly what the routes will let through.
     *
     * @return int[]
     */
    public static function waiting_ids(): array {
        $candidates = get_users( [
            'meta_key'   => 'iarf_approval_status',
            'meta_value' => 'pending',
            'fields'     => 'ID',
            'orderby'    => 'registered',
            'order'      => 'ASC',
        ] );
        $waiting = [];
        foreach ( (array) $candidates as $id ) {
            if ( self::is_waiting( (int) $id ) ) $waiting[] = (int) $id;
        }
        return $waiting;
    }

    /** @return array{id:int, name:string}|null The account that approved this member, while that account exists. */
    public static function approved_by( int $user_id ): ?array {
        $approver = (int) get_user_meta( $user_id, 'iarf_approved_by', true );
        $user = $approver > 0 ? get_userdata( $approver ) : false;
        if ( ! $user ) return null;
        return [ 'id' => $approver, 'name' => (string) $user->display_name ];
    }

    /**
     * The filled-in fields of a waiting account that a reviewer may read, and the names of the filled-in fields kept private.
     * A field is shown only when its level for this person is public or logged-in members. Every other level, and a level that
     * cannot be told, is kept private: only its name is returned.
     *
     * @return array{xprofile_groups: array<int, array<string, mixed>>, kept_private: string[]}|WP_Error
     */
    public static function profile( int $user_id ): array|WP_Error {
        $groups = self::fields_with_answers( $user_id );

        // The person's own levels are asked for each field below; this adds what another plugin hides from this reader.
        $hidden = function_exists( 'bp_xprofile_get_hidden_fields_for_user' )
            ? array_map( 'intval', (array) bp_xprofile_get_hidden_fields_for_user( $user_id, get_current_user_id() ) )
            : [];
        $shown = [];
        $kept_private = [];
        foreach ( $groups as $group ) {
            $fields = [];
            foreach ( (array) ( $group->fields ?? [] ) as $field ) {
                $field_id = (int) $field->id;
                $raw = is_object( $field->data ?? null ) && property_exists( $field->data, 'value' ) ? $field->data->value : '';
                $value = IARF_BuddyPress_Field_Adapter::canonical_stored_value( (string) ( $field->type ?? '' ), maybe_unserialize( $raw ) );
                if ( ! self::filled( $value ) ) continue;

                $name = stripslashes( (string) $field->name );
                if ( in_array( $field_id, $hidden, true ) || ! in_array( IARF_Profile_Visibility::level( $user_id, $field_id ), [ 'public', 'loggedin' ], true ) ) {
                    $kept_private[] = $name;
                    continue;
                }

                $fields[] = [
                    'id'          => $field_id,
                    'name'        => $name,
                    'description' => stripslashes( (string) $field->description ),
                    'type'        => $field->type,
                    'value'       => bp_get_profile_field_data( [ 'field' => $field_id, 'user_id' => $user_id ] ),
                    'is_required' => (bool) $field->is_required,
                    'raw_value'   => $value,
                ];
            }
            if ( $fields !== [] ) {
                $shown[] = [ 'id' => $group->id, 'name' => $group->name, 'fields' => $fields ];
            }
        }

        // Names and choices in the reviewer's language, and without retired fields, as any member would see them.
        try {
            $labels = IARF_Profile_Label_Localiser::for_request();
            $projection = ( new IARF_Profile_Manager_Module() )->projections()->project_visible_groups( $shown, $user_id, 'public' );
        } catch ( Throwable $error ) {
            $projection = null;
        }
        if ( ! is_array( $projection ) ) {
            return new WP_Error( 'profile_unavailable', __( 'Member profile could not be read.', 'iarf-network' ), [ 'status' => 503 ] );
        }
        return [
            'xprofile_groups' => $projection['groups'],
            'kept_private'    => array_map( static fn( string $name ): string => $labels->text( $name ), $kept_private ),
        ];
    }

    /**
     * Every profile field that applies to this person, with the stored answer in data. The fields are read without naming the
     * person: BuddyPress leaves out what the reader may not see, and then nobody could say that such an answer exists.
     *
     * @return object[]
     */
    private static function fields_with_answers( int $user_id ): array {
        if ( ! function_exists( 'bp_xprofile_get_groups' ) || ! class_exists( 'BP_XProfile_ProfileData' ) ) return [];
        $types = function_exists( 'bp_get_member_type' ) ? bp_get_member_type( $user_id, false ) : false;
        $groups = (array) bp_xprofile_get_groups( [
            'user_id'      => 0,
            'member_type'  => $types ? $types : [ 'null' ],
            'fetch_fields' => true,
        ] );

        $kinds = [];
        foreach ( $groups as $group ) {
            foreach ( (array) ( $group->fields ?? [] ) as $field ) $kinds[ (int) $field->id ] = $field->type_obj ?? null;
        }
        if ( [] === $kinds ) return $groups;
        $answers = [];
        foreach ( BP_XProfile_ProfileData::get_data_for_user( $user_id, array_keys( $kinds ), $kinds ) as $answer ) {
            $answers[ (int) $answer->field_id ] = $answer;
        }
        foreach ( $groups as $group ) {
            foreach ( (array) ( $group->fields ?? [] ) as $field ) $field->data = $answers[ (int) $field->id ] ?? null;
        }
        return $groups;
    }

    private static function waiting_user( int $user_id ): ?WP_User {
        $user = $user_id > 0 ? get_userdata( $user_id ) : false;
        if ( ! $user instanceof WP_User ) return null;
        if ( get_current_user_id() === $user_id ) return null;
        if ( (string) get_user_meta( $user_id, 'iarf_approval_status', true ) !== 'pending' ) return null;
        if ( (string) get_user_meta( $user_id, 'iarf_registration_incomplete', true ) === '1' ) return null;
        foreach ( [ 'edit_posts', 'manage_options', 'list_users', IARF_Sign_Up_Reviewers::CAPABILITY ] as $capability ) {
            if ( user_can( $user_id, $capability ) ) return null;
        }
        if ( count_user_posts( $user_id, 'post' ) > 0 || count_user_posts( $user_id, 'page' ) > 0 ) return null;
        return $user;
    }

    /** An empty answer is not an answer, so it is neither shown nor named. */
    private static function filled( mixed $value ): bool {
        if ( is_array( $value ) ) return $value !== [];
        return is_scalar( $value ) && trim( (string) $value ) !== '';
    }

    /** The security log gets the numbers of the accounts and what kind of actor acted, never a name or an address. */
    private static function audit( string $event, int $actor_id, int $user_id ): void {
        if ( ! function_exists( 'iarf_security_audit_event' ) ) return;
        iarf_security_audit_event( $event, [
            'actor_id'       => $actor_id,
            'target_user_id' => $user_id,
            'source'         => user_can( $actor_id, 'manage_options' ) ? 'administrator' : 'reviewer',
        ] );
    }
}
