import { createContext, use } from 'react';
import type { ActivityPostPayload } from '@/types';
import type { PostDraftSnapshot } from '@/shared/components/postDraft';

export interface RestoredPostDraft {
    type: 'post';
    payload: ActivityPostPayload;
    snapshot?: PostDraftSnapshot;
}

export interface UndoContextValue {
    publishWithUndo: (
        payload: ActivityPostPayload,
        executeApiCall: (data: ActivityPostPayload) => unknown | Promise<unknown>,
        snapshot?: PostDraftSnapshot,
    ) => Promise<void>;
    cancelAndRestore: (tempId: string) => Promise<void>;
    restoredDraft: RestoredPostDraft | null;
    clearRestoredDraft: () => void;
}

export const UndoContext = createContext<UndoContextValue | null>(null);

const fallbackUndoContext: UndoContextValue = {
    publishWithUndo: async (payload, executeApiCall) => {
        await executeApiCall(payload);
    },
    cancelAndRestore: async () => {},
    restoredDraft: null,
    clearRestoredDraft: () => {},
};

export const useUndo = () => use(UndoContext) ?? fallbackUndoContext;
