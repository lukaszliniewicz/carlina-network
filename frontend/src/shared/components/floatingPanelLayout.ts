const VIEWPORT_MARGIN = 16;
const PREFERRED_MIN_HEIGHT = 160;
const MAX_PANEL_HEIGHT = 512;

/** Keep a disclosure panel inside the current visual viewport, flipping it above when useful. */
export function fitFloatingPanelToViewport(element: HTMLElement) {
    const visualViewport = window.visualViewport;
    const viewportLeft = visualViewport?.offsetLeft ?? 0;
    const viewportTop = visualViewport?.offsetTop ?? 0;
    const viewportRight = viewportLeft + (visualViewport?.width ?? window.innerWidth);
    const viewportBottom = viewportTop + (visualViewport?.height ?? window.innerHeight);

    element.style.insetBlockStart = '';
    element.style.insetBlockEnd = '';
    element.style.transform = '';

    let rect = element.getBoundingClientRect();
    const parentTop = element.parentElement?.getBoundingClientRect().top ?? viewportTop;
    const availableBelow = viewportBottom - rect.top - VIEWPORT_MARGIN;
    const availableAbove = parentTop - viewportTop - VIEWPORT_MARGIN;
    if (availableBelow < PREFERRED_MIN_HEIGHT && availableAbove > availableBelow) {
        element.style.insetBlockStart = 'auto';
        element.style.insetBlockEnd = 'calc(100% + 0.25rem)';
        element.style.maxHeight = `${Math.min(MAX_PANEL_HEIGHT, Math.max(0, availableAbove))}px`;
    } else {
        element.style.maxHeight = `${Math.min(MAX_PANEL_HEIGHT, Math.max(0, availableBelow))}px`;
    }

    rect = element.getBoundingClientRect();
    const overflowRight = rect.right - (viewportRight - VIEWPORT_MARGIN);
    const overflowLeft = viewportLeft + VIEWPORT_MARGIN - rect.left;
    if (overflowRight > 0) element.style.transform = `translateX(-${overflowRight}px)`;
    else if (overflowLeft > 0) element.style.transform = `translateX(${overflowLeft}px)`;
}
