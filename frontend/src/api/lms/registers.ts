import client from '../client';

/** One dated session of a course, with what its register says so far. */
export interface RegisterSession {
    session_id: number;
    title: string;
    start: string;
    minutes: number;
    /** False once the session has been taken out of the published plan. */
    in_plan: boolean;
    open: boolean;
    opens_at: string;
    taken: boolean;
    present: number;
    /** People with a mark, present or not. */
    marked: number;
    updated_at: string | null;
}

export interface RegisterList {
    published: boolean;
    people: number;
    /** People whose total was typed by hand and who have no mark yet. */
    typed_minutes: number;
    counts_for_completion: boolean;
    sessions: RegisterSession[];
}

export interface RegisterPerson {
    user_id: number;
    name: string;
    avatar_url: string;
    /** Enrolled after this session had begun. */
    joined_later: boolean;
    /** No longer enrolled, but has a mark here. */
    left: boolean;
    present: boolean | null;
    minutes: number;
}

export interface SessionRegister {
    session: RegisterSession;
    /** 0 until the register is saved for the first time. */
    revision: number;
    taken_by: string | null;
    updated_by: string | null;
    /** False when the course has more people than one register holds. */
    complete: boolean;
    /** People whose total was typed by hand and who have no mark in this course yet. */
    typed_minutes: number;
    counts_for_completion: boolean;
    people: RegisterPerson[];
}

export interface RegisterMark {
    user_id: number;
    /** null takes the mark away. */
    present: boolean | null;
    /** null stands for the whole session. */
    minutes: number | null;
}

const path = (courseId: number, sessionId?: number) =>
    `iarf-lms/v1/courses/${courseId}/management/registers${sessionId ? `/${sessionId}` : ''}`;

export const getRegisters = (courseId: number, signal?: AbortSignal): Promise<RegisterList> =>
    client.get<RegisterList>(path(courseId), { signal }).then((response) => response.data);

export const getRegister = (
    courseId: number,
    sessionId: number,
    signal?: AbortSignal,
): Promise<SessionRegister> =>
    client
        .get<SessionRegister>(path(courseId, sessionId), { signal })
        .then((response) => response.data);

export const saveRegister = (
    courseId: number,
    sessionId: number,
    payload: { revision: number; marks: RegisterMark[] },
): Promise<SessionRegister> =>
    client
        .put<SessionRegister>(path(courseId, sessionId), payload)
        .then((response) => response.data);

/** Answers the empty register, or `session: null` when the session is no longer in the plan. */
export const deleteRegister = (
    courseId: number,
    sessionId: number,
    revision: number,
): Promise<SessionRegister | { session: null }> =>
    client
        .delete<SessionRegister | { session: null }>(path(courseId, sessionId), {
            params: { revision },
        })
        .then((response) => response.data);
