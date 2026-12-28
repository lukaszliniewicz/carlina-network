import { useId, useState } from 'react';
import { moveCover, uploadCover, type MemberProfile } from '@/api';
import { Button } from '@/shared/components/ui';
import CoverPositioner from '@/shared/media/CoverPositioner';
import { coverObjectPosition, type CoverPosition } from '@/shared/media/coverPosition';
import { __ } from '@/shared/i18n/wordpress';
import HeaderDialog from './HeaderDialog';
import { useCoverChange } from './useCoverChange';

const SMALLEST = { width: 1200, height: 300 };

/** The frame above a name on a wide window. A phone shows more of the height. */
const WIDE_FRAME = 5.9;

export interface PictureToPlace {
    url: string;
    position: CoverPosition;
    /** Absent when the picture is already the member's cover. */
    file?: File;
}

interface Props {
    member: MemberProfile;
    picture: PictureToPlace;
    onBack: () => void;
    onClose: () => void;
}

/** Second step of an own cover: which part of the picture shows. */
export default function PicturePlacer({ member, picture, onBack, onClose }: Props) {
    const helpId = useId();
    const [position, setPosition] = useState(picture.position);
    const [state, setState] = useState<'loading' | 'ready' | 'small' | 'broken'>('loading');
    const [problem, setProblem] = useState<string | null>(null);
    const save = useCoverChange(
        member,
        () =>
            picture.file
                ? uploadCover(member.id, picture.file, position)
                : moveCover(member.id, position),
        onClose,
        setProblem,
    );
    return (
        <HeaderDialog
            title={__('Place your picture', 'iarf-network')}
            closeLabel={__('Close', 'iarf-network')}
            onClose={onClose}
            error={problem}
            actions={
                <>
                    <Button
                        label={__('Back', 'iarf-network')}
                        disabled={save.isPending}
                        onClick={onBack}
                    />
                    <Button
                        variant="primary"
                        label={
                            save.isPending
                                ? __('Saving...', 'iarf-network')
                                : __('Save cover', 'iarf-network')
                        }
                        disabled={save.isPending || state !== 'ready'}
                        onClick={() => {
                            setProblem(null);
                            save.mutate();
                        }}
                    />
                </>
            }
        >
            <div className="picture-placer">
                <p id={helpId}>
                    {__('Drag the picture, or use the arrow keys or the sliders.', 'iarf-network')}
                </p>
                <CoverPositioner
                    imageUrl={picture.url}
                    position={position}
                    onChange={setPosition}
                    aspectRatio={WIDE_FRAME}
                    disabled={save.isPending}
                    describedBy={helpId}
                    labels={{
                        preview: __('Your cover: drag the picture to place it', 'iarf-network'),
                        image: __('Your picture', 'iarf-network'),
                        sliders: __('Position of the picture', 'iarf-network'),
                    }}
                    onLoad={({ naturalWidth, naturalHeight }) =>
                        setState(
                            naturalWidth < SMALLEST.width || naturalHeight < SMALLEST.height
                                ? 'small'
                                : 'ready',
                        )
                    }
                    onError={() => setState('broken')}
                >
                    {state === 'ready' && (
                        <figure className="picture-placer__phone">
                            <img
                                src={picture.url}
                                alt=""
                                style={{ objectPosition: coverObjectPosition(position) }}
                            />
                            <figcaption>{__('On a phone', 'iarf-network')}</figcaption>
                        </figure>
                    )}
                </CoverPositioner>
                {(state === 'small' || state === 'broken') && (
                    <p role="alert">
                        {state === 'small'
                            ? __(
                                  'This picture is too small for a cover. It needs to be at least 1200 pixels wide and 300 high.',
                                  'iarf-network',
                              )
                            : __('Failed to read selected image.', 'iarf-network')}
                    </p>
                )}
            </div>
        </HeaderDialog>
    );
}
