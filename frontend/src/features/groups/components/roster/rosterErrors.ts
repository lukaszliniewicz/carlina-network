import { isAxiosError } from 'axios';

/**
 * The form field the server refused, from the names it sends beside its sentence (`data.params`).
 * The sentence itself is translated, so it is never read; a form shows its own sentence at the
 * field. `sessions[1].date` is given as `sessions`.
 */
export function invalidParameterField(error: unknown): string | null {
    if (!isAxiosError<{ data?: { params?: unknown } }>(error)) return null;
    const params = error.response?.data?.data?.params;
    if (typeof params !== 'object' || params === null) return null;
    const [first] = Object.keys(params);
    return first ? first.replace(/[[.].*$/, '') : null;
}

/** Another reader was faster: the list on screen is out of date and should be loaded again. */
export function isTakenConflict(error: unknown): boolean {
    return isAxiosError(error) && error.response?.status === 409;
}
