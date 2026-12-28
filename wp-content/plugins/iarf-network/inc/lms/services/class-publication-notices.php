<?php
/** Tells the people who manage a course that a background publication needs their attention. */
if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_LMS_Publication_Notices {
	/**
	 * The users who may manage the course: its manager, its instructor and the active staff who may manage it.
	 *
	 * @param object $course Course row.
	 * @return int[]
	 */
	public static function course_manager_ids( $course ): array {
		$candidates = array( (int) ( $course->manager_user_id ?? 0 ), (int) ( $course->instructor_id ?? 0 ) );
		if ( class_exists( 'IARF_LMS_Course_Staff_Repository' ) ) {
			foreach ( ( new IARF_LMS_Course_Staff_Repository() )->list_for_course( (int) $course->id, false ) as $row ) {
				$candidates[] = (int) ( $row['user_id'] ?? 0 );
			}
		}
		$managers = array();
		foreach ( array_unique( array_filter( $candidates ) ) as $user_id ) {
			if ( IARF_LMS_Access_Policy::can_manage( $course, (int) $user_id ) ) $managers[] = (int) $user_id;
		}
		return $managers;
	}

	/**
	 * Tell the course's managers, once each, which Zoom meetings and calendar events of a publication may still exist.
	 *
	 * @param object $course Course row.
	 * @param array  $items  Each item has a kind ('zoom' or 'calendar') and the session title it was made for.
	 * @param string $source Key of this notice: a recipient never gets the same key twice.
	 */
	public static function remaining_work( $course, array $items, string $source ): void {
		foreach ( self::course_manager_ids( $course ) as $user_id ) {
			self::send_once( $user_id, $course, $source, static function () use ( $course, $items ) {
				$names = array();
				foreach ( $items as $item ) {
					$title = '' !== (string) $item['title'] ? (string) $item['title'] : __( 'an untitled session', 'iarf-network' );
					if ( 'zoom' === $item['kind'] ) {
						/* translators: %s: session title. */
						$names[] = sprintf( __( 'the Zoom meeting "%s"', 'iarf-network' ), $title );
					} else {
						/* translators: %s: session title. */
						$names[] = sprintf( __( 'the calendar event "%s"', 'iarf-network' ), $title );
					}
				}
				/* translators: %s: course title. */
				$subject = sprintf( __( 'Items from an unfinished publication of "%s" may still exist', 'iarf-network' ), (string) $course->title );
				/* translators: 1: course title, 2: list of items, such as "the Zoom meeting "Week 1"". */
				$intro = sprintf( __( 'Publishing "%1$s" was stopped before it went live. These could not be removed automatically and may still exist: %2$s.', 'iarf-network' ), (string) $course->title, implode( ', ', $names ) );
				$closing = __( 'Please check them and delete them by hand if they are not wanted. The published version of the course has not changed.', 'iarf-network' );
				return array(
					'subject' => $subject,
					'html'    => '<p>' . esc_html( $intro ) . '</p><p>' . esc_html( $closing ) . '</p>',
				);
			} );
		}
	}

	/**
	 * A background publication failed for good. The person who asked for it hears why, once by e-mail and once among
	 * their notifications, with a link to the course editor. Nobody else is told, and someone who can no longer manage the course gets no link to it.
	 *
	 * @param int    $course_id   Course the publication was for.
	 * @param int    $revision_id Revision that failed.
	 * @param string $code        Failure code.
	 * @param string $message     The reason, in words for the author.
	 */
	public static function failed_publication( $course_id, $revision_id, $code, $message ): void {
		global $wpdb;
		$course = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", (int) $course_id ) );
		$author = (int) $wpdb->get_var( $wpdb->prepare( "SELECT author_user_id FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE id = %d", (int) $revision_id ) );
		if ( ! $course || $author < 1 || ! IARF_LMS_Access_Policy::can_manage( $course, $author ) ) return;
		$reason = '' !== trim( (string) $message ) ? trim( (string) $message ) : __( 'The publication stopped before it could finish.', 'iarf-network' );
		self::send_once( $author, $course, 'publication_failed_' . (int) $revision_id, static function () use ( $course, $reason ) {
			/* translators: %s: course title. */
			$subject = sprintf( __( 'Publishing "%s" did not finish', 'iarf-network' ), (string) $course->title );
			/* translators: 1: course title, 2: the reason the publication stopped, in plain words. */
			$intro = sprintf( __( 'The course "%1$s" did not go live. %2$s', 'iarf-network' ), (string) $course->title, $reason );
			$closing = __( 'Open the course to see what needs changing, then publish it again.', 'iarf-network' );
			return array(
				'subject' => $subject,
				'html'    => '<p>' . esc_html( $intro ) . '</p><p>' . esc_html( $closing ) . '</p>',
			);
		} );
		if ( ! function_exists( 'bp_notifications_add_notification' ) || ! function_exists( 'iarf_notification_deliver_once' ) || ! iarf_notification_channel_is_enabled( $author, 'in_app', 0, 'transactional' ) ) return;
		iarf_notification_deliver_once( 'publication_failed_' . (int) $revision_id, (int) $course->id, $author, 'in_app', static function () use ( $author, $course, $revision_id ) {
			return false !== bp_notifications_add_notification( [
				'user_id'           => $author,
				'item_id'           => (int) $course->id,
				'secondary_item_id' => (int) $revision_id,
				'component_name'    => 'lms',
				'component_action'  => 'publication_failed',
				'date_notified'     => bp_core_current_time(),
				'is_new'            => 1,
			] );
		} );
	}

	/**
	 * Zoom has finished a recording of a session. The course's managers hear which session it is, once per recording.
	 * The recording's link is not passed on: a manager attaches the recording in the course editor.
	 *
	 * @param int    $course_id     Course of the session.
	 * @param int    $session_id    Session the recording belongs to.
	 * @param string $session_title Title of the session.
	 * @param string $recording_key Identifies the recording, so the same recording is announced once.
	 */
	public static function recording_ready( int $course_id, int $session_id, string $session_title, string $recording_key ): void {
		global $wpdb;
		$course = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ) );
		if ( ! $course ) return;
		foreach ( self::course_manager_ids( $course ) as $user_id ) {
			self::send_once( $user_id, $course, 'zoom_recording_' . $session_id . '_' . $recording_key, static function () use ( $course, $session_title ) {
				$title = '' !== $session_title ? $session_title : __( 'an untitled session', 'iarf-network' );
				/* translators: %s: session title. */
				$subject = sprintf( __( 'The recording of "%s" is ready', 'iarf-network' ), $title );
				/* translators: 1: session title, 2: course title. */
				$intro = sprintf( __( 'Zoom has finished recording "%1$s" in "%2$s". The recording is not added to the course automatically. Open the course in the editor to attach it, if you want it on the course page.', 'iarf-network' ), $title, (string) $course->title );
				return array(
					'subject' => $subject,
					'html'    => '<p>' . esc_html( $intro ) . '</p>',
				);
			} );
		}
	}

	/** The course editor, where the managers can check the course. Like the staff app, it uses the slug, or the id without one. */
	public static function course_editor_url( $course ): string {
		$key = '' !== (string) $course->slug ? (string) $course->slug : (string) (int) $course->id;
		return home_url( '/network/courses/' . rawurlencode( $key ) . '/manage/content' );
	}

	/**
	 * Deliver one notice by e-mail, once per recipient, in the recipient's language.
	 *
	 * @param callable $compose Returns the subject and the HTML body; it runs in the recipient's language.
	 */
	private static function send_once( int $user_id, $course, string $source, callable $compose ): void {
		$user = get_userdata( $user_id );
		if ( ! $user || ! function_exists( 'iarf_notification_deliver_once' ) || ! function_exists( 'iarf_send_notification_email' ) || ! function_exists( 'iarf_notification_channel_is_enabled' ) ) {
			error_log( 'iarf-network: publication notice not sent: the e-mail kernel is unavailable.' );
			return;
		}
		if ( ! iarf_notification_channel_is_enabled( $user_id, 'email', 0, 'transactional' ) ) return;
		$link = self::course_editor_url( $course );
		$wording = static function () use ( $compose ) {
			// Every word of the notice, labels included, is chosen in the recipient's locale.
			return $compose() + array(
				'header_label' => __( 'Course', 'iarf-network' ),
				'button_text'  => __( 'Open the course', 'iarf-network' ),
				'footer_note'  => __( 'You received this email because you manage this course.', 'iarf-network' ),
			);
		};
		iarf_notification_deliver_once( $source, (int) $course->id, $user_id, 'email', static function () use ( $user, $user_id, $wording, $link ) {
			$mail = class_exists( 'IARF_Mail_Locale' ) ? IARF_Mail_Locale::in_locale( $user_id, $wording ) : $wording();
			return iarf_send_notification_email( [
				'stream'             => 'activity',
				'to'                 => $user->user_email,
				'subject'            => $mail['subject'],
				'display_title'      => $mail['subject'],
				'header_label'       => $mail['header_label'],
				'content'            => $mail['html'],
				'link'               => $link,
				'button_text'        => $mail['button_text'],
				'target_user'        => $user,
				'show_author_header' => false,
				'footer_link'        => home_url( '/network/members/me/settings/notifications' ),
				'footer_note'        => $mail['footer_note'],
			] );
		} );
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'iarf_lms_publication_failed', array( 'IARF_LMS_Publication_Notices', 'failed_publication' ), 10, 4 );
}
