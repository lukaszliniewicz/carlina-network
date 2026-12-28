// Waits for the text editor in a browser test: ProseMirror takes in a native selection a task
// later, and a fixed pause for it runs short on a busy machine.

/**
 * Waits until ProseMirror has taken in the browser's selection. A native caret move or
 * Shift+Home reaches ProseMirror's own selection a task later; a fixed pause for that ran short
 * on a busy machine (December). Tiptap keeps the editor on its element.
 */
export async function selectionTaken(page) {
    await page.waitForFunction(() => {
        const element = document.querySelector('.iarf-text-editor-body');
        const editor = element?.editor;
        const selection = window.getSelection();
        if (!editor || !selection?.focusNode || !element.contains(selection.focusNode))
            return false;
        try {
            const anchor = editor.view.posAtDOM(selection.anchorNode, selection.anchorOffset);
            const head = editor.view.posAtDOM(selection.focusNode, selection.focusOffset);
            return editor.state.selection.anchor === anchor && editor.state.selection.head === head;
        } catch {
            return false;
        }
    });
}

/**
 * Puts the caret at the end of the text. The last block is clicked rather than the middle of
 * the text, where an embed would swallow the click; without waiting for ProseMirror to take the
 * caret in, Enter splits the paragraph that was clicked.
 */
export async function atEnd(page) {
    await page.locator('.iarf-text-editor-body > *').last().click();
    await page.keyboard.press('Control+End');
    await selectionTaken(page);
}

/** Puts the caret at the end of the paragraph holding this text. */
export async function caretAfter(page, text) {
    await page.locator('.iarf-text-editor-body p', { hasText: text }).click();
    await page.keyboard.press('End');
    await selectionTaken(page);
}
