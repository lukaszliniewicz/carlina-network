/** What the server answered for one person in a list of people. `code` is the reason for a refusal. */
export interface PersonAnswer {
    user_id: number;
    name: string;
    ok: boolean;
    code?: string;
}

export interface PeopleAnswer {
    results: PersonAnswer[];
}
