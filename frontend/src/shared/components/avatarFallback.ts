/**
 * BuddyPress keeps a photo that a member uploads under avatars/{id}/. Any other address is the default
 * picture or a Gravatar, so there is no photo of the member's own to remove.
 */
export function hasUploadedAvatar(member: { id: number; avatar?: string }): boolean {
    return Boolean(member.avatar?.includes(`/avatars/${member.id}/`));
}

export function normalizeAvatarUrl(url?: string | null): string {
    return typeof url === 'string' ? url.trim() : '';
}

export function shouldRenderAvatarImage(url: string, failedUrls: ReadonlySet<string>): boolean {
    return url !== '' && !failedUrls.has(url);
}

export function withFailedAvatarUrl(
    failedUrls: ReadonlySet<string>,
    url: string,
): ReadonlySet<string> {
    if (url === '' || failedUrls.has(url)) return failedUrls;
    return new Set([...failedUrls, url]);
}
