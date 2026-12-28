const CONTROL =
    'input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])';

/**
 * Takes the person to the part of the draft a problem was found in. The server names a field
 * (`calendar_category_id`) or a path into one (`poll.poll_options.2`). A part of the editor carries the
 * names it answers for in `data-draft-field`; a folded section is opened first.
 */
export function focusDraftField(field: string, root: ParentNode = document): boolean {
    const name = field.split(/[/.[]/)[0].replace(/[^A-Za-z_]/g, '');
    if (!name) return false;
    const part = root.querySelector<HTMLElement>(`[data-draft-field~="${name}"]`);
    if (!part) return false;
    part.closest('details')?.setAttribute('open', '');
    const control = part.matches(CONTROL) ? part : part.querySelector<HTMLElement>(CONTROL);
    part.scrollIntoView?.({ block: 'center' });
    control?.focus();
    return !!control;
}
