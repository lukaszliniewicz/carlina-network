<?php
/**
 * What a visitor's share links open in one published course.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An allow-list over one published snapshot: a row, attachment or track that
 * is not found in it, or belongs to no shared unit, stays closed.
 *
 * Callers ask for a grant only after the ordinary access rule has said no, and
 * pass it on by hand. Nothing here is reachable from can_view_content(), whose
 * answer for user 0 also decides what is public and may be cached.
 */
final class IARF_LMS_Share_Grant {
	/** Every field that lets someone into a live meeting. */
	const LIVE_FIELDS = array( 'zoom_join_url', 'zoom_passcode', 'manual_zoom_url', 'manual_zoom_passcode', 'zoom_meeting_id' );

	/**
	 * Unit id => its link, for links to one session.
	 *
	 * @var array<int,object>
	 */
	private $unit_links = array();

	/**
	 * The link to the whole item, when one is held.
	 *
	 * @var object|null
	 */
	private $whole_link = null;

	/**
	 * Published syllabus row id => unit id.
	 *
	 * @var array<int,int>
	 */
	private $unit_of_row;

	/**
	 * Published attachment id => syllabus row id (0 = the item's own materials).
	 *
	 * @var array<int,int>
	 */
	private $row_of_attachment = array();

	/**
	 * Build the grant.
	 *
	 * @param object[] $links    Live links of this course, already verified.
	 * @param array    $snapshot Published snapshot.
	 */
	private function __construct( array $links, array $snapshot ) {
		$this->unit_of_row = IARF_LMS_Unit_Progression::unit_map( (array) ( $snapshot['syllabus'] ?? array() ) );
		foreach ( (array) ( $snapshot['attachments'] ?? array() ) as $row ) {
			$row = (array) $row;
			$id  = (int) ( $row['id'] ?? 0 );
			if ( $id > 0 ) {
				$this->row_of_attachment[ $id ] = (int) ( $row['syllabus_id'] ?? 0 );
			}
		}
		foreach ( $links as $link ) {
			$unit_id = (int) $link->syllabus_id;
			if ( 0 === $unit_id ) {
				$this->whole_link = self::later( $this->whole_link, $link );
			} elseif ( ( $this->unit_of_row[ $unit_id ] ?? 0 ) === $unit_id ) {
				$this->unit_links[ $unit_id ] = self::later( $this->unit_links[ $unit_id ] ?? null, $link );
			}
			// A session that has left the published item opens nothing.
		}
	}

	/**
	 * The grant these links give over a snapshot, or null when they open nothing in it.
	 *
	 * @param object[]   $links    Live links of the snapshot's course.
	 * @param array|null $snapshot Published snapshot.
	 * @return self|null
	 */
	public static function over( array $links, $snapshot ) {
		if ( ! $links || ! is_array( $snapshot ) || empty( $snapshot['course'] ) ) {
			return null;
		}
		$grant = new self( $links, $snapshot );
		return $grant->whole_link || $grant->unit_links ? $grant : null;
	}

	/**
	 * Whether the whole item is shared.
	 *
	 * @return bool
	 */
	public function opens_whole() {
		return null !== $this->whole_link;
	}

	/**
	 * Whether a published session or time slot is shared.
	 *
	 * @param mixed $row_id Syllabus row id.
	 * @return bool
	 */
	public function opens_row( $row_id ) {
		$unit_id = $this->unit_of_row[ (int) $row_id ] ?? 0;
		return $unit_id > 0 && ( $this->opens_whole() || isset( $this->unit_links[ $unit_id ] ) );
	}

	/**
	 * Whether a published attachment is shared. The item's own materials
	 * belong to no session, so only a link to the whole item opens them.
	 *
	 * @param mixed $attachment_id Attachment id.
	 * @return bool
	 */
	public function opens_attachment( $attachment_id ) {
		$row_id = $this->row_of_attachment[ (int) $attachment_id ] ?? null;
		if ( null === $row_id ) {
			return false;
		}
		return 0 === $row_id ? $this->opens_whole() : $this->opens_row( $row_id );
	}

	/**
	 * Whether a published media track is shared.
	 *
	 * Sessions and attachments are numbered separately, so the kind of thing a
	 * track belongs to counts as much as its number.
	 *
	 * @param mixed $track Track row.
	 * @return bool
	 */
	public function opens_track( $track ) {
		$track = (array) $track;
		switch ( $track['entity_type'] ?? '' ) {
			case 'syllabus':
				return $this->opens_row( $track['entity_id'] ?? 0 );
			case 'attachment':
				return $this->opens_attachment( $track['entity_id'] ?? 0 );
			default:
				return false;
		}
	}

	/**
	 * Whether the visitor may also join this session's live meeting.
	 *
	 * @param mixed $row_id Syllabus row id.
	 * @return bool
	 */
	public function opens_live( $row_id ) {
		$unit_id = $this->unit_of_row[ (int) $row_id ] ?? 0;
		if ( $unit_id < 1 ) {
			return false;
		}
		return ( $this->whole_link && ! empty( $this->whole_link->include_live ) )
			|| ( isset( $this->unit_links[ $unit_id ] ) && ! empty( $this->unit_links[ $unit_id ]->include_live ) );
	}

	/**
	 * Whether a self-paced lock gives way: always on the session that was
	 * shared, and on a shared item for "finish the one before", which someone
	 * without an account can never do. A release date still holds.
	 *
	 * @param mixed      $row_id Syllabus row id.
	 * @param array|null $lock   The unit's lock.
	 * @return bool
	 */
	public function lifts_lock( $row_id, $lock ) {
		$unit_id = $this->unit_of_row[ (int) $row_id ] ?? 0;
		if ( $unit_id < 1 || null === $lock ) {
			return false;
		}
		return isset( $this->unit_links[ $unit_id ] ) || ( $this->opens_whole() && 'order' === ( $lock['reason'] ?? '' ) );
	}

	/**
	 * What the page needs to know: what is open, and until when.
	 *
	 * @return array{whole:string|null,units:array<int,array{id:int,expires_at:string}>}
	 */
	public function facts() {
		$units = array();
		foreach ( $this->unit_links as $unit_id => $link ) {
			$units[] = array(
				'id'         => $unit_id,
				'expires_at' => self::instant( $link->expires_at ),
			);
		}
		return array(
			'whole' => $this->whole_link ? self::instant( $this->whole_link->expires_at ) : null,
			'units' => $units,
		);
	}

	/**
	 * A stored UTC time as an instant.
	 *
	 * @param string $datetime UTC database time.
	 * @return string
	 */
	public static function instant( $datetime ) {
		return str_replace( ' ', 'T', (string) $datetime ) . 'Z';
	}

	/**
	 * Of two links to the same thing, the one to go by: live meetings first, then the later end.
	 *
	 * @param object|null $held  Link held so far.
	 * @param object      $other Another link.
	 * @return object
	 */
	private static function later( $held, $other ) {
		if ( null === $held ) {
			return $other;
		}
		$by_live = (int) ! empty( $other->include_live ) <=> (int) ! empty( $held->include_live );
		return 0 < ( $by_live ? $by_live : strcmp( (string) $other->expires_at, (string) $held->expires_at ) ) ? $other : $held;
	}
}
