import { __, sprintf } from '@/shared/i18n/wordpress';
import React from 'react';
import Icon from '@/shared/components/Icon';
import type { ActivityAttachment } from '@/types';

interface DiagramGalleryProps {
    diagrams: ActivityAttachment[];
    onOpenViewer: (index: number) => void;
}

export default function DiagramGallery({ diagrams, onOpenViewer }: DiagramGalleryProps) {
    if (!diagrams?.length) return null;

    return (
        <div className="mt-2 grid grid-cols-1 gap-3">
            {diagrams.map((diagram, index) => (
                <figure
                    key={diagram.url}
                    className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm"
                >
                    <button
                        type="button"
                        className="group relative flex min-h-48 w-full items-center justify-center overflow-hidden bg-[linear-gradient(45deg,#f8fafc_25%,transparent_25%),linear-gradient(-45deg,#f8fafc_25%,transparent_25%),linear-gradient(45deg,transparent_75%,#f8fafc_75%),linear-gradient(-45deg,transparent_75%,#f8fafc_75%)] bg-[length:24px_24px] bg-[position:0_0,0_12px,12px_-12px,-12px_0] p-4 sm:min-h-64"
                        onClick={(event) => {
                            event.stopPropagation();
                            onOpenViewer(index);
                        }}
                        aria-label={
                            diagram.name
                                ? sprintf(
                                      /* translators: %s: name of the diagram. */
                                      __('Open diagram viewer: %s', 'iarf-network'),
                                      diagram.name,
                                  )
                                : __('Open diagram viewer', 'iarf-network')
                        }
                    >
                        <img
                            src={diagram.card_url || diagram.thumbnail || diagram.url}
                            alt={diagram.alt_text || diagram.name || __('Diagram', 'iarf-network')}
                            className="max-h-[32rem] w-full object-contain transition-transform duration-300 group-hover:scale-[1.015]"
                            loading="lazy"
                        />
                        <span className="absolute left-3 top-3 rounded-full border border-slate-200 bg-white/95 px-2.5 py-1 text-[11px] font-bold uppercase tracking-wider text-slate-600 shadow-sm">
                            {__('Diagram', 'iarf-network')}
                        </span>
                        <span className="absolute bottom-3 right-3 flex items-center gap-2 rounded-full bg-slate-950/80 px-3 py-2 text-xs font-bold text-white opacity-90 shadow-lg transition-opacity group-hover:opacity-100">
                            <Icon name="magnifying-glass-plus" /> {__('Explore', 'iarf-network')}
                        </span>
                    </button>
                    {(diagram.caption || diagram.name) && (
                        <figcaption className="border-t border-slate-100 px-4 py-2.5 text-xs text-slate-600">
                            {diagram.caption || diagram.name}
                        </figcaption>
                    )}
                </figure>
            ))}
        </div>
    );
}
