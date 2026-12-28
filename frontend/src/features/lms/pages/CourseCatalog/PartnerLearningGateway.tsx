import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';

export default function PartnerLearningGateway({
    expanded,
    onToggle,
    filtered = false,
}: {
    expanded: boolean;
    onToggle: () => void;
    filtered?: boolean;
}) {
    return (
        <button
            id="partner-learning-heading"
            type="button"
            aria-expanded={expanded}
            aria-controls="partner-learning-panel"
            onClick={onToggle}
            className="partner-learning-gateway group flex h-full min-h-72 w-full scroll-mt-24 flex-col overflow-hidden rounded-xl border border-border bg-white text-left shadow-sm transition hover:border-sky-400 hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
        >
            <span
                className="partner-learning-gateway-visual flex aspect-video w-full items-center justify-center border-b border-border bg-gray-50 text-5xl text-sky-600"
                aria-hidden="true"
            >
                <Icon name="handshake" />
            </span>
            <span className="flex flex-1 flex-col p-5">
                <span className="partner-learning-gateway-kicker mb-3 text-xs font-bold uppercase tracking-wider text-sky-700">
                    {__('Partner learning', 'iarf-network')}
                </span>
                <span className="partner-learning-gateway-title mb-3 text-xl font-bold leading-snug text-slate-950">
                    {__('Learn with our partners', 'iarf-network')}
                </span>
                <span className="partner-learning-gateway-body text-sm leading-6 text-slate-700">
                    {__(
                        'Explore selected courses and learning opportunities delivered by our partner institutions.',
                        'iarf-network',
                    )}
                </span>
                {filtered && (
                    <span className="mt-3 text-xs leading-5 text-slate-500">
                        {__(
                            'Browse all partner offerings. Catalogue filters apply to our own programmes.',
                            'iarf-network',
                        )}
                    </span>
                )}
                <span className="mt-auto flex items-center justify-between gap-3 pt-5 text-sm font-bold text-primary">
                    {expanded
                        ? __('Hide partner courses', 'iarf-network')
                        : __('Explore partner courses', 'iarf-network')}
                    <Icon name={expanded ? 'chevron-up' : 'chevron-down'} />
                </span>
            </span>
        </button>
    );
}
