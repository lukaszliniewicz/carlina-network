export interface SelectableMember {
    id: number | string;
    name: string;
    mention_name?: string;
    avatar_urls?: {
        thumb?: string;
        full?: string;
    };
}
