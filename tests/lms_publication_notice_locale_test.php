<?php
/**
 * Publication notices are worded in each recipient's language: subject, body, labels, button and footer.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';

/** Answers by locale as the real class does: the callback runs with the recipient's locale in force. */
class IARF_Mail_Locale {
	public static function in_locale( int $user_id, callable $callback ) {
		$previous = $GLOBALS['lifecycle_locale'] ?? '';
		$GLOBALS['lifecycle_locale'] = $GLOBALS['lifecycle_user_locales'][ $user_id ] ?? 'en_US';
		try {
			return $callback();
		} finally {
			$GLOBALS['lifecycle_locale'] = $previous;
		}
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-notices.php';

function notice_locale_check( $actual, $expected, string $message ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( 'Publication notice locale: ' . $message . ' Expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . '.' );
	}
}

function notice_locale_mail_to( array $mails, string $address ): array {
	foreach ( $mails as $mail ) {
		if ( $address === $mail['to'] ) return $mail;
	}
	throw new RuntimeException( 'Publication notice locale: no mail went to ' . $address . '.' );
}

// Manager 7 reads Polish, instructor 9 reads English. The Polish table holds the words of every notice sent here.
$GLOBALS['lifecycle_user_locales'] = array( 7 => 'pl_PL' );
$GLOBALS['lifecycle_translations']['pl_PL'] = array(
	'Course'                                                   => 'Kurs',
	'Open the course'                                          => 'Otwórz kurs',
	'You received this email because you manage this course.'  => 'Otrzymujesz tę wiadomość, ponieważ zarządzasz tym kursem.',
	'Items from an unfinished publication of "%s" may still exist' => 'Elementy niedokończonej publikacji „%s” mogą jeszcze istnieć',
	'Publishing "%s" did not finish'                           => 'Publikacja „%s” nie została ukończona',
	'Publishing "%1$s" was stopped before it went live. These could not be removed automatically and may still exist: %2$s.' => 'Publikacja „%1$s” została przerwana przed udostępnieniem. Tych elementów nie udało się usunąć automatycznie i mogą jeszcze istnieć: %2$s.',
	'Please check them and delete them by hand if they are not wanted. The published version of the course has not changed.' => 'Sprawdź je i usuń ręcznie, jeśli nie są potrzebne. Opublikowana wersja kursu się nie zmieniła.',
	'the calendar event "%s"'                                  => 'wydarzenie w kalendarzu „%s”',
	'The course "%1$s" did not go live. %2$s'                  => 'Kurs „%1$s” nie został udostępniony. %2$s',
	'Open the course to see what needs changing, then publish it again.' => 'Otwórz kurs, zobacz, co trzeba zmienić, i opublikuj go ponownie.',
);

$db = new Publication_Lifecycle_Database();
$GLOBALS['wpdb'] = $db;
lifecycle_seed( $db );
$courses   = $db->prefix . 'iarf_lms_courses';
$revisions = $db->prefix . 'iarf_lms_course_revisions';
$db->update( $courses, array( 'instructor_id' => 9 ), array( 'id' => 5 ) );
$course = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d', $courses, 5 ) );

// Both managers hear about leftovers of an undo: the Polish manager in Polish, the English one in English.
IARF_LMS_Publication_Notices::remaining_work( $course, array( array( 'kind' => 'calendar', 'title' => 'Session one' ) ), 'undo_locale' );
$polish = notice_locale_mail_to( $GLOBALS['lifecycle_mail'], 'manager7@example.test' );
notice_locale_check( $polish['header_label'], 'Kurs', 'the label of a Polish manager\'s notice is not Polish' );
notice_locale_check( $polish['button_text'], 'Otwórz kurs', 'the button of a Polish manager\'s notice is not Polish' );
notice_locale_check( $polish['footer_note'], 'Otrzymujesz tę wiadomość, ponieważ zarządzasz tym kursem.', 'the footer of a Polish manager\'s notice is not Polish' );
notice_locale_check( str_contains( (string) $polish['subject'], 'Elementy niedokończonej publikacji' ), true, 'the subject of a Polish manager\'s notice is not Polish' );
notice_locale_check( str_contains( (string) $polish['content'], 'wydarzenie w kalendarzu „Session one”' ), true, 'the list of leftovers in a Polish manager\'s notice is not Polish' );

$english = notice_locale_mail_to( $GLOBALS['lifecycle_mail'], 'manager9@example.test' );
notice_locale_check( $english['header_label'], 'Course', 'the label of an English manager\'s notice is not English' );
notice_locale_check( $english['button_text'], 'Open the course', 'the button of an English manager\'s notice is not English' );
notice_locale_check( $english['footer_note'], 'You received this email because you manage this course.', 'the footer of an English manager\'s notice is not English' );

// The author's notice of a failed publication follows the author's language as well.
$db->insert( $revisions, array(
	'id' => 31, 'course_id' => 5, 'content_revision' => 3, 'revision_state' => 'failed',
	'payload' => '{}', 'checksum' => 'checksum-31', 'author_user_id' => 7,
) );
IARF_LMS_Publication_Notices::failed_publication( 5, 31, 'publication_attempts_exhausted', 'The job has used all its attempts.' );
$author = $GLOBALS['lifecycle_mail'][ count( $GLOBALS['lifecycle_mail'] ) - 1 ];
notice_locale_check( $author['to'], 'manager7@example.test', 'the failure notice did not go to the author' );
notice_locale_check( $author['button_text'], 'Otwórz kurs', 'the button of the failure notice is not in the author\'s language' );
notice_locale_check( $author['footer_note'], 'Otrzymujesz tę wiadomość, ponieważ zarządzasz tym kursem.', 'the footer of the failure notice is not in the author\'s language' );

notice_locale_check( $GLOBALS['lifecycle_locale'] ?? '', '', 'the mail locale was not restored after the notices' );

echo "LMS publication notice locale test passed.\n";
