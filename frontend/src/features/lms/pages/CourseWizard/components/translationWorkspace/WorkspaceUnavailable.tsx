import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';

/** Said when the course read holds nothing that could be translated. */
export default function WorkspaceUnavailable({ onExit }: { onExit: () => void }) {
    return (
        <div
            className="fixed inset-0 z-[10055] flex items-center justify-center bg-gray-50 p-6"
            role="alert"
        >
            <div className="max-w-lg rounded-2xl border border-red-200 bg-white p-6 text-center shadow-xl">
                <Heading as="h1" size="section" weight="bold" className="text-gray-950">
                    {__('Translation workspace could not be opened', 'iarf-network')}
                </Heading>
                <p className="mt-2 text-sm leading-6 text-gray-600">
                    {__(
                        'The course source projection is empty. Return to course management and reload the course before trying again.',
                        'iarf-network',
                    )}
                </p>
                <button
                    type="button"
                    onClick={onExit}
                    className="inline-flex items-center gap-1.5 mt-4 rounded-xl bg-primary px-4 py-2 text-sm font-bold text-white"
                >
                    <Icon name="arrow-left" /> {__('Return to management', 'iarf-network')}
                </button>
            </div>
        </div>
    );
}
