import ProductState from '@/shared/components/ProductState';
import { __ } from '@/shared/i18n/wordpress';

export type AddressWaitingState = NonNullable<
    NonNullable<Window['IARF_Settings']>['address_confirmation']
>;

const resendResults: Record<AddressWaitingState['result'], string> = {
    '': '',
    sent: __('We have sent the e-mail again.', 'iarf-network'),
    limited: __('Please wait an hour before asking for another e-mail.', 'iarf-network'),
    failed: __('We could not send the e-mail just now. Please try again later.', 'iarf-network'),
};

/** Shown to a member whose sign-up address is not confirmed yet. The resend is a plain form post to the site. */
export default function AddressWaiting({ waiting }: { waiting: AddressWaitingState }) {
    const result = resendResults[waiting.result];
    return (
        <ProductState
            kind="pending"
            title={__('Confirm your e-mail address', 'iarf-network')}
            message={__(
                'Open the link in the e-mail we sent you to confirm your address.',
                'iarf-network',
            )}
            actions={
                <form
                    method="post"
                    action={waiting.resend.url}
                    className="flex w-full flex-col items-center gap-3"
                >
                    <input type="hidden" name="action" value={waiting.resend.action} />
                    <input type="hidden" name="_wpnonce" value={waiting.resend.nonce} />
                    <button
                        type="submit"
                        className="rounded-lg bg-primary px-5 py-3 font-semibold text-white"
                    >
                        {__('Send the e-mail again', 'iarf-network')}
                    </button>
                    {result && (
                        <p role="status" className="text-sm text-gray-700">
                            {result}
                        </p>
                    )}
                </form>
            }
        />
    );
}
