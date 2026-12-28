import type { GoTo } from './types';

/** How long a page load waits for something to be saved first. The request outlives the page. */
const PATIENCE = 1500;

/** Loads another page. */
export const leaveFor: GoTo = (href, saved) => {
    const patience = new Promise((resolve) => window.setTimeout(resolve, saved ? PATIENCE : 0));
    void Promise.race([saved ?? patience, patience]).finally(() => window.location.assign(href));
};
