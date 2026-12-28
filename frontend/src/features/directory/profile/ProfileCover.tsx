import { useState } from 'react';
import { resetCover, type CoverPicture, type MemberProfile } from '@/api';
import { Button } from '@/shared/components/ui';
import { confirmDialog } from '@/shared/feedback';
import { coverObjectPosition } from '@/shared/media/coverPosition';
import { __ } from '@/shared/i18n/wordpress';
import CoverChooser from './CoverChooser';
import { CoverArt } from './coverArt';
import { coverOf, pictureOf } from './coverNames';
import { useCoverChange } from './useCoverChange';

function Picture({ picture, onError }: { picture: CoverPicture; onError: () => void }) {
    return (
        <img
            src={picture.url}
            srcSet={picture.srcset || undefined}
            sizes="100vw"
            width={picture.width}
            height={picture.height}
            alt=""
            fetchPriority="high"
            style={{ objectPosition: coverObjectPosition(picture) }}
            onError={onError}
        />
    );
}

interface Props {
    member: MemberProfile;
    canChange: boolean;
    /** Administrators can take somebody else's picture down. */
    canReset: boolean;
}

export default function ProfileCover({ member, canChange, canReset }: Props) {
    const [choosing, setChoosing] = useState(false);
    const [failedUrl, setFailedUrl] = useState('');
    const picture = pictureOf(member);
    const reset = useCoverChange(member, () => resetCover(member.id));
    const askToReset = async () => {
        const agreed = await confirmDialog({
            title: __('Remove this cover picture?', 'iarf-network'),
            message: __(
                'The picture is deleted, and one of the drawings takes its place.',
                'iarf-network',
            ),
            confirmLabel: __('Remove picture', 'iarf-network'),
            tone: 'danger',
        });
        if (agreed) reset.mutate();
    };
    return (
        <div className="profile-cover">
            {picture && picture.url !== failedUrl ? (
                <Picture picture={picture} onError={() => setFailedUrl(picture.url)} />
            ) : (
                <CoverArt name={coverOf(member)} />
            )}
            {(canChange || (canReset && picture)) && (
                <div className="profile-column profile-cover__change">
                    {canChange ? (
                        <Button
                            icon="image"
                            label={__('Change cover', 'iarf-network')}
                            onClick={() => setChoosing(true)}
                        />
                    ) : (
                        <Button
                            icon="trash"
                            label={__('Remove cover picture', 'iarf-network')}
                            disabled={reset.isPending}
                            onClick={() => void askToReset()}
                        />
                    )}
                </div>
            )}
            {choosing && <CoverChooser member={member} onClose={() => setChoosing(false)} />}
        </div>
    );
}
