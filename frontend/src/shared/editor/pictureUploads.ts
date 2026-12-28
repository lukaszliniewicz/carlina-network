import { Extension, type Editor } from '@tiptap/core';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';
import { isPicture, pastedFiles } from '@/shared/media/pictureFiles';
import { insertPictures, type PictureNode } from './pictureNodes';

interface PictureUploadsOptions {
    /** Whether this text may hold pictures. */
    welcome: () => boolean;
    /** The form around the text, when it keeps pictures beside it. It takes what is dropped by itself. */
    owner: () => ((pictures: File[]) => void) | undefined;
    /** Uploads the pictures and gives back the nodes that show them. It reports its own failures. */
    upload: (pictures: File[]) => Promise<PictureNode[]>;
    /** What stands in the text while pictures are on their way. */
    waitingText: (count: number) => string;
    onRefused: (reason: 'not-a-picture' | 'not-here' | 'too-late') => void;
    /** One more upload has begun, or one has ended and its pictures are in the text. */
    onWaiting: (change: 1 | -1) => void;
}

interface Waiting {
    id: symbol;
    at: number;
    count: number;
}
type Change = { add: Waiting } | { arrived: symbol; at: number; next: number };
const key = new PluginKey<DecorationSet>('iarf-picture-uploads');

const placeOf = (editor: Editor, id: symbol) =>
    key.getState(editor.state)?.find(undefined, undefined, (spec) => spec.id === id)[0]?.from;

/** Pictures that are pasted or dropped are uploaded, and appear where they were put, however far the text has moved on. */
export const PictureUploads = Extension.create<PictureUploadsOptions>({
    name: 'pictureUploads',

    addOptions: () => ({
        welcome: () => true,
        owner: () => undefined,
        upload: async () => [],
        waitingText: () => '',
        onRefused: () => {},
        onWaiting: () => {},
    }),

    addProseMirrorPlugins() {
        const { editor, options } = this;

        // Pictures pasted one after the other are put in one after the other, whichever upload is faster.
        let turn: Promise<unknown> = Promise.resolve();
        const put = (pictures: File[], at: number) => {
            const id = Symbol('pictures');
            const add: Change = { add: { id, at, count: pictures.length } };
            editor.view.dispatch(editor.state.tr.setMeta(key, add));
            const arrival = Promise.all([options.upload(pictures), turn]);
            options.onWaiting(1);
            turn = arrival
                .then(([nodes]) => arrive(id, nodes))
                .finally(() => options.onWaiting(-1));
        };
        const arrive = (id: symbol, nodes: PictureNode[]) => {
            // A closed text lives on for a moment, off the page.
            const open = !editor.isDestroyed && editor.view.dom.isConnected;
            const place = open ? placeOf(editor, id) : undefined;
            if (place !== undefined)
                insertPictures(editor, nodes, place, (tr, next) =>
                    tr.setMeta(key, { arrived: id, at: place, next } satisfies Change),
                );
            else if (nodes.length) options.onRefused('too-late');
        };

        const mark = (waiting: Waiting) => {
            const element = () => {
                const line = document.createElement('span');
                line.className = 'iarf-picture-waiting';
                line.setAttribute('role', 'status');
                line.textContent = options.waitingText(waiting.count);
                return line;
            };
            // What is typed next comes after the pictures.
            return Decoration.widget(waiting.at, element, { ...waiting, side: -1 });
        };

        return [
            new Plugin<DecorationSet>({
                key,
                state: {
                    init: () => DecorationSet.empty,
                    apply(transaction, before) {
                        const places = before.map(transaction.mapping, transaction.doc);
                        const step = transaction.getMeta(key) as Change | undefined;
                        if (!step) return places;
                        if ('add' in step) return places.add(transaction.doc, [mark(step.add)]);
                        // Others that wait at the same place come after the ones that have arrived.
                        const same = before
                            .find(step.at, step.at)
                            .map(({ spec }) => spec as Waiting)
                            .filter(({ id }) => id !== step.arrived);
                        const moved = new Set([step.arrived, ...same.map(({ id }) => id)]);
                        return places
                            .remove(places.find(undefined, undefined, (spec) => moved.has(spec.id)))
                            .add(
                                transaction.doc,
                                same.map((waiting) => mark({ ...waiting, at: step.next })),
                            );
                    },
                },
                props: {
                    decorations: (state) => key.getState(state),
                    handlePaste: (view, event) => {
                        const pictures = pastedFiles(event.clipboardData).filter(isPicture);
                        if (!pictures.length) return false;
                        const owner = options.owner();
                        if (!options.welcome()) options.onRefused('not-here');
                        else if (owner) owner(pictures);
                        else put(pictures, view.state.selection.to);
                        return true;
                    },
                    handleDrop: (view, event, _slice, moved) => {
                        const files = Array.from(event.dataTransfer?.files ?? []);
                        if (moved || !files.length || options.owner()) return false;
                        // Left alone, the browser would open the file in place of the page and lose the text.
                        event.preventDefault();
                        const pictures = files.filter(isPicture);
                        const at = view.posAtCoords({ left: event.clientX, top: event.clientY });
                        if (!options.welcome()) options.onRefused('not-here');
                        else if (pictures.length) put(pictures, at?.pos ?? view.state.selection.to);
                        else options.onRefused('not-a-picture');
                        return true;
                    },
                },
            }),
        ];
    },
});
