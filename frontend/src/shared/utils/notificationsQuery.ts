export interface NotificationsCollectionOptions {
    /** Only read (false) or only unread (true) notifications; BuddyPress answers unread alone when omitted. */
    isNew?: boolean;
    page?: number;
}

export function notificationsCollectionParams(
    perPage: number,
    options: NotificationsCollectionOptions = {},
) {
    return {
        context: 'edit',
        per_page: perPage,
        order_by: 'date_notified',
        sort_order: 'DESC',
        ...(options.isNew === undefined ? {} : { is_new: options.isNew }),
        ...(options.page === undefined ? {} : { page: options.page }),
    };
}

export function buildNotificationsCollectionUrl(
    perPage: number,
    options: NotificationsCollectionOptions = {},
): string {
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries(notificationsCollectionParams(perPage, options))) {
        params.set(key, String(value));
    }
    return `buddypress/v1/notifications?${params.toString()}`;
}
