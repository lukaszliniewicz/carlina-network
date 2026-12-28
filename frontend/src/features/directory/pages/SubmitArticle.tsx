import { toast } from '@/shared/feedback';
import React, { useEffect, useRef, useState } from 'react';
import { useForm, Controller, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { useMutation } from '@tanstack/react-query';
import { submitArticle } from '@/api';
import RichTextEditor from '@/shared/components/RichTextEditor';
import MediaLibraryModal from '@/shared/components/MediaLibraryModal';
import Icon from '../../../shared/components/Icon';
import { usePicturesPending } from '@/shared/editor/picturesPending';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { readDraft } from '@/shared/drafts/draftStore';
import { useDraftKeeper } from '@/shared/drafts/useDraftKeeper';
import DraftNotice from '@/shared/drafts/DraftNotice';

const articleSchema = () =>
    z.object({
        title: z.string().min(1, __('Title is required', 'iarf-network')),
        featured_image: z.string().optional().or(z.literal('')),
        content: z.string().min(1, __('Content is required', 'iarf-network')),
    });

type ArticleFormValues = z.infer<ReturnType<typeof articleSchema>>;

const DRAFT_KIND = 'article';
const DRAFT_PLACE = 'new';
const EMPTY_ARTICLE: ArticleFormValues = { title: '', featured_image: '', content: '' };

const readArticleDraft = (stored: unknown): ArticleFormValues | null => {
    if (!stored || typeof stored !== 'object') return null;
    const { title, featured_image, content } = stored as Record<string, unknown>;
    if (typeof title !== 'string' || typeof content !== 'string') return null;
    return {
        title,
        content,
        featured_image: typeof featured_image === 'string' ? featured_image : '',
    };
};

export default function SubmitArticle() {
    const [kept] = useState(() => readDraft(DRAFT_KIND, DRAFT_PLACE, readArticleDraft));
    const [keptAt, setKeptAt] = useState<number | null>(kept?.keptAt ?? null);
    const {
        register,
        control,
        handleSubmit,
        setValue,
        reset,
        formState: { errors },
    } = useForm<ArticleFormValues>({
        resolver: zodResolver(articleSchema()),
        defaultValues: kept?.value ?? EMPTY_ARTICLE,
    });
    const picturesPending = usePicturesPending();
    const [showMediaLibrary, setShowMediaLibrary] = useState(false);
    const [success, setSuccess] = useState(false);
    // The form was long and the page stays where its end was, so the thanks would be out of sight above.
    const thanksRef = useRef<HTMLHeadingElement>(null);
    useEffect(() => {
        if (!success) return;
        thanksRef.current?.scrollIntoView({ block: 'center' });
        thanksRef.current?.focus({ preventScroll: true });
    }, [success]);

    const featuredImage = useWatch({ control, name: 'featured_image' });
    const article = useWatch({ control });
    const { forget } = useDraftKeeper(
        DRAFT_KIND,
        DRAFT_PLACE,
        article.title || article.content || article.featured_image ? article : null,
    );

    const discardDraft = () => {
        forget();
        setKeptAt(null);
        reset(EMPTY_ARTICLE);
    };

    const mutation = useMutation({
        mutationFn: (data: ArticleFormValues) => submitArticle(data),
        onSuccess: () => {
            setSuccess(true);
            forget();
            setKeptAt(null);
            reset(EMPTY_ARTICLE);
        },
        onError: (error) =>
            toast.error(getApiErrorMessage(error, __('Submission failed', 'iarf-network'))),
    });

    if (success) {
        return (
            <div className="max-w-2xl mx-auto py-20 px-4 text-center">
                <div className="bg-white rounded-xl shadow-sm border border-green-100 p-12 animate-fade-in">
                    <div className="w-16 h-16 bg-green-100 text-green-600 rounded-full flex items-center justify-center mx-auto mb-4 text-3xl">
                        <Icon name="check" />
                    </div>
                    <h1
                        ref={thanksRef}
                        tabIndex={-1}
                        className="text-2xl font-bold text-gray-800 mb-2 focus:outline-none"
                    >
                        {__('Article Submitted!', 'iarf-network')}
                    </h1>
                    <p className="text-gray-600 mb-6">
                        {__(
                            'Thank you for your contribution. Your article has been submitted for review by the editorial team.',
                            'iarf-network',
                        )}
                    </p>
                    <button
                        onClick={() => setSuccess(false)}
                        className="text-primary font-bold hover:underline"
                    >
                        {__('Submit another article', 'iarf-network')}
                    </button>
                </div>
            </div>
        );
    }

    return (
        <div className="max-w-4xl mx-auto pb-12 animate-fade-in">
            <div className="mb-8">
                <h1 className="text-3xl font-heading font-bold text-primary">
                    {__('Submit an Article', 'iarf-network')}
                </h1>
                <p className="text-muted">
                    {sprintf(
                        /* translators: %s: short name of the organisation. */
                        __(
                            'Share your news, stories, or reports with the %s community.',
                            'iarf-network',
                        ),
                        networkShortName(),
                    )}
                </p>
            </div>

            <div className="bg-white rounded-xl border border-gray-200 shadow-sm p-6 md:p-8">
                {keptAt !== null && (
                    <DraftNotice keptAt={keptAt} onDiscard={discardDraft} className="mb-6" />
                )}
                <form
                    onSubmit={handleSubmit((data) => mutation.mutate(data))}
                    className="space-y-6"
                >
                    <div>
                        <label
                            htmlFor="article-title"
                            className="block text-sm font-bold text-gray-700 mb-1"
                        >
                            {__('Article Title', 'iarf-network')}{' '}
                            <span aria-hidden="true" className="text-red-500">
                                *
                            </span>
                        </label>
                        <input
                            id="article-title"
                            aria-required="true"
                            aria-invalid={Boolean(errors.title)}
                            aria-describedby={errors.title ? 'article-title-error' : undefined}
                            {...register('title', {
                                required: __('Title is required', 'iarf-network'),
                            })}
                            className="w-full p-3 border border-gray-300 rounded-lg focus:border-primary focus:ring-1 focus:ring-blue-100 text-lg font-bold"
                            placeholder={__('Enter a descriptive title', 'iarf-network')}
                        />
                        {errors.title && (
                            <span
                                id="article-title-error"
                                role="alert"
                                className="text-xs text-red-500 mt-1"
                            >
                                {errors.title.message}
                            </span>
                        )}
                    </div>

                    <div>
                        <p className="mb-1 mt-0 text-sm font-bold text-gray-700">
                            {__('Featured Image', 'iarf-network')}
                        </p>
                        <div className="flex gap-4 items-start">
                            {featuredImage ? (
                                <div className="relative w-40 aspect-video rounded-lg overflow-hidden border border-gray-200 group bg-gray-50">
                                    <img
                                        src={featuredImage}
                                        alt={__('Featured', 'iarf-network')}
                                        className="w-full h-full object-cover"
                                    />
                                    <button
                                        type="button"
                                        aria-label={__('Remove the featured image', 'iarf-network')}
                                        onClick={() => setValue('featured_image', '')}
                                        className="absolute top-1 right-1 bg-red-500 text-white w-6 h-6 rounded-full flex items-center justify-center reveal-on-hover group-hover:opacity-100 transition-opacity"
                                    >
                                        <Icon name="times" className="text-xs" />
                                    </button>
                                </div>
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => setShowMediaLibrary(true)}
                                    className="w-40 aspect-video rounded-lg border-2 border-dashed border-gray-300 flex flex-col items-center justify-center cursor-pointer hover:bg-gray-50 hover:border-primary transition-colors text-gray-500 hover:text-primary"
                                >
                                    <Icon name="image" className="text-2xl mb-1" />
                                    <span className="text-xs font-bold">
                                        {__('Select Image', 'iarf-network')}
                                    </span>
                                </button>
                            )}
                            <div className="flex-1 text-sm text-gray-500 mt-1">
                                <p>
                                    {__(
                                        'Upload a high-quality image to represent your article (Landscape orientation preferred).',
                                        'iarf-network',
                                    )}
                                </p>
                            </div>
                        </div>
                        <input type="hidden" {...register('featured_image')} />
                    </div>

                    <div>
                        <p className="mb-1 mt-0 text-sm font-bold text-gray-700">
                            {__('Content', 'iarf-network')}{' '}
                            <span aria-hidden="true" className="text-red-500">
                                *
                            </span>
                        </p>
                        <Controller
                            name="content"
                            control={control}
                            rules={{ required: __('Content is required', 'iarf-network') }}
                            render={({ field }) => (
                                <RichTextEditor
                                    value={field.value}
                                    onChange={field.onChange}
                                    ariaLabel={__('Content', 'iarf-network')}
                                />
                            )}
                        />
                        {errors.content && (
                            <span role="alert" className="text-xs text-red-500 mt-1">
                                {errors.content.message}
                            </span>
                        )}
                    </div>

                    <div className="pt-4 border-t border-gray-100 flex justify-end gap-3">
                        <button
                            type="submit"
                            disabled={mutation.isPending || picturesPending}
                            className="bg-primary text-white px-8 py-3 rounded-lg font-bold hover:opacity-90 shadow-md hover:shadow-lg transition-all disabled:opacity-70 disabled:cursor-not-allowed flex items-center gap-2"
                        >
                            {mutation.isPending ? (
                                <Icon name="spinner" className="animate-spin" />
                            ) : (
                                <Icon name="paper-plane" />
                            )}
                            {mutation.isPending
                                ? __('Submitting...', 'iarf-network')
                                : __('Submit for Review', 'iarf-network')}
                        </button>
                    </div>
                </form>
            </div>

            {showMediaLibrary && (
                <MediaLibraryModal
                    mediaType="image"
                    onSelect={(url) => {
                        setValue('featured_image', url);
                        setShowMediaLibrary(false);
                    }}
                    onClose={() => setShowMediaLibrary(false)}
                />
            )}
        </div>
    );
}
