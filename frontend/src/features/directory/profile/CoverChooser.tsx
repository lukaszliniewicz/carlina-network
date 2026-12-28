import { useEffect, useId, useRef, useState, type ChangeEvent } from 'react';
import { useMutation } from '@tanstack/react-query';
import { chooseCover, type MemberProfile } from '@/api';
import { Button } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { convertHeicToJpeg, HEIC_ACCEPT, HeicConversionError } from '@/shared/utils/heic';
import HeaderDialog from './HeaderDialog';
import PicturePlacer, { type PictureToPlace } from './PicturePlacer';
import { CoverArt } from './coverArt';
import { COVER_NAMES, coverLabel, coverOf, pictureOf, type CoverName } from './coverNames';
import { useCoverChange } from './useCoverChange';

const LARGEST_FILE = 10 * 1024 * 1024;

interface Props {
    member: MemberProfile;
    onClose: () => void;
}

export default function CoverChooser({ member, onClose }: Props) {
    const groupId = useId();
    const inputRef = useRef<HTMLInputElement>(null);
    const current = pictureOf(member);
    const [chosen, setChosen] = useState<CoverName | null>(() =>
        current ? null : coverOf(member),
    );
    const [picture, setPicture] = useState<PictureToPlace | null>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const save = useCoverChange(
        member,
        (name: CoverName) => chooseCover(member.id, name),
        onClose,
        setProblem,
    );
    const read = useMutation({
        mutationFn: (file: File) => convertHeicToJpeg(file),
        onSuccess: (file) =>
            setPicture({ file, url: URL.createObjectURL(file), position: { x: 50, y: 50 } }),
        onError: (error) =>
            setProblem(
                error instanceof HeicConversionError
                    ? error.message
                    : __('Failed to read selected image.', 'iarf-network'),
            ),
    });
    useEffect(
        () => () => {
            if (picture?.file) URL.revokeObjectURL(picture.url);
        },
        [picture],
    );
    const pick = (event: ChangeEvent<HTMLInputElement>) => {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file) return;
        if (file.size > LARGEST_FILE) {
            setProblem(__('This picture is larger than 10 MB.', 'iarf-network'));
            return;
        }
        setProblem(null);
        read.mutate(file);
    };

    if (picture)
        return (
            <PicturePlacer
                member={member}
                picture={picture}
                onBack={() => setPicture(null)}
                onClose={onClose}
            />
        );
    return (
        <HeaderDialog
            title={__('Choose a cover', 'iarf-network')}
            closeLabel={__('Close', 'iarf-network')}
            onClose={onClose}
            error={problem}
            actions={
                <>
                    <Button label={__('Cancel', 'iarf-network')} onClick={onClose} />
                    <Button
                        variant="primary"
                        label={
                            save.isPending
                                ? __('Saving...', 'iarf-network')
                                : __('Save cover', 'iarf-network')
                        }
                        disabled={save.isPending || !chosen}
                        onClick={() => {
                            if (!chosen) return;
                            setProblem(null);
                            save.mutate(chosen);
                        }}
                    />
                </>
            }
        >
            <fieldset className="cover-choices" disabled={save.isPending}>
                <legend className="sr-only">{__('Covers', 'iarf-network')}</legend>
                {COVER_NAMES.map((name) => (
                    <label key={name} className="cover-choice">
                        <input
                            type="radio"
                            name={groupId}
                            value={name}
                            checked={name === chosen}
                            onChange={() => setChosen(name)}
                        />
                        <span className="profile-cover">
                            <CoverArt name={name} />
                        </span>
                        <span className="cover-choice__name">{coverLabel(name)}</span>
                    </label>
                ))}
            </fieldset>
            {current && chosen && (
                <p className="own-picture__note" role="status">
                    {__('Saving a drawing deletes your own picture.', 'iarf-network')}
                </p>
            )}
            <div className="own-picture">
                <Button
                    icon="image"
                    label={
                        current
                            ? __('Use another picture', 'iarf-network')
                            : __('Use your own picture', 'iarf-network')
                    }
                    disabled={read.isPending || save.isPending}
                    onClick={() => inputRef.current?.click()}
                />
                {current && (
                    <Button
                        label={__('Move your picture', 'iarf-network')}
                        disabled={read.isPending || save.isPending}
                        onClick={() =>
                            setPicture({
                                url: current.url,
                                position: { x: current.x, y: current.y },
                            })
                        }
                    />
                )}
                <p>
                    {__(
                        'JPG, PNG, WebP or HEIC, at least 1200 pixels wide, up to 10 MB. Only signed-in members can see it.',
                        'iarf-network',
                    )}
                </p>
                <input
                    ref={inputRef}
                    type="file"
                    hidden
                    aria-label={__('Your own picture', 'iarf-network')}
                    accept={`image/jpeg,image/png,image/webp,${HEIC_ACCEPT}`}
                    onChange={pick}
                />
            </div>
        </HeaderDialog>
    );
}
