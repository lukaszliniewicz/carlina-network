/**
 * The rules the Documents screen applies to what the server says a person may do. They take plain values, so the
 * tests can run them without the app's aliases; the components turn the results into menus and text.
 */

export type DocumentMenuEntry =
    'open_in_drive' | 'copy_link' | 'remove_link' | 'who_can_change' | 'rename' | 'delete';

interface MenuFacts {
    type: 'file' | 'folder';
    can_share?: boolean;
    can_unshare?: boolean;
    can_change?: boolean;
}

/** The menu entries one item offers, in order. Only folders take a choice, and only files take a link. */
export function documentMenuEntries(
    item: MenuFacts,
    canChooseChanges: boolean,
): DocumentMenuEntry[] {
    const entries: DocumentMenuEntry[] = ['open_in_drive'];
    if (item.type === 'file' && item.can_share) entries.push('copy_link');
    if (item.can_unshare) entries.push('remove_link');
    if (item.type === 'folder' && canChooseChanges) entries.push('who_can_change');
    if (item.can_change) entries.push('rename', 'delete');
    return entries;
}

export type SharingProblemKind = 'drive' | 'refused' | 'removal' | 'no_address' | 'other';

/** What a sharing problem is about, for the note to the group's managers. An empty name is Drive as a whole. */
export function sharingProblemKind(problem: { name: string; reason: string }): SharingProblemKind {
    if (problem.name === '') return 'drive';
    if (problem.reason === 'refused') return 'refused';
    if (problem.reason === 'removal_refused') return 'removal';
    if (problem.reason === 'no_address') return 'no_address';
    return 'other';
}

/** Whether an administrator may ask Google again for this member: a grant or a removal Google refused. */
export function canAskGoogleAgain(problem: {
    name: string;
    reason: string;
    user_id: number;
}): boolean {
    const kind = sharingProblemKind(problem);
    return (kind === 'refused' || kind === 'removal') && problem.user_id > 0;
}

export type ChangePolicy = 'admins' | 'members_own' | 'all_members';
export type FolderChoiceValue = ChangePolicy | 'inherit';

/** The choices offered for a folder. A subfolder can also follow the folder above; a folder of the group's own cannot. */
export function folderChoiceValues(canFollow: boolean): FolderChoiceValue[] {
    return canFollow
        ? ['admins', 'members_own', 'all_members', 'inherit']
        : ['admins', 'members_own', 'all_members'];
}

/** The choice the panel opens on: the folder's own choice, otherwise following the folder above, or what applies now. */
export function initialFolderChoice(
    ownChoice: ChangePolicy | null | undefined,
    canFollow: boolean,
    effective: ChangePolicy,
): FolderChoiceValue {
    return ownChoice ?? (canFollow ? 'inherit' : effective);
}

export type OpenTo = 'anyone' | 'members';

/** The setting a group's files are open under: its own choice, or the site's where the group follows the site. */
export function effectiveOpenTo(
    groupChoice: OpenTo | '' | null | undefined,
    siteSetting: OpenTo,
): OpenTo {
    return groupChoice ? groupChoice : siteSetting;
}

/**
 * Whether a change could switch the files to members, which sends each member's address to Google. An unknown setting
 * counts as a switch, so that nothing changes without the question.
 */
export function membersSwitchNeedsConfirmation(
    before: OpenTo | undefined,
    after: OpenTo | undefined,
): boolean {
    return before !== 'members' && after !== 'anyone';
}

/** Whether taking a file's public link off also stops the group's members, who open its files through the link. */
export function removingLinkStopsMembers(groupOpenTo: OpenTo | undefined): boolean {
    return groupOpenTo === 'anyone';
}
