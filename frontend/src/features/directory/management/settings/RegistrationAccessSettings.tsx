import { useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
    NEW_MEMBER_GROUPS_KEY,
    readGoogleSettings,
    readRegistrationPolicy,
    SIGN_UP_REVIEWERS_KEY,
} from '@/api/registrationSettings';
import type { CatalogueField } from '../../fields/catalogue';
import { Button } from '@/shared/components/ui';
import { getApiErrorMessage } from '@/shared/utils/errors';
import NewMemberGroups from './NewMemberGroups';
import RegistrationPolicySettings from './RegistrationPolicySettings';
import GoogleIdentitySettings from './GoogleIdentitySettings';
import SignUpReviewers from './SignUpReviewers';
import { __ } from '@/shared/i18n/wordpress';

export default function RegistrationAccessSettings({ fields }: { fields: CatalogueField[] }) {
    const queryClient = useQueryClient();
    const [notice, setNotice] = useState('');
    const policy = useQuery({
        queryKey: ['registration-policy-settings'],
        queryFn: ({ signal }) => readRegistrationPolicy(signal),
        retry: false,
        staleTime: Infinity,
        refetchOnWindowFocus: false,
    });
    const google = useQuery({
        queryKey: ['google-identity-settings'],
        queryFn: ({ signal }) => readGoogleSettings(signal),
        retry: false,
        staleTime: Infinity,
        refetchOnWindowFocus: false,
    });
    return (
        <div className="space-y-6">
            <Button
                onClick={() => {
                    setNotice('');
                    void policy.refetch();
                    void google.refetch();
                    void queryClient.invalidateQueries({ queryKey: NEW_MEMBER_GROUPS_KEY });
                    void queryClient.invalidateQueries({ queryKey: SIGN_UP_REVIEWERS_KEY });
                }}
                disabled={policy.isFetching || google.isFetching}
            >
                {__('Reload access settings', 'iarf-network')}
            </Button>
            {notice && <p role="status">{notice}</p>}
            {(policy.isPending || google.isPending) && (
                <p role="status">{__('Loading access settings…', 'iarf-network')}</p>
            )}
            {(policy.isError || google.isError) && (
                <p role="alert" className="text-sm text-red-700">
                    {getApiErrorMessage(
                        policy.error ?? google.error,
                        __('Access settings could not be loaded.', 'iarf-network'),
                    )}
                </p>
            )}
            {policy.data && (
                <RegistrationPolicySettings
                    key={policy.data.revision}
                    state={policy.data}
                    saved={(result) => {
                        queryClient.setQueryData(['registration-policy-settings'], result);
                        setNotice(__('Registration policy saved.', 'iarf-network'));
                    }}
                />
            )}
            <SignUpReviewers />
            <NewMemberGroups />
            {google.data && (
                <GoogleIdentitySettings
                    key={google.data.revision}
                    state={google.data}
                    fields={fields}
                    saved={(result) => {
                        queryClient.setQueryData(['google-identity-settings'], result);
                        setNotice(__('Google sign-in settings saved.', 'iarf-network'));
                    }}
                />
            )}
        </div>
    );
}
