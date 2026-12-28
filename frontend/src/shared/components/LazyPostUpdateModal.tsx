import { lazy, Suspense, useState, type ComponentProps } from 'react';
import type PostUpdateModalComponent from './PostUpdateModal';
import PendingEditorDialog from './PendingEditorDialog';
import { postDraftOrigin } from './postDraft';
import { useUndo } from '@/shared/context/undoContextState';
import { __ } from '@/shared/i18n/wordpress';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';

const PostUpdateModal = lazy(() => loadChunkWithRecovery(() => import('./PostUpdateModal')));
type Props = ComponentProps<typeof PostUpdateModalComponent>;

export default function LazyPostUpdateModal(props: Props) {
    const { restoredDraft, clearRestoredDraft } = useUndo();
    const restoring = Boolean(
        !props.initialData &&
        restoredDraft &&
        (!restoredDraft.snapshot || restoredDraft.snapshot.origin === postDraftOrigin()),
    );
    const requested = props.isOpen || restoring;
    const [hasOpened, setHasOpened] = useState(false);
    // One-way lifetime boundary: after the first request, keep the original
    // composer mounted so its Undo listener and controlled draft retain identity.
    if (requested && !hasOpened) setHasOpened(true);
    if (!requested && !hasOpened) return null;

    const closePending = () => {
        if (restoring) clearRestoredDraft();
        props.onClose();
    };
    return (
        <Suspense
            fallback={
                requested ? (
                    <PendingEditorDialog
                        title={props.title || __('Post an update', 'iarf-network')}
                        onClose={closePending}
                    />
                ) : null
            }
        >
            <PostUpdateModal {...props} />
        </Suspense>
    );
}
