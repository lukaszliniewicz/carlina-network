import type { CourseEnrollment } from '@/api/lms';

/** The enrolments staff copy addresses for: people still taking part, and those who finished. */
const COPYABLE_STATUSES: ReadonlySet<string> = new Set(['active', 'completed']);

/**
 * The addresses behind the staff "Copy Emails" action. Participants who left, were dropped or are still
 * pending are not on it, so a message to the class does not reach people whose updates have stopped.
 * A row without a status is left out, because its status cannot be checked.
 */
export function courseStudentEmails(students: readonly CourseEnrollment[]): string[] {
    return students
        .filter((student) => COPYABLE_STATUSES.has(student.status ?? ''))
        .map((student) => student.user_email)
        .filter(
            (email): email is string =>
                typeof email === 'string' && email.includes('@') && !email.includes('example.com'),
        );
}
