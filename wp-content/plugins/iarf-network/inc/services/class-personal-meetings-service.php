<?php
if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Personal_Meetings_Service {
    private const MAX_ZOOM_AGENDA_LENGTH = 1922;

    private function table( $name ) { return IARF_Personal_Meetings_Migration::tables()[ $name ]; }
    private function unavailable() {
        return IARF_Personal_Meetings_Migration::schema_ready() ? null : $this->migration_required();
    }
    private function migration_required() {
        return new WP_Error( 'personal_meetings_migration_required', __( 'Private meetings are being prepared. An administrator must run the controlled personal-meetings migration.', 'iarf-network' ), [ 'status' => 503 ] );
    }
    public function can_create( $user_id = 0 ) {
        $user_id = absint( $user_id ?: get_current_user_id() );
        return $user_id > 0 && ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'edit_others_posts' ) || user_can( $user_id, 'iarf_create_personal_meetings' ) );
    }
    public function can_manage( $meeting_id, $user_id = 0 ) {
        $meeting = $this->row( $meeting_id );
        return ! is_wp_error( $meeting ) && (int) $meeting->owner_user_id === absint( $user_id ?: get_current_user_id() );
    }
    public function can_view( $meeting_id, $user_id = 0 ) {
        $meeting = $this->row( $meeting_id );
        if ( is_wp_error( $meeting ) ) return false;
        $user_id = absint( $user_id ?: get_current_user_id() );
        if ( $user_id <= 0 || (int) $meeting->owner_user_id === $user_id || ! in_array( (string) $meeting->status, [ 'scheduled', 'completed' ], true ) ) return $user_id > 0 && (int) $meeting->owner_user_id === $user_id;
        global $wpdb;
        $statuses = "'invited','accepted','active'";
        return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$this->table('participants')} WHERE meeting_id=%d AND user_id=%d AND status IN ({$statuses}) LIMIT 1", (int) $meeting->id, $user_id ) );
    }
    private function row( $meeting_id ) {
        $error = $this->unavailable(); if ( $error ) return $error;
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table('meetings')} WHERE id=%d LIMIT 1", absint( $meeting_id ) ) );
        // The ordinary check trusts the stored version, so a table removed after the install shows up here as a failed read. A failed read gets the full inspection before the answer.
        if ( null === $row && '' !== (string) $wpdb->last_error && ! IARF_Personal_Meetings_Migration::inspect_schema() ) return $this->migration_required();
        return $row ?: new WP_Error( 'personal_meeting_not_found', __( 'Private meeting not found.', 'iarf-network' ), [ 'status' => 404 ] );
    }
    public static function calendar_rows_for_user( $user_id, $from_mysql, $to_mysql ) {
        if ( ! IARF_Personal_Meetings_Migration::schema_ready() ) return [];
        $user_id = absint( $user_id ); if ( ! $user_id ) return [];
        global $wpdb; $t = IARF_Personal_Meetings_Migration::tables();
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT m.* FROM {$t['meetings']} m WHERE m.start_at < %s AND TIMESTAMPADD(MINUTE,GREATEST(m.duration_minutes,1),m.start_at) >= %s AND m.status IN ('scheduled','completed') AND (m.owner_user_id=%d OR EXISTS (SELECT 1 FROM {$t['participants']} p WHERE p.meeting_id=m.id AND p.user_id=%d AND p.status IN ('invited','accepted','active'))) ORDER BY m.start_at ASC,m.id ASC LIMIT 2000",
            (string) $to_mysql, (string) $from_mysql, $user_id, $user_id ) );
    }
    public function list_for_actor( $user_id = 0 ) {
        $error = $this->unavailable(); if ( $error ) return $error;
        $user_id = absint( $user_id ?: get_current_user_id() ); if ( ! $user_id ) return new WP_Error( 'rest_forbidden', __( 'Sign in to view private meetings.', 'iarf-network' ), [ 'status' => 401 ] );
        global $wpdb;
        $rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT m.* FROM {$this->table('meetings')} m WHERE m.owner_user_id=%d OR (m.status IN ('scheduled','completed') AND EXISTS (SELECT 1 FROM {$this->table('participants')} p WHERE p.meeting_id=m.id AND p.user_id=%d AND p.status IN ('invited','accepted','active'))) ORDER BY m.start_at DESC,m.id DESC LIMIT 200", $user_id, $user_id ) );
        return array_map( fn( $row ) => $this->format( $row, false, $user_id ), $rows );
    }
    public function get( $meeting_id, $user_id = 0 ) {
        $meeting = $this->row( $meeting_id ); if ( is_wp_error( $meeting ) ) return $meeting;
        $user_id = absint( $user_id ?: get_current_user_id() );
        if ( ! $this->can_view( $meeting_id, $user_id ) ) return new WP_Error( 'rest_forbidden', __( 'You do not have access to this private meeting.', 'iarf-network' ), [ 'status' => 403 ] );
        $data = $this->format( $meeting, true, $user_id );
        // The owner sees who was invited; everyone else who may view the meeting does not.
        if ( is_array( $data ) && (int) $meeting->owner_user_id === $user_id ) {
            $participants = $this->list_participants( (int) $meeting->id, $user_id );
            $data['participants'] = is_array( $participants ) ? array_map( static function( $participant ) {
                return [ 'user_id' => $participant['user_id'], 'name' => $participant['name'], 'status' => $participant['status'] ];
            }, $participants ) : [];
        }
        return $data;
    }
    public function create( array $params, $user_id = 0 ) {
        $error = $this->unavailable(); if ( $error ) return $error;
        $user_id = absint( $user_id ?: get_current_user_id() );
        if ( ! $this->can_create( $user_id ) ) return new WP_Error( 'rest_forbidden', __( 'Only administrators, editors, or users with the private-meeting capability can create private meetings.', 'iarf-network' ), [ 'status' => 403 ] );
        if ( ! empty( $params['schedule_mode'] ) && 'date' !== sanitize_key( $params['schedule_mode'] ) ) return new WP_Error( 'personal_meeting_poll_unsupported', __( 'Private meeting scheduling polls are not available yet; provide one scheduled date.', 'iarf-network' ), [ 'status' => 422 ] );
        $title = sanitize_text_field( $params['title'] ?? '' ); if ( '' === $title ) return new WP_Error( 'missing_title', __( 'Meeting title is required.', 'iarf-network' ), [ 'status' => 400 ] );
        $agenda = $params['agenda'] ?? '';
        if ( ! is_string( $agenda ) || $this->text_length( $agenda ) > self::MAX_ZOOM_AGENDA_LENGTH ) return new WP_Error( 'invalid_agenda', __( 'Private meeting agenda must be a string of at most 1922 characters.', 'iarf-network' ), [ 'status' => 400 ] );
        $start = $this->start_at( $params['start_at'] ?? '' ); if ( ! $start ) return new WP_Error( 'invalid_start', __( 'Use a future RFC3339 start time with an explicit UTC offset.', 'iarf-network' ), [ 'status' => 400 ] );
        $timezone = sanitize_text_field( $params['timezone'] ?? iarf_default_iana_timezone() ); if ( ! iarf_is_valid_iana_timezone( $timezone ) ) return new WP_Error( 'invalid_timezone', __( 'Choose a valid IANA timezone.', 'iarf-network' ), [ 'status' => 400 ] );
        $key = IARF_Request_Idempotency_Store::validate_key( $params['idempotency_key'] ?? '' ); if ( is_wp_error( $key ) ) return $key;
        if ( ! empty( $params['generate_zoom'] ) && '' === $key ) return new WP_Error( 'idempotency_key_required', __( 'An idempotency key is required when creating a Zoom meeting.', 'iarf-network' ), [ 'status' => 400 ] );
        $secondary = $this->validate_secondary_inputs( $params, $user_id ); if ( is_wp_error( $secondary ) ) return $secondary;
        $params['participant_user_ids'] = $secondary['participant_user_ids'];
        $params['artifacts'] = $secondary['artifacts'];
        $claim = null;
        $store = new IARF_Request_Idempotency_Store();
        if ( $key !== '' ) { $claim = $store->claim( $user_id, 'POST:/iarf/v1/members/me/personal-meetings', $key, $params ); if ( is_wp_error( $claim ) && 'idempotency_recovery_required' === $claim->get_error_code() ) $claim = $store->recover_ambiguous( $user_id, 'POST:/iarf/v1/members/me/personal-meetings', $key, $params ); if ( is_wp_error( $claim ) ) return $claim; if ( ! $claim->is_fresh() ) return $store->replay( $claim ); }
        $effect = ! empty( $params['generate_zoom'] ) && $claim ? $claim->effect_key( 'zoom' ) : '';
        if ( '' !== $effect ) {
            $owned = $this->row_by_zoom_effect( $effect );
            if ( $owned ) return $this->replay_owned_zoom_effect( $owned, $user_id, $claim, $store );
            $cleanup_state = $this->zoom_effect_cleanup_state( $effect );
            if ( $cleanup_state ) {
                $store->release( $claim );
                return new WP_Error( 'zoom_effect_retired', __( 'This key belonged to a private meeting that entered Zoom cleanup and cannot be reused. Use a new key only for an intentionally new meeting.', 'iarf-network' ), [ 'status'=>409, 'cleanup_state'=>$cleanup_state ] );
            }
        }
        $zoom = $this->zoom_data( $title, $start, max( 1, min( 1440, (int) ( $params['duration_minutes'] ?? 60 ) ) ), $timezone, ! empty( $params['generate_zoom'] ), $params, $effect );
        if ( is_wp_error( $zoom ) ) { if ( $claim ) { if ( ( method_exists( $claim, 'is_recovery' ) && $claim->is_recovery() ) || $this->zoom_error_ambiguous( $zoom ) ) $store->mark_ambiguous( $claim ); else $store->release( $claim ); } return $zoom; }
        $zoom['zoom_effect_key'] = $effect;
        global $wpdb; $now = current_time( 'mysql', true );
        $ok = $wpdb->insert( $this->table('meetings'), [ 'owner_user_id'=>$user_id, 'title'=>$title, 'description'=>wp_kses_post( $params['description'] ?? '' ), 'agenda'=>wp_kses_post( $agenda ), 'status'=>!empty($zoom['zoom_created'])?'creating':'scheduled', 'start_at'=>$start, 'timezone'=>$timezone, 'duration_minutes'=>max(1,min(1440,(int)($params['duration_minutes']??60))), 'zoom_meeting_id'=>$zoom['zoom_meeting_id'], 'zoom_join_url'=>$zoom['zoom_join_url'], 'zoom_start_url'=>$zoom['zoom_start_url'], 'zoom_passcode'=>$zoom['zoom_passcode'], 'zoom_created'=>$zoom['zoom_created'], 'zoom_effect_key'=>''!==$effect?$effect:null, 'created_at'=>$now, 'updated_at'=>$now ] );
        if ( false === $ok ) { if(''!==$effect&&($owned=$this->row_by_zoom_effect($effect)))return $this->replay_owned_zoom_effect($owned,$user_id,$claim,$store);$cleanup=$this->cleanup_generated_zoom($zoom,'meeting_insert_failed');if(is_wp_error($cleanup))return $cleanup;if($claim)$store->release($claim);return new WP_Error( 'personal_meeting_create_failed', __( 'Could not create the private meeting.', 'iarf-network' ), [ 'status' => 500, 'zoom_cleanup_pending'=>is_int($cleanup) ] ); }
        $id = (int) $wpdb->insert_id;
        $participants = $this->replace_participants( $id, (array) ( $params['participant_user_ids'] ?? [] ), $user_id, true );
        if ( is_wp_error( $participants ) ) { $cleanup=$this->cleanup_generated_zoom($zoom,'participant_write_failed');if(is_wp_error($cleanup)){$wpdb->update($this->table('meetings'),['status'=>'cleanup_pending'],['id'=>$id]);return $cleanup;}if(!$this->compensate_create($id))return new WP_Error('personal_meeting_cleanup_failed',__( 'The private meeting could not be rolled back safely.', 'iarf-network' ),['status'=>503,'meeting_id'=>$id]);if($claim)$store->release($claim);return new WP_Error($participants->get_error_code(),$participants->get_error_message(),array_merge((array)$participants->get_error_data(),['zoom_cleanup_pending'=>is_int($cleanup)])); }
        foreach ( (array) ( $params['artifacts'] ?? [] ) as $artifact ) { $result = $this->create_artifact( $id, (array) $artifact, $user_id ); if ( is_wp_error( $result ) ) { $cleanup=$this->cleanup_generated_zoom($zoom,'artifact_write_failed');if(is_wp_error($cleanup)){$wpdb->update($this->table('meetings'),['status'=>'cleanup_pending'],['id'=>$id]);return $cleanup;}if(!$this->compensate_create($id))return new WP_Error('personal_meeting_cleanup_failed',__( 'The private meeting could not be rolled back safely.', 'iarf-network' ),['status'=>503,'meeting_id'=>$id]);if($claim)$store->release($claim);return new WP_Error($result->get_error_code(),$result->get_error_message(),array_merge((array)$result->get_error_data(),['zoom_cleanup_pending'=>is_int($cleanup)])); } }
        if ( ! empty( $zoom['zoom_created'] ) && false === $wpdb->update( $this->table('meetings'), [ 'status'=>'scheduled', 'updated_at'=>current_time('mysql',true) ], [ 'id'=>$id, 'status'=>'creating' ] ) ) { $cleanup=$this->cleanup_generated_zoom($zoom,'meeting_finalize_failed');if(is_wp_error($cleanup)){$wpdb->update($this->table('meetings'),['status'=>'cleanup_pending'],['id'=>$id]);return $cleanup;}if(!$this->compensate_create($id))return new WP_Error('personal_meeting_cleanup_failed',__( 'The private meeting could not be rolled back safely.', 'iarf-network' ),['status'=>503,'meeting_id'=>$id]);if($claim)$store->release($claim);return new WP_Error('personal_meeting_create_failed',__( 'Could not finalize the private meeting.', 'iarf-network' ),['status'=>500,'zoom_cleanup_pending'=>is_int($cleanup)]); }
        $response = $this->get( $id, $user_id );
        if ( $claim && is_array( $response ) && ! ( new IARF_Request_Idempotency_Store() )->complete( $claim, $response, 201 ) ) return new WP_Error( 'idempotency_store_failed', __( 'The meeting was created but its idempotent response could not be saved.', 'iarf-network' ), [ 'status'=>500 ] );
        return $response;
    }
    public function update( $meeting_id, array $params, $user_id = 0 ) {
        $meeting = $this->row( $meeting_id ); if ( is_wp_error( $meeting ) ) return $meeting; $user_id=absint($user_id?:get_current_user_id());
        if ( (int)$meeting->owner_user_id !== $user_id ) return new WP_Error('rest_forbidden',__( 'Only the owner can update this private meeting.', 'iarf-network' ),['status'=>403]);
        if ( ! empty( $params['schedule_mode'] ) && 'date' !== sanitize_key( $params['schedule_mode'] ) ) return new WP_Error('personal_meeting_poll_unsupported',__( 'Private meeting scheduling polls are not available yet.', 'iarf-network' ),['status'=>422]);
        $data=['updated_at'=>current_time('mysql',true)];
        if(array_key_exists('title',$params)){ $v=sanitize_text_field($params['title']); if(''===$v)return new WP_Error('missing_title',__( 'Meeting title is required.', 'iarf-network' ),['status'=>400]);$data['title']=$v; }
        if(array_key_exists('description',$params))$data['description']=wp_kses_post($params['description']); if(array_key_exists('agenda',$params)){if(!is_string($params['agenda'])||$this->text_length($params['agenda'])>self::MAX_ZOOM_AGENDA_LENGTH)return new WP_Error('invalid_agenda',__( 'Private meeting agenda must be a string of at most 1922 characters.', 'iarf-network' ),['status'=>400]);$data['agenda']=wp_kses_post($params['agenda']);}
        if(array_key_exists('start_at',$params)){ $v=$this->start_at($params['start_at']); if(!$v)return new WP_Error('invalid_start',__( 'Use a future RFC3339 start time with an explicit UTC offset.', 'iarf-network' ),['status'=>400]);$data['start_at']=$v; }
        if(array_key_exists('timezone',$params)){ $v=sanitize_text_field($params['timezone']);if(!iarf_is_valid_iana_timezone($v))return new WP_Error('invalid_timezone',__( 'Choose a valid IANA timezone.', 'iarf-network' ),['status'=>400]);$data['timezone']=$v; }
        if(array_key_exists('duration_minutes',$params))$data['duration_minutes']=max(1,min(1440,(int)$params['duration_minutes']));
        if(!empty($meeting->zoom_created)&&array_intersect(['title','agenda','start_at','timezone','duration_minutes'],array_keys($params)))return new WP_Error('generated_zoom_schedule_immutable',__( 'Delete and recreate a generated-Zoom private meeting to change its title, agenda, or schedule.', 'iarf-network' ),['status'=>409]);
        $zoom_changes=$this->zoom_changes($meeting,$params);
        if(is_wp_error($zoom_changes))return $zoom_changes;
        if(is_array($zoom_changes))$data=array_merge($data,$zoom_changes);
        elseif(!empty($params['generate_zoom'])&&empty($meeting->zoom_meeting_id)){ return new WP_Error('zoom_generation_create_only',__( 'Generate Zoom while creating the meeting; update-time generation is disabled to prevent duplicates.', 'iarf-network' ),['status'=>409]);}
        $moves           = $this->moves_upcoming_meeting( $meeting, $data );
        $invitees_before = $moves ? $this->invitee_ids( (int) $meeting->id, (int) $meeting->owner_user_id ) : [];
        global $wpdb;$updated=$wpdb->update($this->table('meetings'),$data,['id'=>(int)$meeting->id]);if(false===$updated)return new WP_Error('personal_meeting_update_failed',__( 'Could not update the private meeting.', 'iarf-network' ),['status'=>500]);
        if(array_key_exists('participant_user_ids',$params)){ $r=$this->replace_participants((int)$meeting->id,(array)$params['participant_user_ids'],$user_id,true);if(is_wp_error($r))return $r; }
        if ( $moves ) $this->notify_moved( $meeting, $data, $user_id, array_values( array_intersect( $invitees_before, $this->invitee_ids( (int) $meeting->id, (int) $meeting->owner_user_id ) ) ) );
        $response = $this->get($meeting_id,$user_id);
        /** Fires after a private meeting has been updated, had its participants changed or been deleted. */
        do_action( 'iarf_personal_meeting_changed', (int) $meeting_id, 'updated' );
        return $response;
    }
    /**
     * The Zoom columns an update writes, or null when the sent values equal the stored ones.
     * A field that was not sent keeps its stored value. A generated Zoom meeting is deleted only when
     * the request asks for the replacement and sends the link that takes its place.
     */
    private function zoom_changes( $meeting, array $params ) {
        $join_sent = array_key_exists( 'zoom_join_url', $params );
        if ( ! $join_sent && ! array_key_exists( 'zoom_passcode', $params ) ) return null;
        $join_input = $join_sent ? (string) $params['zoom_join_url'] : '';
        if ( '' !== $join_input && ! $this->valid_external_url( esc_url_raw( $join_input ) ) ) return new WP_Error( 'invalid_zoom_join_url', __( 'Provide a valid HTTPS meeting URL.', 'iarf-network' ), [ 'status' => 400 ] );
        $join = $join_sent ? esc_url_raw( $join_input ) : (string) $meeting->zoom_join_url;
        $passcode = array_key_exists( 'zoom_passcode', $params ) ? sanitize_text_field( (string) $params['zoom_passcode'] ) : (string) $meeting->zoom_passcode;
        if ( $join === (string) $meeting->zoom_join_url && $passcode === (string) $meeting->zoom_passcode ) return null;
        if ( ! empty( $meeting->zoom_created ) ) {
            if ( empty( $params['replace_generated_zoom'] ) ) return new WP_Error( 'generated_zoom_replacement_required', __( 'Changing the link or passcode of a generated Zoom meeting deletes that Zoom meeting. Send replace_generated_zoom with the new link to confirm.', 'iarf-network' ), [ 'status' => 409 ] );
            if ( ! $join_sent ) return new WP_Error( 'generated_zoom_replacement_link_required', __( 'Send zoom_join_url with replace_generated_zoom: the new link replaces the generated Zoom meeting.', 'iarf-network' ), [ 'status' => 400 ] );
            if ( ! empty( $meeting->zoom_meeting_id ) ) {
                $cleanup = $this->cleanup_generated_zoom( [ 'zoom_created' => 1, 'zoom_meeting_id' => (string) $meeting->zoom_meeting_id, 'zoom_effect_key' => (string) $meeting->zoom_effect_key ], 'manual_zoom_replacement' );
                if ( is_wp_error( $cleanup ) ) return $cleanup;
            }
        }
        return [ 'zoom_join_url' => $join, 'zoom_passcode' => $passcode, 'zoom_meeting_id' => '', 'zoom_start_url' => '', 'zoom_created' => 0, 'zoom_effect_key' => null ];
    }
    public function delete( $meeting_id, $user_id = 0 ) { $meeting=$this->row($meeting_id);if(is_wp_error($meeting))return $meeting;$user_id=absint($user_id?:get_current_user_id());if((int)$meeting->owner_user_id!==$user_id)return new WP_Error('rest_forbidden',__( 'Only the owner can delete this private meeting.', 'iarf-network' ),['status'=>403]);global $wpdb;$lock_name='iarf_pm_delete_'.(int)$meeting->id;$locked=(int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock_name));if(1!==$locked)return new WP_Error('personal_meeting_delete_in_progress',__( 'This private meeting is already being deleted.', 'iarf-network' ),['status'=>409]);try{$meeting=$this->row($meeting_id);if(is_wp_error($meeting))return $meeting;return $this->delete_locked($meeting,$user_id);}finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock_name));} }
    public function list_participants( $meeting_id, $user_id=0 ) { $meeting=$this->row($meeting_id);if(is_wp_error($meeting))return $meeting;if((int)$meeting->owner_user_id!==absint($user_id?:get_current_user_id()))return new WP_Error('rest_forbidden',__( 'Only the owner can view the private participant list.', 'iarf-network' ),['status'=>403]);global $wpdb;$rows=(array)$wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->table('participants')} WHERE meeting_id=%d AND status IN ('invited','accepted','active') ORDER BY id ASC",(int)$meeting->id));return array_map(function($row){$u=get_userdata((int)$row->user_id);return ['user_id'=>(int)$row->user_id,'name'=>$u?$u->display_name:'Member','role'=>(string)$row->role,'status'=>(string)$row->status,'invited_by'=>(int)$row->invited_by];},$rows); }
    public function replace_participants( $meeting_id, array $user_ids, $actor_id=0, $notify=true ) { $meeting=$this->row($meeting_id);if(is_wp_error($meeting))return $meeting;$actor_id=absint($actor_id?:get_current_user_id());if((int)$meeting->owner_user_id!==$actor_id)return new WP_Error('rest_forbidden',__( 'Only the owner can manage private participants.', 'iarf-network' ),['status'=>403]);$ids=[];foreach($user_ids as $candidate){$id=absint($candidate);if(!$this->is_eligible_participant($id,(int)$meeting->owner_user_id))return new WP_Error('invalid_personal_meeting_participant',__( 'Every participant must be an approved Network member other than the owner.', 'iarf-network' ),['status'=>400]);$ids[]=$id;}$ids=array_values(array_unique($ids));global $wpdb;$existing=(array)$wpdb->get_col($wpdb->prepare("SELECT user_id FROM {$this->table('participants')} WHERE meeting_id=%d AND status IN ('invited','accepted','active')",(int)$meeting->id));$new=array_values(array_diff($ids,array_map('intval',$existing)));$removed=array_values(array_diff(array_map('intval',$existing),$ids));$now=current_time('mysql',true);$wpdb->query('START TRANSACTION');foreach($ids as $id){$written=$wpdb->query($wpdb->prepare("INSERT INTO {$this->table('participants')} (meeting_id,user_id,role,status,invited_by,created_at,updated_at) VALUES (%d,%d,'invitee','invited',%d,%s,%s) ON DUPLICATE KEY UPDATE status='invited',invited_by=VALUES(invited_by),updated_at=VALUES(updated_at)",(int)$meeting->id,$id,$actor_id,$now,$now));if(false===$written){$wpdb->query('ROLLBACK');return new WP_Error('personal_meeting_participants_failed',__( 'Could not update private meeting participants.', 'iarf-network' ),['status'=>500]);}}if($removed){$placeholders=implode(',',array_fill(0,count($removed),'%d'));$written=$wpdb->query($wpdb->prepare("UPDATE {$this->table('participants')} SET status='revoked',updated_at=%s WHERE meeting_id=%d AND user_id IN ({$placeholders})",array_merge([$now,(int)$meeting->id],$removed)));if(false===$written){$wpdb->query('ROLLBACK');return new WP_Error('personal_meeting_participants_failed',__( 'Could not update private meeting participants.', 'iarf-network' ),['status'=>500]);}}if(false===$wpdb->query('COMMIT'))return new WP_Error('personal_meeting_participants_failed',__( 'Could not update private meeting participants.', 'iarf-network' ),['status'=>500]);if($removed)IARF_Personal_Meeting_Notices::clear_unread((int)$meeting->id,$removed);
        /** Fires when the owner took people off a private meeting. */
        if($removed)do_action('iarf_personal_meeting_participants_removed',(int)$meeting->id,$removed);
        if($notify&&$new)$this->notify_invitees((int)$meeting->id,$new,$actor_id);do_action('iarf_personal_meeting_changed',(int)$meeting->id,'updated');return $this->list_participants((int)$meeting->id,$actor_id); }
    public function create_artifact( $meeting_id, array $params, $user_id=0 ) { $meeting=$this->row($meeting_id);if(is_wp_error($meeting))return $meeting;if((int)$meeting->owner_user_id!==absint($user_id?:get_current_user_id()))return new WP_Error('rest_forbidden',__( 'Only the owner can add private meeting artifacts.', 'iarf-network' ),['status'=>403]);$url=esc_url_raw($params['url']??'');if(!$this->valid_external_url($url))return new WP_Error('invalid_artifact_url',__( 'Private meetings currently support a valid HTTPS external artifact URL.', 'iarf-network' ),['status'=>400]);$kind=function_exists('iarf_meetings_sanitize_artifact_kind')?iarf_meetings_sanitize_artifact_kind($params['kind']??'other'):'other';global $wpdb;$now=current_time('mysql',true);$inserted=$wpdb->insert($this->table('artifacts'),['meeting_id'=>(int)$meeting->id,'kind'=>$kind,'title'=>sanitize_text_field($params['title']??ucfirst($kind)),'provider'=>'external','url'=>$url,'sort_order'=>(int)($params['sort_order']??0),'created_by'=>absint($user_id?:get_current_user_id()),'created_at'=>$now,'updated_at'=>$now]);if(false===$inserted)return new WP_Error('personal_meeting_artifact_failed',__( 'Could not add the private meeting artifact.', 'iarf-network' ),['status'=>500]);return ['id'=>(int)$wpdb->insert_id,'meeting_id'=>(int)$meeting->id,'kind'=>$kind,'title'=>sanitize_text_field($params['title']??ucfirst($kind)),'provider'=>'external','url'=>$url]; }
    private function format( $row, $artifacts, $actor ) { global $wpdb;$is_owner=(int)$row->owner_user_id===(int)$actor;$data=['id'=>(int)$row->id,'scope'=>'personal','title'=>html_entity_decode((string)$row->title,ENT_QUOTES,'UTF-8'),'description'=>(string)$row->description,'agenda'=>(string)$row->agenda,'status'=>(string)$row->status,'start_at'=>gmdate('c',strtotime($row->start_at.' UTC')),'timezone'=>(string)$row->timezone,'duration_minutes'=>(int)$row->duration_minutes,'zoom_meeting_id'=>(string)$row->zoom_meeting_id,'zoom_join_url'=>(string)$row->zoom_join_url,'zoom_passcode'=>(string)$row->zoom_passcode,'zoom_created'=>!empty($row->zoom_created),'owner_user_id'=>(int)$row->owner_user_id,'can_manage'=>$is_owner,'can_view'=>true,'created_at'=>gmdate('c',strtotime($row->created_at.' UTC')),'updated_at'=>gmdate('c',strtotime($row->updated_at.' UTC'))];if($artifacts){$data['artifacts']=array_map(fn($a)=>['id'=>(int)$a->id,'kind'=>(string)$a->kind,'title'=>(string)$a->title,'provider'=>(string)$a->provider,'url'=>(string)$a->url,'sort_order'=>(int)$a->sort_order],(array)$wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->table('artifacts')} WHERE meeting_id=%d ORDER BY sort_order,id",(int)$row->id)));}return $data; }
    private function start_at($value){$value=trim((string)$value);if(!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})$/',$value))return '';try{$date=new DateTimeImmutable($value);$errors=DateTimeImmutable::getLastErrors();if(is_array($errors)&&((int)$errors['warning_count']>0||(int)$errors['error_count']>0))return '';if($date->getTimestamp()<=time())return '';return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');}catch(Exception $e){return '';}}
    private function zoom_error_ambiguous($error){$data=(array)$error->get_error_data();return !empty($data['retryable'])||in_array($error->get_error_code(),['http_request_failed','zoom_create_failed','zoom_idempotency_lookup_failed','zoom_idempotency_lookup_incomplete'],true);}
    private function compensate_create($id){global $wpdb;$wpdb->query('START TRANSACTION');if(false===$wpdb->delete($this->table('artifacts'),['meeting_id'=>(int)$id])||false===$wpdb->delete($this->table('participants'),['meeting_id'=>(int)$id])||false===$wpdb->delete($this->table('meetings'),['id'=>(int)$id])){$wpdb->query('ROLLBACK');return false;}return false!==$wpdb->query('COMMIT');}
    private function cleanup_generated_zoom(array $zoom,$reason){if(empty($zoom['zoom_created'])||empty($zoom['zoom_meeting_id']))return true;$meeting_id=sanitize_text_field((string)$zoom['zoom_meeting_id']);$deleted=class_exists('IARF_LMS_Zoom_Service')?(new IARF_LMS_Zoom_Service())->delete_meeting($meeting_id):new WP_Error('zoom_cleanup_unavailable',__( 'Zoom cleanup is unavailable.', 'iarf-network' ));if(!is_wp_error($deleted))return true;$cleanup_id=class_exists('IARF_Personal_Meeting_Zoom_Cleanup_Service')?IARF_Personal_Meeting_Zoom_Cleanup_Service::enqueue($meeting_id,$reason,(string)($zoom['zoom_effect_key']??'')):false;if($cleanup_id)return (int)$cleanup_id;return new WP_Error('zoom_cleanup_not_recorded',__( 'The generated Zoom meeting could not be deleted and durable cleanup could not be recorded.', 'iarf-network' ),['status'=>503,'retryable'=>true]);}
    private function delete_locked($meeting,$user_id){if((int)$meeting->owner_user_id!==(int)$user_id)return new WP_Error('rest_forbidden',__( 'Only the owner can delete this private meeting.', 'iarf-network' ),['status'=>403]);global $wpdb;$previous_status=(string)$meeting->status;if('deleting'!==$previous_status){$marked=$wpdb->update($this->table('meetings'),['status'=>'deleting','updated_at'=>current_time('mysql',true)],['id'=>(int)$meeting->id,'status'=>$previous_status]);if(1!==$marked)return new WP_Error('personal_meeting_delete_in_progress',__( 'This private meeting changed while deletion was starting. Retry.', 'iarf-network' ),['status'=>409]);}$cleanup=$this->cleanup_generated_zoom(['zoom_created'=>!empty($meeting->zoom_created),'zoom_meeting_id'=>(string)$meeting->zoom_meeting_id,'zoom_effect_key'=>(string)$meeting->zoom_effect_key],'meeting_deleted');if(is_wp_error($cleanup)){if('deleting'!==$previous_status)$wpdb->update($this->table('meetings'),['status'=>$previous_status,'updated_at'=>current_time('mysql',true)],['id'=>(int)$meeting->id,'status'=>'deleting']);return $cleanup;}$cancel_to=$this->cancel_recipients($meeting);$wpdb->query('START TRANSACTION');if(false===$wpdb->delete($this->table('artifacts'),['meeting_id'=>(int)$meeting->id])||false===$wpdb->delete($this->table('participants'),['meeting_id'=>(int)$meeting->id])||false===$wpdb->delete($this->table('meetings'),['id'=>(int)$meeting->id])){$wpdb->query('ROLLBACK');return new WP_Error('personal_meeting_delete_failed',__( 'Could not fully delete the private meeting.', 'iarf-network' ),['status'=>500]);}if(false===$wpdb->query('COMMIT'))return new WP_Error('personal_meeting_delete_failed',__( 'Could not fully delete the private meeting.', 'iarf-network' ),['status'=>500]);IARF_Personal_Meeting_Notices::clear_unread((int)$meeting->id);if($cancel_to)IARF_Personal_Meeting_Notices::cancelled((int)$meeting->id,$cancel_to,(int)$user_id,html_entity_decode((string)$meeting->title,ENT_QUOTES,'UTF-8'),(string)$meeting->start_at);do_action('iarf_personal_meeting_changed',(int)$meeting->id,'deleted');return ['success'=>true,'zoom_cleanup_pending'=>is_int($cleanup)];}
    private function row_by_zoom_effect($effect){if(''===(string)$effect)return null;global $wpdb;return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table('meetings')} WHERE zoom_effect_key=%s LIMIT 1",(string)$effect));}
    private function zoom_effect_cleanup_state($effect){if(''===(string)$effect)return '';global $wpdb;$table=$this->table('zoom_cleanup');return (string)$wpdb->get_var($wpdb->prepare("SELECT state FROM {$table} WHERE zoom_effect_key=%s LIMIT 1",(string)$effect));}
    private function replay_owned_zoom_effect($meeting,$user_id,$claim,$store){if((int)$meeting->owner_user_id!==(int)$user_id){$store->release($claim);return new WP_Error('zoom_effect_conflict',__( 'The Zoom effect is already owned by another private meeting.', 'iarf-network' ),['status'=>409]);}if(!in_array((string)$meeting->status,['scheduled','completed'],true)){$store->release($claim);return new WP_Error('idempotency_in_progress',__( 'The matching private meeting is still being created or deleted. Retry with the same key later.', 'iarf-network' ),['status'=>409]);}$response=$this->get((int)$meeting->id,$user_id);if(is_wp_error($response)){$store->release($claim);return $response;}$response['idempotency_replay']=true;$response['replayed']=true;if(!$store->complete($claim,$response,201))return new WP_Error('idempotency_store_failed',__( 'The existing meeting was found but its idempotent response could not be saved.', 'iarf-network' ),['status'=>500]);return $response;}
    private function validate_secondary_inputs(array $params,$owner_id){if(!empty($params['generate_zoom'])&&!empty($params['zoom_join_url']))return new WP_Error('conflicting_zoom_source',__( 'Choose either generated Zoom or a manual meeting URL, not both.', 'iarf-network' ),['status'=>400]);if(isset($params['zoom_join_url'])&&(string)$params['zoom_join_url']!==''&&!$this->valid_external_url(esc_url_raw($params['zoom_join_url'])))return new WP_Error('invalid_zoom_join_url',__( 'Provide a valid HTTPS meeting URL.', 'iarf-network' ),['status'=>400]);$participants=[];foreach((array)($params['participant_user_ids']??[]) as $candidate){$id=absint($candidate);if(!$this->is_eligible_participant($id,$owner_id))return new WP_Error('invalid_personal_meeting_participant',__( 'Every participant must be an approved Network member other than the owner.', 'iarf-network' ),['status'=>400]);$participants[]=$id;}$participants=array_values(array_unique($participants));$artifacts=[];foreach((array)($params['artifacts']??[]) as $artifact){$url=is_array($artifact)?esc_url_raw($artifact['url']??''):'';if(!is_array($artifact)||!$this->valid_external_url($url))return new WP_Error('invalid_artifact_url',__( 'Every private meeting artifact must provide a valid HTTPS external URL.', 'iarf-network' ),['status'=>400]);$artifacts[]=$artifact;}return ['participant_user_ids'=>$participants,'artifacts'=>$artifacts];}
    private function is_eligible_participant($user_id,$owner_id){$user_id=absint($user_id);return $user_id>0&&$user_id!==(int)$owner_id&&get_userdata($user_id)&&(!function_exists('iarf_user_is_approved')||iarf_user_is_approved($user_id));}
    private function valid_external_url($url){return is_string($url)&&$url!==''&&'https'===strtolower((string)wp_parse_url($url,PHP_URL_SCHEME))&&!empty(wp_parse_url($url,PHP_URL_HOST));}
    private function text_length($value){return function_exists('mb_strlen')?mb_strlen((string)$value):strlen((string)$value);}
    private function zoom_data($title,$start,$duration,$timezone,$generate,array $params,$effect){if(!empty($params['zoom_join_url']))return ['zoom_meeting_id'=>'','zoom_join_url'=>esc_url_raw($params['zoom_join_url']),'zoom_start_url'=>'','zoom_passcode'=>sanitize_text_field($params['zoom_passcode']??''),'zoom_created'=>0];if(!$generate)return ['zoom_meeting_id'=>'','zoom_join_url'=>'','zoom_start_url'=>'','zoom_passcode'=>'','zoom_created'=>0];if(!class_exists('IARF_LMS_Zoom_Service'))return new WP_Error('zoom_unavailable',__( 'Zoom is not available for private meetings.', 'iarf-network' ),['status'=>503]);$created=(new IARF_LMS_Zoom_Service())->create_standalone_meeting(['topic'=>$title,'agenda'=>(string)($params['agenda']??''),'start_at'=>$start,'timezone'=>$timezone,'duration_minutes'=>$duration],$effect);if(is_wp_error($created))return $created;return ['zoom_meeting_id'=>sanitize_text_field($created['id']??''),'zoom_join_url'=>esc_url_raw($created['join_url']??''),'zoom_start_url'=>'','zoom_passcode'=>'','zoom_created'=>1];}
    /** The people still invited to a meeting. The owner is never one of them. */
    private function invitee_ids( $meeting_id, $owner_id ) {
        global $wpdb;
        $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$this->table('participants')} WHERE meeting_id=%d AND status IN ('invited','accepted','active')", (int) $meeting_id ) ) );
        return array_values( array_diff( array_unique( $ids ), [ (int) $owner_id ] ) );
    }

    /** True when an update changes the start of a meeting that has not started yet. The notice names only the start. */
    private function moves_upcoming_meeting( $meeting, array $data ) {
        return strtotime( $meeting->start_at . ' UTC' ) > time()
            && isset( $data['start_at'] ) && $data['start_at'] !== (string) $meeting->start_at;
    }

    /** Everyone still invited when a meeting is cancelled. Nobody is told about a meeting that has already ended. */
    private function cancel_recipients( $meeting ) {
        $ends_at = strtotime( $meeting->start_at . ' UTC' ) + 60 * (int) $meeting->duration_minutes;
        return $ends_at > time() ? $this->invitee_ids( (int) $meeting->id, (int) $meeting->owner_user_id ) : [];
    }

    /** Tells the people invited before the move, and still invited after it, about the new time. */
    private function notify_moved( $meeting, array $data, $actor_id, array $user_ids ) {
        if ( ! $user_ids ) return;
        $title = html_entity_decode( (string) ( $data['title'] ?? $meeting->title ), ENT_QUOTES, 'UTF-8' );
        IARF_Personal_Meeting_Notices::moved( (int) $meeting->id, $user_ids, (int) $actor_id, $title, (string) ( $data['start_at'] ?? $meeting->start_at ) );
    }

    private function notify_invitees($meeting_id,array $user_ids,$actor_id){if(!function_exists('bp_notifications_add_notification'))return;foreach($user_ids as $user_id){bp_notifications_add_notification(['user_id'=>(int)$user_id,'item_id'=>(int)$meeting_id,'secondary_item_id'=>(int)$actor_id,'component_name'=>'members','component_action'=>'personal_meeting_invited','date_notified'=>function_exists('bp_core_current_time')?bp_core_current_time():current_time('mysql',true),'is_new'=>1]);}/** Fires after members have been invited to a private meeting and their notifications added. */do_action('iarf_personal_meeting_invited',$meeting_id,$user_ids,$actor_id);}
}
