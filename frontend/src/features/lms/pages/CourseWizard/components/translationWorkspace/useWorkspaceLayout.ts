import { useCallback, useEffect, useState } from 'react';
import useDocumentScrollLock from '@/shared/hooks/useDocumentScrollLock';

export type MobilePane = 'source' | 'target';
export type DesktopPane = 'both' | 'source' | 'target';

/** Which panes, panels and dialogs of the workspace are open, and how Escape closes them. */
export function useWorkspaceLayout(courseId: number, forceFullViewport: boolean) {
    const [mobilePane, setMobilePane] = useState<MobilePane>('target');
    const [desktopPane, setDesktopPane] = useState<DesktopPane>('both');
    const [isDesktopLayout, setIsDesktopLayout] = useState(
        () => typeof window !== 'undefined' && window.matchMedia('(min-width: 1024px)').matches,
    );
    const [focusMode, setFocusMode] = useState(true);
    const [outlineOpen, setOutlineOpen] = useState(
        () => typeof window === 'undefined' || window.innerWidth >= 1280,
    );
    const [propertiesOpen, setPropertiesOpen] = useState(
        () => typeof window === 'undefined' || window.innerWidth >= 1280,
    );
    const [languageManagerOpen, setLanguageManagerOpen] = useState(false);
    const [mediaManagerState, setMediaManagerState] = useState(() => ({ courseId, open: false }));
    if (mediaManagerState.courseId !== courseId) setMediaManagerState({ courseId, open: false });
    const mediaManagerOpen = mediaManagerState.courseId === courseId && mediaManagerState.open;
    const setMediaManagerOpen = useCallback(
        (open: boolean) => setMediaManagerState({ courseId, open }),
        [courseId],
    );
    const closeMediaManager = useCallback(() => setMediaManagerOpen(false), [setMediaManagerOpen]);
    const [subtitleWorkspaceOpen, setSubtitleWorkspaceOpen] = useState(false);
    const fullViewport = forceFullViewport || focusMode;

    useDocumentScrollLock(fullViewport);

    useEffect(() => {
        if (typeof window === 'undefined') return;
        const media = window.matchMedia('(min-width: 1024px)');
        const wide = window.matchMedia('(min-width: 1280px)');
        const handleChange = (event: MediaQueryListEvent) => setIsDesktopLayout(event.matches);
        const collapsePanels = (event: MediaQueryListEvent) => {
            if (!event.matches) {
                setOutlineOpen(false);
                setPropertiesOpen(false);
            }
        };
        media.addEventListener('change', handleChange);
        wide.addEventListener('change', collapsePanels);
        return () => {
            media.removeEventListener('change', handleChange);
            wide.removeEventListener('change', collapsePanels);
        };
    }, []);

    useEffect(() => {
        if (typeof window === 'undefined') return;
        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.defaultPrevented || event.key !== 'Escape' || subtitleWorkspaceOpen) return;
            if (mediaManagerOpen) setMediaManagerOpen(false);
            else if (languageManagerOpen) setLanguageManagerOpen(false);
            else if (focusMode && !forceFullViewport) setFocusMode(false);
        };
        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [
        focusMode,
        forceFullViewport,
        languageManagerOpen,
        mediaManagerOpen,
        setMediaManagerOpen,
        subtitleWorkspaceOpen,
    ]);

    return {
        mobilePane,
        setMobilePane,
        desktopPane,
        setDesktopPane,
        focusMode,
        setFocusMode,
        fullViewport,
        outlineOpen,
        setOutlineOpen,
        propertiesOpen,
        setPropertiesOpen,
        languageManagerOpen,
        setLanguageManagerOpen,
        mediaManagerOpen,
        setMediaManagerOpen,
        closeMediaManager,
        subtitleWorkspaceOpen,
        setSubtitleWorkspaceOpen,
        // Both panes stay mounted while CSS hides one; mounting a hidden player would
        // still fetch video metadata, subtitle tracks and YouTube frames.
        showSourcePanePlayer:
            (isDesktopLayout && desktopPane !== 'target') ||
            (!isDesktopLayout && mobilePane === 'source'),
        showTargetPanePlayer:
            (isDesktopLayout && desktopPane !== 'source') ||
            (!isDesktopLayout && mobilePane === 'target'),
    };
}
