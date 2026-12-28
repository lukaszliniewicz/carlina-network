import client from './client';

/** What a member can say they are coming to. An event published from a group meeting answers with the meeting's replies. */
export type GatheringKind = 'meeting' | 'private_meeting' | 'event';
export type AttendanceAnswer = 'yes' | 'maybe' | 'no';

export interface AttendancePerson {
    user_id: number;
    name: string;
    avatar: string;
    answer: AttendanceAnswer;
}

export interface Attendance {
    kind: GatheringKind;
    id: number;
    start_at: string;
    /** Not started and not cancelled. */
    open: boolean;
    can_answer: boolean;
    answer: AttendanceAnswer | null;
    /** The person's answer for a start that no longer holds. It counts nowhere. */
    earlier_answer: AttendanceAnswer | null;
    counts: Record<AttendanceAnswer, number>;
    /** Null for everyone but organisers, and where nobody can say who was asked. */
    waiting: number | null;
    /** Null for everyone but organisers. */
    people: AttendancePerson[] | null;
}

/** The answer in a mail link's `reply`, or undefined for anything else. */
export const answerFromLink = (value: string | null): AttendanceAnswer | undefined =>
    value === 'yes' || value === 'maybe' || value === 'no' ? value : undefined;

/** A 200 with anything else in it, such as the sign-in page of a hotel network, is a failed request. */
const attendanceIn = ({ data }: { data: Attendance }): Attendance => {
    if (!data?.counts) throw new TypeError('The reply is not an attendance.');
    return data;
};

const path = (kind: GatheringKind, id: number) => `iarf/v1/attendance/${kind}/${id}`;

export const getAttendance = (
    kind: GatheringKind,
    id: number,
    signal?: AbortSignal,
): Promise<Attendance> => client.get<Attendance>(path(kind, id), { signal }).then(attendanceIn);

/** `startAt` is the start the person saw, so that nobody agrees to a time they have not read. */
export const saveAttendance = (
    kind: GatheringKind,
    id: number,
    answer: AttendanceAnswer,
    startAt: string,
): Promise<Attendance> =>
    client.put<Attendance>(path(kind, id), { answer, start_at: startAt }).then(attendanceIn);

export const removeAttendance = (kind: GatheringKind, id: number): Promise<Attendance> =>
    client.delete<Attendance>(path(kind, id)).then(attendanceIn);
