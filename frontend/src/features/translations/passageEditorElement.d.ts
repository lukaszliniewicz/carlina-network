import type { DetailedHTMLProps, HTMLAttributes } from 'react';

// The shared passage editor as a JSX element (contract anatomy section 4).
// Its interface (source, value, strings and the rest) is PassageEditorElement
// in PassageEditor.tsx; the wrapper sets those properties imperatively.
declare module 'react' {
    namespace JSX {
        interface IntrinsicElements {
            'iarf-passage-editor': DetailedHTMLProps<HTMLAttributes<HTMLElement>, HTMLElement>;
        }
    }
}
