import { MutationCache, QueryClient } from '@tanstack/react-query';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { NETWORK_QUERY_DEFAULTS } from './networkQueryPolicy';

export function createNetworkQueryClient() {
    return new QueryClient({
        defaultOptions: {
            queries: NETWORK_QUERY_DEFAULTS,
        },
        mutationCache: new MutationCache({
            // A failed change tells the member it failed, unless the mutation has its own onError or
            // shows the failure on its screen (meta.showsOwnError): the member then reads one message.
            onError: (error, _variables, _onMutateResult, mutation) => {
                if (mutation.options.onError || mutation.meta?.showsOwnError) return;
                toast.error(
                    getApiErrorMessage(
                        error,
                        __('The change could not be saved. Please try again.', 'iarf-network'),
                    ),
                );
            },
        }),
    });
}
