import { useEffect, useRef, useState } from 'react';
import { Button, Dialog } from '@/shared/components/ui';
import Icon from '@/shared/components/Icon';
import MermaidPreview from './MermaidPreview';
import {
    defaultMermaidSource,
    normalizeMermaidContent,
    validateMermaidSource,
    type MermaidContent,
} from './mermaidContent';
import { renderMermaidSvg } from './renderMermaid';
import {
    LIGHT_PALETTE,
    paletteKey,
    readDiagramPalette,
    type DiagramPalette,
} from './mermaidPalette';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';

interface MermaidEditorDialogProps {
    initialValue?: Partial<MermaidContent>;
    onSave: (content: MermaidContent) => void;
    onClose: () => void;
}

export default function MermaidEditorDialog({
    initialValue,
    onSave,
    onClose,
}: MermaidEditorDialogProps) {
    const initial = normalizeMermaidContent({
        source: initialValue?.source || defaultMermaidSource,
        title: initialValue?.title || '',
        caption: initialValue?.caption || '',
        description: initialValue?.description || '',
    });
    const [content, setContent] = useState(initial);
    const [previewSvg, setPreviewSvg] = useState('');
    const [previewError, setPreviewError] = useState('');
    const [isRendering, setIsRendering] = useState(false);
    const [palette, setPalette] = useState<DiagramPalette>(LIGHT_PALETTE);
    const previewRef = useRef<HTMLDivElement>(null);
    const fileRef = useRef<HTMLInputElement>(null);

    // The preview is drawn in the colours around it and again when light or dark changes,
    // read on the next frame so the appearance boundaries have copied their new colours.
    useEffect(() => {
        let frame = 0;
        const read = () => {
            frame = 0;
            if (!previewRef.current) return;
            const next = readDiagramPalette(previewRef.current);
            setPalette((current) => (paletteKey(current) === paletteKey(next) ? current : next));
        };
        read();
        const observer = new MutationObserver(() => {
            if (!frame) frame = requestAnimationFrame(read);
        });
        observer.observe(document.documentElement, {
            subtree: true,
            attributes: true,
            attributeFilter: ['data-iarf-mode'],
        });
        return () => {
            observer.disconnect();
            cancelAnimationFrame(frame);
        };
    }, []);

    useEffect(() => {
        const validation = validateMermaidSource(content.source);
        if (validation) {
            return undefined;
        }

        let cancelled = false;
        const timer = window.setTimeout(async () => {
            setIsRendering(true);
            try {
                const svg = await renderMermaidSvg(content, palette);
                if (!cancelled) {
                    setPreviewSvg(svg);
                    setPreviewError('');
                }
            } catch (error) {
                if (!cancelled) {
                    setPreviewSvg('');
                    setPreviewError(
                        error instanceof Error
                            ? error.message
                            : __('The diagram could not be rendered.', 'iarf-network'),
                    );
                }
            } finally {
                if (!cancelled) setIsRendering(false);
            }
        }, 300);

        return () => {
            cancelled = true;
            window.clearTimeout(timer);
        };
    }, [content, palette]);

    const update = (field: keyof MermaidContent, value: string) => {
        setContent((current) => ({ ...current, [field]: value }));
    };

    const validationError = validateMermaidSource(content.source);
    const visiblePreviewSvg = validationError ? '' : previewSvg;
    const visiblePreviewError = validationError || previewError;
    const visibleIsRendering = validationError ? false : isRendering;
    const canSave = Boolean(content.title.trim()) && !visiblePreviewError && !visibleIsRendering;

    return (
        <Dialog
            size="xl"
            title={sprintf(
                /* translators: %s: short name of the organisation. */
                __('%s editorial diagram', 'iarf-network'),
                networkShortName(),
            )}
            description={sprintf(
                /* translators: %s: short name of the organisation. */
                __(
                    'Mermaid source is saved; the %s visual style is applied when rendered.',
                    'iarf-network',
                ),
                networkShortName(),
            )}
            onClose={onClose}
            closeOnBackdrop={false}
            closeLabel={__('Close diagram editor', 'iarf-network')}
            bodyClassName="grid lg:grid-cols-[minmax(20rem,0.9fr)_minmax(24rem,1.1fr)]"
            footer={
                <>
                    <p className="m-0 mr-auto text-xs text-slate-600">
                        {__(
                            'The diagram remains editable and opens in the full-viewport vector viewer.',
                            'iarf-network',
                        )}
                    </p>
                    <Button variant="outline" onClick={onClose}>
                        {__('Cancel', 'iarf-network')}
                    </Button>
                    <Button
                        variant="primary"
                        disabled={!canSave}
                        onClick={() => onSave(normalizeMermaidContent(content))}
                    >
                        {__('Save diagram', 'iarf-network')}
                    </Button>
                </>
            }
        >
            <div className="space-y-4 border-b border-slate-200 p-4 lg:border-b-0 lg:border-r sm:p-6">
                <label className="block">
                    <span className="mb-1 block text-xs font-bold uppercase tracking-wide text-slate-600">
                        {__('Title', 'iarf-network')} <span className="text-red-600">*</span>
                    </span>
                    <input
                        data-autofocus
                        value={content.title}
                        onChange={(event) => update('title', event.target.value)}
                        maxLength={180}
                        className="w-full rounded-lg border border-slate-300 px-3 py-2.5"
                        placeholder={__('Application review process', 'iarf-network')}
                        required
                    />
                </label>

                <label className="block">
                    <span className="mb-1 block text-xs font-bold uppercase tracking-wide text-slate-600">
                        {__('Accessible description', 'iarf-network')}
                    </span>
                    <textarea
                        value={content.description}
                        onChange={(event) => update('description', event.target.value)}
                        maxLength={1200}
                        rows={3}
                        className="w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm"
                        placeholder={__(
                            'Describe the relationships or sequence conveyed by the diagram.',
                            'iarf-network',
                        )}
                    />
                    <span className="mt-1 block text-xs text-slate-500">
                        {__(
                            'Recommended for readers who cannot perceive the visual relationships.',
                            'iarf-network',
                        )}
                    </span>
                </label>

                <label className="block">
                    <span className="mb-1 block text-xs font-bold uppercase tracking-wide text-slate-600">
                        {__('Caption', 'iarf-network')}
                    </span>
                    <input
                        value={content.caption}
                        onChange={(event) => update('caption', event.target.value)}
                        maxLength={500}
                        className="w-full rounded-lg border border-slate-300 px-3 py-2.5"
                        placeholder={__(
                            'Optional editorial context or source note',
                            'iarf-network',
                        )}
                    />
                </label>

                <div>
                    <div className="mb-1 flex flex-wrap items-center justify-between gap-2">
                        <label
                            htmlFor="iarf-mermaid-source"
                            className="text-xs font-bold uppercase tracking-wide text-slate-600"
                        >
                            {__('Mermaid source', 'iarf-network')}
                        </label>
                        <button
                            type="button"
                            onClick={() => fileRef.current?.click()}
                            className="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-bold text-primary hover:bg-blue-50"
                        >
                            <Icon name="upload" className="mr-1" />{' '}
                            {__('Upload .mmd', 'iarf-network')}
                        </button>
                    </div>
                    <textarea
                        id="iarf-mermaid-source"
                        value={content.source}
                        onChange={(event) => update('source', event.target.value)}
                        rows={16}
                        spellCheck={false}
                        className="min-h-72 w-full rounded-lg border border-slate-300 bg-slate-950 p-4 font-mono text-sm leading-relaxed text-slate-100"
                        aria-describedby="iarf-mermaid-source-help"
                    />
                    <input
                        ref={fileRef}
                        type="file"
                        accept=".mmd,.mermaid,text/plain,text/markdown"
                        className="hidden"
                        onChange={async (event) => {
                            const file = event.target.files?.[0];
                            if (file && file.size > 200_000) {
                                setPreviewSvg('');
                                setPreviewError(
                                    __('Diagram files must be 200 KB or smaller.', 'iarf-network'),
                                );
                            } else if (file) {
                                update('source', await file.text());
                            }
                            event.target.value = '';
                        }}
                    />
                    <p id="iarf-mermaid-source-help" className="mt-1 text-xs text-slate-500">
                        {__(
                            'Web links are supported and open in a new tab. Security directives, custom themes, HTML labels, and script callbacks are disabled.',
                            'iarf-network',
                        )}
                    </p>
                </div>
            </div>

            <div className="flex min-h-[28rem] flex-col bg-slate-50 p-4 sm:p-6">
                <div className="mb-3 flex items-center justify-between gap-3">
                    <div>
                        <span className="text-xs font-bold uppercase tracking-wide text-slate-600">
                            {__('Preview', 'iarf-network')}
                        </span>
                        <p className="mt-0.5 text-xs text-slate-500">
                            {sprintf(
                                /* translators: %s: short name of the organisation. */
                                __('%s editorial colours and typography', 'iarf-network'),
                                networkShortName(),
                            )}
                        </p>
                    </div>
                    {visibleIsRendering && (
                        <span className="text-xs font-bold text-primary">
                            <Icon name="spinner" className="mr-1 animate-spin" />{' '}
                            {__('Rendering', 'iarf-network')}
                        </span>
                    )}
                </div>
                <div
                    ref={previewRef}
                    className="iarf-mermaid-editor-preview flex min-h-0 flex-1 flex-col"
                >
                    {visiblePreviewSvg ? (
                        <MermaidPreview key={visiblePreviewSvg} svg={visiblePreviewSvg} />
                    ) : visiblePreviewError ? (
                        <div
                            className="max-w-lg rounded-xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-950"
                            role="alert"
                        >
                            <strong className="block">
                                {__('Diagram preview unavailable', 'iarf-network')}
                            </strong>
                            <span className="mt-1 block">{visiblePreviewError}</span>
                        </div>
                    ) : (
                        <span className="text-sm text-slate-500">
                            {__('Enter a diagram to see its preview.', 'iarf-network')}
                        </span>
                    )}
                </div>
            </div>
        </Dialog>
    );
}
