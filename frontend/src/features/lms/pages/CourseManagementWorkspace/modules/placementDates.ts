/** A stored UTC time as a `datetime-local` field shows it: on this device's clock, to the minute. */
export function toLocalField(value?: string | null): string {
    const time = Date.parse(value ?? '');
    if (Number.isNaN(time)) return '';
    const date = new Date(time);
    const two = (part: number) => String(part).padStart(2, '0');
    return `${date.getFullYear()}-${two(date.getMonth() + 1)}-${two(date.getDate())}T${two(date.getHours())}:${two(date.getMinutes())}`;
}

/** What a `datetime-local` field holds, as a UTC time; null when it is empty. */
export function fromLocalField(value: string): string | null {
    const time = value ? new Date(value).getTime() : Number.NaN;
    return Number.isNaN(time) ? null : new Date(time).toISOString();
}
