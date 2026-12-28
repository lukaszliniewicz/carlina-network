import { ACTIONS, EVENTS, LIFECYCLE } from 'react-joyride';

/** The part of a Joyride event that decides whether a step has ended. */
export interface TourEvent {
    type: string;
    action: string;
    lifecycle: string;
}

/**
 * Which way the tour moves when this event ends a step: 1 for Next (and for a step whose
 * target is missing), -1 for Back, or null when the step goes on.
 *
 * A step normally ends with STEP_AFTER. Pressed while Joyride is still scrolling to the step,
 * Next or Back completes it at SCROLL_END and no STEP_AFTER follows, so a controlled tour that
 * waited for STEP_AFTER would wait for ever with no tooltip (react-joyride 3.2.0, seen on a
 * slow machine). The caller makes sure a step ends only once.
 */
export function tourStepEnd({ type, action, lifecycle }: TourEvent): 1 | -1 | null {
    const pressed = action === ACTIONS.NEXT || action === ACTIONS.PREV;
    const ended =
        type === EVENTS.STEP_AFTER ||
        type === EVENTS.TARGET_NOT_FOUND ||
        (pressed && lifecycle === LIFECYCLE.COMPLETE);
    if (!ended) return null;
    return action === ACTIONS.PREV ? -1 : 1;
}
