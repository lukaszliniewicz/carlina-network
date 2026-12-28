export type QuickMessageState = {
    isOpen: boolean;
    threadId: number | string | null;
};

let quickMessageState: QuickMessageState = {
    isOpen: false,
    threadId: null,
};

export function setQuickMessageState(next: QuickMessageState) {
    quickMessageState = next;
    window.dispatchEvent(
        new CustomEvent<QuickMessageState>('iarf-quick-message-state', {
            detail: next,
        }),
    );
}

export function getQuickMessageState(): QuickMessageState {
    return quickMessageState;
}
