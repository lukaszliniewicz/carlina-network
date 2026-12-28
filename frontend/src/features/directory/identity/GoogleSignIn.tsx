import type { ReactNode } from 'react';
import { googleStartUrl } from '@/api/identity';
import { __ } from '@/shared/i18n/wordpress';
import { ROUTE_PREFIX } from '@/shared/navigation/routePrefix';

type GoogleIntent = 'signin' | 'signup' | 'continue';

const labels = (): Record<GoogleIntent, string> => ({
    signin: __('Sign in with Google', 'iarf-network'),
    signup: __('Sign up with Google', 'iarf-network'),
    continue: __('Continue with Google', 'iarf-network'),
});

/** Google's button (assets/identity/google-button.css), with the label Google's guidelines allow for the step. */
export default function GoogleSignIn({
    intent = 'signin',
    block = false,
    children,
}: {
    intent?: GoogleIntent;
    block?: boolean;
    children?: ReactNode;
}) {
    const settings = window.IARF_Settings?.google_identity;
    if (!settings?.enabled || !settings.start_url || !settings.logo_url) return null;
    return (
        <div className="space-y-3">
            <a
                href={googleStartUrl(settings.start_url, ROUTE_PREFIX)}
                className={`iarf-google-button${block ? ' iarf-google-button--block' : ''}`}
            >
                <img src={settings.logo_url} alt="" width={20} height={20} />
                <span>{labels()[intent]}</span>
            </a>
            {children}
        </div>
    );
}
