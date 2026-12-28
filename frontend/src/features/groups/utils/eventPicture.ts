/**
 * The picture choices of an event form: an upload, a library pick or a removal. Each choice takes
 * a token. An upload that finishes after a later choice has begun keeps its file, but it must not
 * change the form, so the last choice is the one the event saves.
 */
export interface PictureChoices {
    /** Starts a choice and returns its token. */
    begin(): number;
    /** True while no later choice has begun. */
    isLatest(token: number): boolean;
}

export function createPictureChoices(): PictureChoices {
    let latest = 0;
    return {
        begin() {
            latest += 1;
            return latest;
        },
        isLatest(token) {
            return token === latest;
        },
    };
}
