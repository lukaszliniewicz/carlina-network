/**
 * The place where a CAPTCHA or another anti-spam tool puts its own fields in the sign-up form. The tool
 * listens for this event, or looks for the element itself; docs/SIGN_UP_CHECKS.md shows an example.
 */
const CHALLENGE_EVENT = 'iarf:registration-challenge';

/** `ready`: the place is on the page. `again`: an attempt was refused, so a token that is used up needs a new one. */
export function announceChallenge(element: HTMLElement | null, reason: 'ready' | 'again'): void {
    if (element)
        document.dispatchEvent(new CustomEvent(CHALLENGE_EVENT, { detail: { element, reason } }));
}

/** What the tool's named fields hold, or nothing when no tool is installed. */
export function challengeAnswers(element: HTMLElement | null): Record<string, string> | undefined {
    const fields = [
        ...(element?.querySelectorAll<HTMLInputElement | HTMLTextAreaElement>(
            'input[name], textarea[name]',
        ) ?? []),
    ].filter(
        (field) =>
            field.value !== '' &&
            (field.type !== 'checkbox' || (field as HTMLInputElement).checked),
    );
    return fields.length
        ? Object.fromEntries(fields.map((field) => [field.name, field.value]))
        : undefined;
}
