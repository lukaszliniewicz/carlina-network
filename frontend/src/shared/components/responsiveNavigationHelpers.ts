export type NavigationItemLike = {
    id: string;
    label: string;
    href?: string;
    kind?: 'heading';
    disabled?: boolean;
    children?: NavigationItemLike[];
};

export function hasActiveNavigationDescendant(
    item: NavigationItemLike,
    activeId?: string,
): boolean {
    return (
        Boolean(activeId) &&
        (item.id === activeId ||
            item.children?.some((child) => hasActiveNavigationDescendant(child, activeId)) === true)
    );
}

export function getNavigationItemSignature(items: NavigationItemLike[]): string {
    return items
        .map((item) =>
            [
                item.id,
                item.label,
                item.href ?? '',
                item.kind ?? '',
                item.disabled ? 'disabled' : '',
                getNavigationItemSignature(item.children ?? []),
            ].join('\u001f'),
        )
        .join('\u001e');
}

export function getVisibleNavigationRootIds(
    items: NavigationItemLike[],
    widths: ReadonlyMap<string, number>,
    availableWidth: number,
    moreWidth: number,
    gap: number,
    activeId?: string,
): string[] {
    const totalWidth = items.reduce(
        (total, item, index) => total + (widths.get(item.id) ?? 0) + (index ? gap : 0),
        0,
    );
    if (totalWidth <= availableWidth) return items.map((item) => item.id);

    const budget = Math.max(0, availableWidth - moreWidth - gap);
    const visible: string[] = [];
    let used = 0;
    for (const item of items) {
        const width = widths.get(item.id) ?? 0;
        const nextWidth = used + width + (visible.length ? gap : 0);
        if (nextWidth > budget) break;
        visible.push(item.id);
        used = nextWidth;
    }

    const activeRoot = items.find((item) => hasActiveNavigationDescendant(item, activeId));
    if (!activeRoot || visible.includes(activeRoot.id)) return visible;

    const activeWidth = widths.get(activeRoot.id) ?? 0;
    if (activeWidth > budget) return visible;
    while (visible.length && used + gap + activeWidth > budget) {
        const removedId = visible.pop();
        used -= removedId ? (widths.get(removedId) ?? 0) : 0;
        if (visible.length) used -= gap;
    }
    visible.push(activeRoot.id);
    return visible;
}
