import { useRef, useState, type ChangeEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { uploadAvatar, type MemberProfile } from '@/api';
import Icon from '@/shared/components/Icon';
import {
    hasUploadedAvatar,
    normalizeAvatarUrl,
    shouldRenderAvatarImage,
    withFailedAvatarUrl,
} from '@/shared/components/avatarFallback';
import { IconButton } from '@/shared/components/ui';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { convertHeicToJpeg, HEIC_ACCEPT, HeicConversionError } from '@/shared/utils/heic';
import { nameInitials } from '@/shared/utils/nameInitials';
import PhotoCropper from './PhotoCropper';
import RemovePhoto from './RemovePhoto';

function Photo({ member }: { member: MemberProfile }) {
    const [failedUrls, setFailedUrls] = useState<ReadonlySet<string>>(() => new Set());
    const url = normalizeAvatarUrl(member.avatar);

    if (shouldRenderAvatarImage(url, failedUrls))
        return (
            <img
                className="profile-photo"
                src={url}
                alt={member.name}
                width={168}
                height={168}
                onError={() => setFailedUrls((current) => withFailedAvatarUrl(current, url))}
            />
        );
    return (
        <span className="profile-photo profile-photo--initials" aria-hidden="true">
            {nameInitials(member.name) || <Icon name="user" />}
        </span>
    );
}

function ChangePhoto({ member }: { member: MemberProfile }) {
    const queryClient = useQueryClient();
    const inputRef = useRef<HTMLInputElement>(null);
    const [photo, setPhoto] = useState<File | null>(null);
    const read = useMutation({
        mutationFn: (file: File) => convertHeicToJpeg(file),
        onSuccess: setPhoto,
        onError: (error) =>
            toast.error(
                error instanceof HeicConversionError
                    ? error.message
                    : __('Failed to read selected image.', 'iarf-network'),
            ),
    });
    const uploadKey = ['member-photo', member.id];
    const upload = useMutation({
        // The photo panel shows the upload failure itself.
        meta: { showsOwnError: true },
        mutationKey: uploadKey,
        mutationFn: async (crop: () => Promise<File>) => uploadAvatar(member.id, await crop()),
        onSuccess: () => {
            setPhoto(null);
            return queryClient.invalidateQueries({ queryKey: ['member', member.slug] });
        },
    });
    const pick = (event: ChangeEvent<HTMLInputElement>) => {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (file) read.mutate(file);
    };
    const uploadProblem = upload.isError
        ? getApiErrorMessage(upload.error, __('Failed to upload avatar.', 'iarf-network'))
        : null;

    return (
        <>
            <IconButton
                className="profile-photo__change"
                icon="camera"
                aria-label={__('Change profile photo', 'iarf-network')}
                title={__('Change profile photo', 'iarf-network')}
                disabled={read.isPending || upload.isPending}
                onClick={() => inputRef.current?.click()}
            />
            <input
                ref={inputRef}
                type="file"
                hidden
                accept={`image/*,${HEIC_ACCEPT}`}
                onChange={pick}
            />
            {photo && (
                <PhotoCropper
                    photo={photo}
                    saving={upload.isPending}
                    error={uploadProblem}
                    onSave={(crop) => {
                        // Two clicks can arrive before the button is drawn as disabled.
                        if (!queryClient.isMutating({ mutationKey: uploadKey }))
                            upload.mutate(crop);
                    }}
                    onClose={() => {
                        upload.reset();
                        setPhoto(null);
                    }}
                />
            )}
        </>
    );
}

export default function ProfilePhoto({
    member,
    canChange,
}: {
    member: MemberProfile;
    canChange: boolean;
}) {
    return (
        <div className="profile-photo-frame">
            <Photo member={member} />
            {canChange && <ChangePhoto member={member} />}
            {canChange && hasUploadedAvatar(member) && <RemovePhoto member={member} />}
        </div>
    );
}
