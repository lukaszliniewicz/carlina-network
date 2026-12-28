// The vendored passage editor (inc/review-v1/ui/passage-editor.js) is plain JavaScript
// with no declarations of its own; these are the exports the screens use, as anatomy
// section 4.1 lists them. Importing the module also defines <iarf-passage-editor> once.
declare module '*/review-v1/ui/passage-editor.js' {
    export function gapsOf(
        source: string,
        value: string | null,
    ): { gaps: string[]; mismatch: boolean };
    export function serialize(source: string, gaps: readonly string[]): string;
    export function plainText(format: string, value: string | null): string;
}
