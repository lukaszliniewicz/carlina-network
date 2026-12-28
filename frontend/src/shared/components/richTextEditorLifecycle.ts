type EditorLifecycleState = {
    readonly isDestroyed: boolean;
};

type HtmlEditor = EditorLifecycleState & {
    getHTML: () => string;
};

export const isEditorReady = <T extends EditorLifecycleState>(
    editor: T | null | undefined,
): editor is T => Boolean(editor && !editor.isDestroyed);

export const getEditorHtmlIfReady = (editor: HtmlEditor | null | undefined): string | null => {
    if (!isEditorReady(editor)) {
        return null;
    }

    return editor.getHTML();
};
