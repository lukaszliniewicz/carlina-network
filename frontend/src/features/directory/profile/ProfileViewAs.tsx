import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import type { useProfileViewAs } from './useProfileViewAs';
import './profileViewAs.css';

/** Says whose view of the page this is. Takes the place of the sections, which are the owner's. */
export default function ProfileViewAs({
    viewer,
    shown,
    failed,
    withFriends,
    view,
}: ReturnType<typeof useProfileViewAs>) {
    const status = () => {
        if (failed) return __('This view could not be loaded.', 'iarf-network');
        if (!shown) return __('Loading this view…', 'iarf-network');
        return viewer === 'friend'
            ? __(
                  'This is how a friend sees your profile. Friends can also open your activity and groups.',
                  'iarf-network',
              )
            : __(
                  'This is how other members see your profile. They can also open your activity and groups.',
                  'iarf-network',
              );
    };
    return (
        <div className="profile-view-as">
            <p role="status">
                <Icon name="eye" />
                {status()}
            </p>
            {withFriends && (
                <button
                    type="button"
                    onClick={() => view(viewer === 'member' ? 'friend' : 'member')}
                >
                    {viewer === 'member'
                        ? __('See it as a friend', 'iarf-network')
                        : __('See it as another member', 'iarf-network')}
                </button>
            )}
            <button type="button" onClick={() => view(null)}>
                {__('Back to your view', 'iarf-network')}
            </button>
        </div>
    );
}
