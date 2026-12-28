export interface OneClickEmailProjection {
    enabled: boolean;
    configurable: boolean;
    reason: string;
}

export interface OneClickEmailSwitch {
    checked: boolean;
    disabled: boolean;
    /** The stored reason a refusal is in force, or empty when the switch is not refused. */
    reason: string;
}

/**
 * The email switch of a kind of mail with a one-click unsubscribe, as the member sees it. The projection is
 * the real state: a refusal in force shows the switch off, and it stays
 * switchable unless the refusal is one the member cannot lift.
 */
export function oneClickEmailSwitch(
    preference: boolean,
    projection: OneClickEmailProjection | undefined,
): OneClickEmailSwitch {
    if (!projection) return { checked: preference, disabled: false, reason: '' };
    return {
        checked: projection.enabled,
        disabled: !projection.configurable,
        reason: projection.enabled ? '' : projection.reason,
    };
}
