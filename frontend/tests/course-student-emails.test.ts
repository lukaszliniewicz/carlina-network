import assert from 'node:assert/strict';
import test from 'node:test';

const { courseStudentEmails } = await import('../src/features/lms/utils/courseStudentEmails.ts');

type Student = Parameters<typeof courseStudentEmails>[0][number];

function participant(id: number, status: string | undefined, email: string | undefined): Student {
    return {
        id,
        course_id: 1,
        user_id: id,
        user_name: `Member ${id}`,
        user_nicename: `member-${id}`,
        user_email: email,
        status: status as Student['status'],
    };
}

test('Copy Emails takes the addresses of active and completed participants only', () => {
    const students = [
        participant(1, 'active', 'one@example.org'),
        participant(2, 'completed', 'two@example.org'),
        participant(3, 'pending', 'three@example.org'),
        participant(4, 'dropped', 'four@example.org'),
        participant(5, 'withdrawn', 'five@example.org'),
        participant(6, 'withdrawn_completed', 'six@example.org'),
    ];

    assert.deepEqual(courseStudentEmails(students), ['one@example.org', 'two@example.org']);
});

test('a participant without a status is not copied, because the status cannot be checked', () => {
    assert.deepEqual(courseStudentEmails([participant(1, undefined, 'one@example.org')]), []);
});

test('addresses that cannot receive mail are still left out', () => {
    const students = [
        participant(1, 'active', 'no-at-sign'),
        participant(2, 'active', 'tester@example.com'),
        participant(3, 'completed', undefined),
        participant(4, 'active', 'kept@example.org'),
    ];

    assert.deepEqual(courseStudentEmails(students), ['kept@example.org']);
});

test('nobody is copied when no participant is still taking part', () => {
    assert.deepEqual(courseStudentEmails([participant(1, 'dropped', 'gone@example.org')]), []);
});
