import type { RefObject } from 'react';
import { confirmDialog } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';

/** Asked in the words of the page's own question, for text that could not be saved. */
export const askToDiscard = () =>
    confirmDialog({
        title: __('Leave without saving?', 'iarf-network'),
        message: __('Your changes have not been saved.', 'iarf-network'),
        confirmLabel: __('Leave without saving', 'iarf-network'),
        tone: 'danger',
    });

/** Moving between items and languages: the text is saved first, unsaved headings are asked about. */
export function workspaceNavigation({
    headingsDirtyRef,
    flushWorkspaceDrafts,
    setTargetLanguage,
    setSelectedKey,
    setSelectedTextId,
    setHeadingsOpen,
}: {
    headingsDirtyRef: RefObject<boolean>;
    flushWorkspaceDrafts: () => Promise<boolean>;
    setTargetLanguage: (language: string) => void;
    setSelectedKey: (key: string) => void;
    setSelectedTextId: (textId: number | null) => void;
    setHeadingsOpen: (open: boolean) => void;
}) {
    // Unsaved headings are not kept anywhere else: leaving them asks first.
    const leaveHeadings = async () => {
        if (!headingsDirtyRef.current) return true;
        const leave = await confirmDialog({
            title: __('Leave without saving the headings?', 'iarf-network'),
            message: __(
                'Your changes to the section headings have not been saved.',
                'iarf-network',
            ),
            confirmLabel: __('Leave without saving', 'iarf-network'),
            cancelLabel: __('Stay', 'iarf-network'),
            tone: 'danger',
        });
        if (leave) headingsDirtyRef.current = false;
        return leave;
    };

    const switchTarget = async (nextLanguage: string) => {
        if ((await leaveHeadings()) && (await flushWorkspaceDrafts()))
            setTargetLanguage(nextLanguage);
    };

    const switchEntity = async (nextKey: string) => {
        if ((await leaveHeadings()) && (await flushWorkspaceDrafts())) {
            setSelectedKey(nextKey);
            setSelectedTextId(null);
            setHeadingsOpen(false);
        }
    };

    const switchText = async (textId: number) => {
        if ((await leaveHeadings()) && (await flushWorkspaceDrafts())) {
            setSelectedTextId(textId);
            setHeadingsOpen(false);
        }
    };

    const openHeadings = async () => {
        if (await flushWorkspaceDrafts()) {
            setSelectedTextId(null);
            setHeadingsOpen(true);
        }
    };

    return { leaveHeadings, switchTarget, switchEntity, switchText, openHeadings };
}
