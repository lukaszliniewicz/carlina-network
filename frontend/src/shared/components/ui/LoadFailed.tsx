import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { isRefused } from '@/shared/utils/isRefused';
import Button from './Button';

type FailedQuery = { error?: unknown; isFetching: boolean; refetch: () => unknown };

/**
 * Stands where a list or a record would be when it could not be loaded, so that nobody takes a
 * failure for "nothing here". Show it for `query.isLoadingError`: what was loaded before stays.
 */
export default function LoadFailed({
    query,
    message = __('The list could not be loaded.', 'iarf-network'),
    refused,
}: {
    query: FailedQuery;
    message?: string;
    /** What to say when the reader may not see it or it is gone. */
    refused?: string;
}) {
    const final = Boolean(refused) && isRefused(query.error);
    return (
        <div role="alert" className="px-4 py-10 text-center" data-iarf-load-failed="">
            <Icon
                name={final ? 'lock' : 'triangle-exclamation'}
                className="mb-3 text-3xl text-gray-400"
            />
            <p className="mb-4 text-gray-600">{final ? refused : message}</p>
            {!final && (
                <Button
                    variant="outline"
                    disabled={query.isFetching}
                    onClick={() => void query.refetch()}
                >
                    {__('Try again', 'iarf-network')}
                </Button>
            )}
        </div>
    );
}
