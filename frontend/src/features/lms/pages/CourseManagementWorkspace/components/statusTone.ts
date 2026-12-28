/** The colours of a status badge. */
export const statusTone = (status: string) => {
    if (['completed', 'issued', 'ready', 'passed'].includes(status))
        return 'bg-emerald-50 text-emerald-700';
    if (['in_progress', 'active', 'pending'].includes(status)) return 'bg-blue-50 text-blue-700';
    if (['at_risk', 'overdue', 'revoked'].includes(status)) return 'bg-red-50 text-red-700';
    return 'bg-gray-100 text-gray-600';
};
