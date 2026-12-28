import type { GroupNavigationItem } from '../../../types';

export type GroupNavigationTreeItem = GroupNavigationItem & {
    children: GroupNavigationTreeItem[];
};

export type GroupNavigationDropPosition = 'before' | 'after' | 'inside';

export type GroupNavigationParentOption = {
    id: number;
    label: string;
    depth: number;
};

const SERVER_GATED_GROUP_ROUTES = new Set([
    'address-book',
    'documents',
    'email',
    'events',
    'library',
    'manage',
    'meetings',
    'polls',
    'roster',
    'tasks',
    'work-logs',
]);

export function isUnavailableGroupNavigationRoute(
    items: readonly GroupNavigationItem[],
    routeSlug: string,
) {
    return (
        SERVER_GATED_GROUP_ROUTES.has(routeSlug) && !items.some((item) => item.slug === routeSlug)
    );
}

/**
 * Pandatask explains its own off state for shared work logs, so a group
 * member opening the work-logs tab while the section is off should see
 * that explanation instead of the generic unavailable state. Everyone
 * else keeps the generic state.
 */
export function shouldShowGroupWorkLogsOffState(
    items: readonly GroupNavigationItem[],
    routeSlug: string,
    isGroupMember: boolean,
): boolean {
    return (
        routeSlug === 'work-logs' &&
        isGroupMember &&
        isUnavailableGroupNavigationRoute(items, routeSlug)
    );
}

const hasNumericId = (item: GroupNavigationItem): item is GroupNavigationItem & { id: number } =>
    typeof item.id === 'number' && item.id > 0;

const parentCreatesCycle = (
    item: GroupNavigationTreeItem,
    byId: Map<number, GroupNavigationTreeItem>,
) => {
    if (!hasNumericId(item) || !item.parent_id) return false;

    const visited = new Set<number>([item.id]);
    let cursor = item.parent_id;

    while (cursor > 0) {
        if (visited.has(cursor)) return true;
        visited.add(cursor);
        const parent = byId.get(cursor);
        if (!parent) return false;
        cursor = parent.parent_id || 0;
    }

    return false;
};

/** The names of native tabs an administrator chose: the only names a navigation layout saves back. */
export function renamedTabNames(items: GroupNavigationItem[]): Record<string, string> {
    return Object.fromEntries(
        items.filter((item) => !item.id && item.renamed).map((item) => [item.slug, item.name]),
    );
}

/**
 * Rebuild the server's ordered flat navigation payload as a defensive tree.
 * Missing parents and cyclic relationships are promoted to roots so that a
 * malformed entry can never make a destination disappear from navigation.
 */
export function buildGroupNavigationTree(
    items: readonly GroupNavigationItem[],
): GroupNavigationTreeItem[] {
    const nodes = items.map<GroupNavigationTreeItem>((item) => ({ ...item, children: [] }));
    const byId = new Map<number, GroupNavigationTreeItem>();

    for (const node of nodes) {
        if (hasNumericId(node) && !byId.has(node.id)) byId.set(node.id, node);
    }

    const roots: GroupNavigationTreeItem[] = [];
    for (const node of nodes) {
        const parent = node.parent_id ? byId.get(node.parent_id) : undefined;
        if (parent && parent !== node && !parentCreatesCycle(node, byId)) {
            parent.children.push(node);
        } else {
            roots.push(node);
        }
    }

    return roots;
}

export function flattenGroupNavigationTree(
    tree: readonly GroupNavigationTreeItem[],
): GroupNavigationItem[] {
    const flattened: GroupNavigationItem[] = [];
    const visited = new Set<GroupNavigationTreeItem>();

    const visit = (nodes: readonly GroupNavigationTreeItem[]) => {
        for (const node of nodes) {
            if (visited.has(node)) continue;
            visited.add(node);
            const { children, ...item } = node;
            flattened.push(item);
            visit(children);
        }
    };

    visit(tree);
    return flattened;
}

const findNode = (
    nodes: GroupNavigationTreeItem[],
    slug: string,
): { node: GroupNavigationTreeItem; siblings: GroupNavigationTreeItem[]; index: number } | null => {
    for (let index = 0; index < nodes.length; index += 1) {
        const node = nodes[index];
        if (node.slug === slug) return { node, siblings: nodes, index };
        const nested = findNode(node.children, slug);
        if (nested) return nested;
    }
    return null;
};

const containsSlug = (node: GroupNavigationTreeItem, slug: string): boolean =>
    node.slug === slug || node.children.some((child) => containsSlug(child, slug));

/**
 * Return every custom branch that can safely parent a page. The page being
 * edited and its descendants are omitted so the form cannot propose a cycle.
 */
export function getGroupNavigationParentOptions(
    items: readonly GroupNavigationItem[],
    excludedId?: number,
): GroupNavigationParentOption[] {
    const tree = buildGroupNavigationTree(items);
    const excludedSlug = items.find((item) => item.id === excludedId)?.slug;
    const excluded = excludedSlug ? findNode(tree, excludedSlug)?.node : undefined;
    const blockedIds = new Set<number>();

    const blockBranch = (node: GroupNavigationTreeItem) => {
        if (hasNumericId(node)) blockedIds.add(node.id);
        node.children.forEach(blockBranch);
    };
    if (excluded) blockBranch(excluded);

    const options: GroupNavigationParentOption[] = [];
    const visit = (nodes: readonly GroupNavigationTreeItem[], depth: number) => {
        for (const node of nodes) {
            if (hasNumericId(node) && !blockedIds.has(node.id)) {
                options.push({ id: node.id, label: node.name, depth });
            }
            visit(node.children, depth + 1);
        }
    };
    visit(tree, 0);
    return options;
}

export function moveGroupNavigationSibling(
    items: readonly GroupNavigationItem[],
    slug: string,
    direction: 'up' | 'down',
): GroupNavigationItem[] {
    const tree = buildGroupNavigationTree(items);
    const match = findNode(tree, slug);
    if (!match) return [...items];

    const nextIndex = direction === 'up' ? match.index - 1 : match.index + 1;
    if (nextIndex < 0 || nextIndex >= match.siblings.length) return [...items];

    [match.siblings[match.index], match.siblings[nextIndex]] = [
        match.siblings[nextIndex],
        match.siblings[match.index],
    ];
    return flattenGroupNavigationTree(tree);
}

/**
 * Move a complete branch before, after, or inside another branch. Native
 * destinations always remain roots and custom pages cannot be nested below a
 * native destination. Moving a parent into one of its descendants is rejected.
 */
export function moveGroupNavigationItem(
    items: readonly GroupNavigationItem[],
    sourceSlug: string,
    targetSlug: string,
    position: GroupNavigationDropPosition,
): GroupNavigationItem[] {
    if (sourceSlug === targetSlug) return [...items];

    const tree = buildGroupNavigationTree(items);
    const sourceMatch = findNode(tree, sourceSlug);
    const targetMatch = findNode(tree, targetSlug);
    if (!sourceMatch || !targetMatch || containsSlug(sourceMatch.node, targetSlug))
        return [...items];

    const sourceIsNative = !hasNumericId(sourceMatch.node);
    const targetIsNative = !hasNumericId(targetMatch.node);
    if (position === 'inside' && (sourceIsNative || targetIsNative)) return [...items];
    if (sourceIsNative && targetMatch.node.parent_id) return [...items];

    sourceMatch.siblings.splice(sourceMatch.index, 1);
    const refreshedTarget = findNode(tree, targetSlug);
    if (!refreshedTarget) return [...items];

    if (position === 'inside') {
        sourceMatch.node.parent_id = refreshedTarget.node.id || 0;
        refreshedTarget.node.children.push(sourceMatch.node);
    } else {
        const targetParentId = refreshedTarget.node.parent_id || 0;
        sourceMatch.node.parent_id = sourceIsNative ? 0 : targetParentId;
        const offset = position === 'after' ? 1 : 0;
        refreshedTarget.siblings.splice(refreshedTarget.index + offset, 0, sourceMatch.node);
    }

    return flattenGroupNavigationTree(tree);
}
