import { isAxiosError } from 'axios';

/** The server answered that the reader may not see this or that it is gone: asking again is no use. */
export const isRefused = (error: unknown): boolean =>
    isAxiosError(error) && [401, 403, 404, 410].includes(error.response?.status ?? 0);
