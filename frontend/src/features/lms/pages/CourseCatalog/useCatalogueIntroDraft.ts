import { useCallback, useState } from 'react';
import { normalizeCoverPosition, type CoverPosition } from '@/shared/media/coverPosition';

export interface CatalogueHeaderDraft {
    title: string;
    imageAttachmentId: number;
    imageUrl: string;
    imagePosition: CoverPosition;
    overlayColor: string;
    overlayIntensity: number;
}

type IntroEditMode = 'visual' | 'code';
interface IntroDraft {
    session: number;
    editing: boolean;
    value: string | null;
    header: CatalogueHeaderDraft | null;
    mode: IntroEditMode;
}

// The editing session outlives lazy panels. Only its own saved value may close it.
export function useCatalogueIntroDraft() {
    const [draft, setDraft] = useState<IntroDraft>({
        session: 0,
        editing: false,
        value: null,
        header: null,
        mode: 'visual',
    });
    const begin = (value: string, header: CatalogueHeaderDraft) =>
        setDraft((current) => ({
            ...current,
            session: current.session + 1,
            editing: true,
            value,
            header: { ...header, imagePosition: normalizeCoverPosition(header.imagePosition) },
        }));
    const change = (value: string) => setDraft((current) => ({ ...current, value }));
    const changeHeader = (patch: Partial<CatalogueHeaderDraft>) =>
        setDraft((current) => ({
            ...current,
            header: current.header ? { ...current.header, ...patch } : null,
        }));
    const changeMode = (mode: IntroEditMode) => setDraft((current) => ({ ...current, mode }));
    const cancel = () =>
        setDraft((current) => ({
            ...current,
            session: current.session + 1,
            editing: false,
            value: null,
            header: null,
        }));
    const acknowledge = useCallback(
        (session: number, value: string, header: CatalogueHeaderDraft) => {
            setDraft((current) =>
                current.session === session &&
                current.value === value &&
                JSON.stringify(current.header) === JSON.stringify(header)
                    ? { ...current, editing: false, value: null, header: null }
                    : current,
            );
        },
        [],
    );
    return { ...draft, begin, change, changeHeader, changeMode, cancel, acknowledge };
}
