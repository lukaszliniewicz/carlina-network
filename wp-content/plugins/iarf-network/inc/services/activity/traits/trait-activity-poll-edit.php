<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Editing the poll of an activity: what an edit may send, and what it writes.
 *
 * Used by IARF_Activity_Write_Operations_Trait, which decides who may edit and whether votes exist.
 */
trait IARF_Activity_Poll_Edit_Trait {
/** @return true|WP_Error */
private function validate_activity_poll_edit( array $p_data ) {
    if ( array_key_exists( 'question', $p_data ) && '' === $this->activity_poll_text( $p_data['question'] ) ) {
        return new WP_Error( 'invalid_poll', __( 'A poll requires a question.', 'iarf-network' ), [ 'status' => 400, 'path' => '/poll/question' ] );
    }
    if ( array_key_exists( 'options', $p_data ) && count( $this->activity_poll_option_texts( $p_data['options'] ) ) < 2 ) {
        return new WP_Error( 'invalid_poll', __( 'A poll requires at least two non-empty options.', 'iarf-network' ), [ 'status' => 400, 'path' => '/poll/options' ] );
    }
    return true;
}

/**
 * What an edit would store: the poll's columns, and the option texts when they or their order differ.
 * A field the request leaves out keeps its stored value.
 *
 * @return array{poll: array<string, int|string>, options: string[]|null, changed: bool}
 */
private function activity_poll_edit_plan( int $poll_id, array $p_data ): array {
    global $wpdb;
    $stored = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_activity_polls WHERE id = %d", $poll_id ), ARRAY_A );
    $stored = is_array( $stored ) ? $stored : [];
    $flag   = static fn( string $key ): bool => ! empty( array_key_exists( $key, $p_data ) ? $p_data[ $key ] : ( $stored[ $key ] ?? 0 ) );

    $is_anonymous = $flag( 'is_anonymous' );
    $poll         = [
        'question'          => array_key_exists( 'question', $p_data ) ? $this->activity_poll_text( $p_data['question'] ) : (string) ( $stored['question'] ?? '' ),
        'is_anonymous'      => $is_anonymous ? 1 : 0,
        'is_multiple'       => $flag( 'is_multiple' ) ? 1 : 0,
        'max_choices'       => array_key_exists( 'max_choices', $p_data ) ? max( 0, (int) $p_data['max_choices'] ) : (int) ( $stored['max_choices'] ?? 0 ),
        'allow_vote_change' => ! $is_anonymous && $flag( 'allow_vote_change' ) ? 1 : 0,
    ];

    $options = null;
    if ( array_key_exists( 'options', $p_data ) ) {
        $options        = $this->activity_poll_option_texts( $p_data['options'] );
        $stored_options = $wpdb->get_col( $wpdb->prepare( "SELECT text FROM {$wpdb->prefix}iarf_activity_poll_options WHERE poll_id = %d ORDER BY sort_order, id", $poll_id ) );
        if ( $options === $stored_options ) $options = null;
    }

    $changed = null !== $options;
    foreach ( $poll as $column => $value ) {
        if ( (string) $value !== (string) ( $stored[ $column ] ?? '' ) ) $changed = true;
    }
    return [ 'poll' => $poll, 'options' => $options, 'changed' => $changed ];
}

private function activity_poll_edit_changes( int $poll_id, array $p_data ): bool {
    return $this->activity_poll_edit_plan( $poll_id, $p_data )['changed'];
}

/**
 * Writes the poll fields an edit sends, in one transaction. Options are replaced only when their texts or
 * their order change, so an unchanged poll keeps its option rows. A failed write rolls the whole poll back
 * and is reported.
 *
 * @return true|WP_Error
 */
private function update_activity_poll( int $poll_id, array $p_data ) {
    global $wpdb;
    $options_table = "{$wpdb->prefix}iarf_activity_poll_options";
    $plan          = $this->activity_poll_edit_plan( $poll_id, $p_data );

    $wpdb->query( 'START TRANSACTION' );
    try {
        if ( false === $wpdb->update( "{$wpdb->prefix}iarf_activity_polls", $plan['poll'], [ 'id' => $poll_id ] ) ) {
            throw new RuntimeException( 'The poll could not be saved.' );
        }

        if ( null !== $plan['options'] ) {
            if ( false === $wpdb->delete( $options_table, [ 'poll_id' => $poll_id ] ) ) {
                throw new RuntimeException( 'The poll options could not be replaced.' );
            }
            foreach ( $plan['options'] as $index => $text ) {
                if ( false === $wpdb->insert( $options_table, [ 'poll_id' => $poll_id, 'text' => $text, 'sort_order' => $index ] ) ) {
                    throw new RuntimeException( 'A poll option could not be saved.' );
                }
            }
        }

        if ( false === $wpdb->query( 'COMMIT' ) ) {
            throw new RuntimeException( 'The poll could not be committed.' );
        }
    } catch ( Exception $e ) {
        $wpdb->query( 'ROLLBACK' );
        return new WP_Error( 'poll_update_failed', __( 'Could not save the poll.', 'iarf-network' ), [ 'status' => 500 ] );
    }
    return true;
}

private function activity_poll_text( $value ): string {
    return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
}

private function activity_poll_option_texts( $options ): array {
    $texts = [];
    foreach ( (array) $options as $option ) {
        $text = $this->activity_poll_text( $option );
        if ( '' !== $text ) {
            $texts[] = $text;
        }
    }
    return $texts;
}
}
