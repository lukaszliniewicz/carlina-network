<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The one reading of `DELETE /iarf/v1/topics`: which topic, in which group.
 *
 * The policy repository, the permission callback, the mutation coordinator and
 * the handler all take `title` and `group_id` from here, so the group a request
 * is authorised for is the group it deletes in. They used to disagree:
 * `WP_REST_Request::get_param()` reads the JSON body, then the form body, then
 * the query string (and skips a null JSON value), while the handler read the JSON
 * body alone, and group 0 means the sitewide scope. A group admin sending
 * `?group_id=<own group>` with a JSON body naming a sitewide topic would have
 * been admitted by the callback and deleted the sitewide posts.
 *
 * A value given in more than one place must agree. A value that is not a plain
 * non-negative whole number is refused, not cast.
 */
final class IARF_Topic_Delete_Request {
    /**
     * Read the topic a request names.
     *
     * @param mixed $request A REST request, or a plain parameter array.
     * @return array{title:string,group_id:int}|WP_Error
     */
    public static function read( $request ) {
        $group_id = self::group( $request );
        if ( $group_id instanceof WP_Error ) return $group_id;

        $titles = [];
        foreach ( self::candidates( $request, 'title' ) as $value ) {
            if ( ! is_string( $value ) ) {
                return new WP_Error( 'invalid_title', 'Topic title must be text.', [ 'status' => 400 ] );
            }
            $titles[ $value ] = true;
        }
        if ( count( $titles ) > 1 ) {
            return new WP_Error( 'topic_title_conflict', 'The request names two different topic titles.', [ 'status' => 400 ] );
        }

        return [
            'title'    => $titles ? sanitize_text_field( (string) array_key_first( $titles ) ) : '',
            'group_id' => $group_id,
        ];
    }

    /**
     * Read only the group, for callers that never need the title.
     *
     * @param mixed $request A REST request, or a plain parameter array.
     * @return int|WP_Error Group ID, 0 for the sitewide scope.
     */
    public static function group( $request ) {
        $groups = [];
        foreach ( self::candidates( $request, 'group_id' ) as $value ) {
            if ( is_int( $value ) ) {
                $group_id = $value;
            } elseif ( is_float( $value ) && floor( $value ) === $value && abs( $value ) < 1e15 ) {
                $group_id = (int) $value;
            } elseif ( is_string( $value ) && preg_match( '/^\d{1,15}$/', trim( $value ) ) === 1 ) {
                $group_id = (int) trim( $value );
            } else {
                return new WP_Error( 'invalid_group_id', 'Group ID must be a whole number.', [ 'status' => 400 ] );
            }
            if ( $group_id < 0 ) {
                return new WP_Error( 'invalid_group_id', 'Group ID must be a whole number.', [ 'status' => 400 ] );
            }
            $groups[ $group_id ] = true;
        }
        if ( count( $groups ) > 1 ) {
            return new WP_Error( 'topic_group_conflict', 'The request names two different groups.', [ 'status' => 400 ] );
        }
        return $groups ? (int) array_key_first( $groups ) : 0;
    }

    /**
     * Every value a request supplies for one key, wherever it came from.
     * Null and the empty string mean "not given", as they do to get_param().
     *
     * @param mixed  $request A REST request, or a plain parameter array.
     * @param string $key     Parameter name.
     * @return array<int,mixed>
     */
    private static function candidates( $request, string $key ): array {
        if ( is_array( $request ) ) {
            $sources = [ $request ];
        } elseif ( is_object( $request ) && method_exists( $request, 'get_query_params' ) ) {
            // WordPress parses a form body (a DELETE included) into the body
            // parameters lazily, the first time get_param() or get_params() runs.
            // The permission callback runs before anything has, so force it:
            // every reader must see the same body.
            if ( method_exists( $request, 'get_params' ) ) $request->get_params();
            $sources = [
                method_exists( $request, 'get_json_params' ) ? $request->get_json_params() : null,
                method_exists( $request, 'get_body_params' ) ? $request->get_body_params() : null,
                $request->get_query_params(),
            ];
        } else {
            $sources = [];
        }

        $values = [];
        foreach ( $sources as $source ) {
            if ( ! is_array( $source ) || ! array_key_exists( $key, $source ) ) continue;
            $value = $source[ $key ];
            if ( $value === null || $value === '' ) continue;
            $values[] = $value;
        }
        return $values;
    }
}
