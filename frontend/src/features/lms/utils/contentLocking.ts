/** LMS course flags arrive as "0"/"1" strings, 0/1 numbers or booleans. */
export const isCourseFlagEnabled = (value: unknown): boolean =>
    value === true || value === 1 || value === '1';
