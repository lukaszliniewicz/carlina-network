export type DirectorySort = 'active' | 'newest' | 'alphabetical';
export type DirectoryView = 'grid' | 'list';
export const directoryIcons = [
    'location-dot',
    'users',
    'building',
    'id-badge',
    'tag',
    'globe',
    'user',
    'handshake',
    'heart',
] as const;
export type DirectoryIcon = (typeof directoryIcons)[number];
export const directoryIconLabels: Record<DirectoryIcon, string> = {
    'location-dot': 'Location',
    users: 'People',
    building: 'Organisation',
    'id-badge': 'Role',
    tag: 'Tag',
    globe: 'Globe',
    user: 'Person',
    handshake: 'Invitation',
    heart: 'Heart',
};
export interface DirectoryFilter {
    field_key: string;
    label: string;
}
export interface DirectoryDetail extends DirectoryFilter {
    icon: DirectoryIcon;
}
export interface DirectoryValueRule {
    field_key: string;
    excluded_values: string[];
    labels: { value: string; label: string }[];
    badges: { value: string; id: string; label: string; icon: DirectoryIcon }[];
}
export interface DirectoryComposition {
    schema_version: 1;
    filters: DirectoryFilter[];
    details: DirectoryDetail[];
    summary_field: string | null;
    member_types: { slug: string; label: string }[];
    defaults: { sort: DirectorySort; view: DirectoryView };
    value_rules: DirectoryValueRule[];
}
/** `count` is how many members this reader could find with the answer. */
export interface FilterOption {
    value: string;
    label: string;
    count?: number;
}
/** A group of members that administrators can mention in a post. */
export interface MentionTarget {
    id: string;
    label: string;
    kind: 'country' | 'chapter' | 'org' | 'badge';
    icon: DirectoryIcon;
}
/** The answers chosen for each filter; a member needs one of them for every filter. */
export type DirectoryAnswers = Record<string, string[]>;
export interface DirectorySchema {
    schema_version: 1;
    revision: string;
    filters: (DirectoryFilter & {
        url_alias: string | null;
        options: FilterOption[];
    })[];
    details: DirectoryDetail[];
    member_types: { slug: string; label: string }[];
    defaults: DirectoryComposition['defaults'];
    /** Only for administrators. */
    mention_targets?: MentionTarget[];
}
export interface DirectoryMember {
    id: number;
    name: string;
    slug: string;
    mention_name?: string;
    avatar?: string;
    avatar_urls?: { full?: string; thumb?: string };
    member_types_display: string[];
    directory_details: (DirectoryDetail & { value: string })[];
    directory_summary: string;
    directory_badges: { id: string; label: string; icon: DirectoryIcon }[];
}
export interface DirectoryPage {
    items: DirectoryMember[];
    total: number;
    page: number;
    per_page: number;
    total_pages: number;
    /** With the first page, when asked for. */
    schema?: DirectorySchema;
}
export interface DirectoryAdminState {
    configuration_revision: string;
    native_signature: string;
    catalogue_revision: string;
    source: 'configured' | 'iarf_preset' | 'default';
    composition: DirectoryComposition;
    eligibility: { field_key: string; filter: boolean; detail: boolean; reason: string | null }[];
}
export interface DirectoryPreview {
    compatible: boolean;
    errors: Record<string, string>;
    schema: DirectorySchema | null;
    configuration_revision: string;
    native_signature: string;
    impact_token: string;
}
