import { useState, type CSSProperties, type ReactNode, type Ref } from 'react';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import { Heading } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { interfaceLocale } from '@/shared/i18n';
import { coverObjectPosition } from '@/shared/media/coverPosition';
import type { CatalogueHeaderDraft } from './useCatalogueIntroDraft';

const primary = (value: string): string => value.trim().toLowerCase().split(/[-_]/)[0] ?? '';

interface CatalogueHeaderProps {
    header: CatalogueHeaderDraft;
    description: string;
    /** The localised title and intro, each with the language it is in. */
    titleDisplay?: string;
    titleLanguage?: string;
    descriptionDisplay?: string;
    descriptionLanguage?: string;
    mediaRef?: Ref<HTMLDivElement>;
    actions?: ReactNode;
    editing?: boolean;
}

export default function CatalogueHeader({
    header,
    description,
    titleDisplay,
    titleLanguage,
    descriptionDisplay,
    descriptionLanguage,
    mediaRef,
    actions,
    editing,
}: CatalogueHeaderProps) {
    const [failedImage, setFailedImage] = useState('');
    const hasImage = Boolean(header.imageUrl && failedImage !== header.imageUrl);
    // Each text is marked with its own language when it differs from the interface. The
    // title and intro are translated separately, so one can fall back to the source while
    // the other is translated. An editing preview shows the source draft, unmarked.
    const markedLanguage = (language?: string): string | undefined =>
        !editing && language && primary(language) !== primary(interfaceLocale)
            ? language
            : undefined;
    const shownTitle = !editing && titleDisplay ? titleDisplay : header.title;
    const shownDescription = !editing && descriptionDisplay ? descriptionDisplay : description;
    const titleLang = markedLanguage(titleLanguage);
    const descriptionLang = markedLanguage(descriptionLanguage);
    return (
        <header className={`catalogue-hero${hasImage ? ' catalogue-hero--image' : ''}`}>
            <div className="catalogue-hero-media" ref={mediaRef} aria-hidden="true">
                {hasImage && (
                    <img
                        src={header.imageUrl}
                        alt=""
                        className="catalogue-hero-image"
                        style={{ objectPosition: coverObjectPosition(header.imagePosition) }}
                        fetchPriority="high"
                        onError={() => setFailedImage(header.imageUrl)}
                    />
                )}
            </div>
            {hasImage && (
                <div
                    className="catalogue-hero-scrim"
                    aria-hidden="true"
                    style={
                        {
                            '--catalogue-overlay-color': header.overlayColor,
                            '--catalogue-overlay-opacity': header.overlayIntensity / 100,
                        } as CSSProperties
                    }
                />
            )}
            {actions && <div className="catalogue-hero-actions">{actions}</div>}
            <div className="catalogue-hero-content">
                {editing && (
                    <span className="catalogue-hero-preview-note">
                        <Icon name="pen" /> {__('Unsaved header preview', 'iarf-network')}
                    </span>
                )}
                <Heading as="h1" size="page" className="catalogue-hero-title" lang={titleLang}>
                    {shownTitle.trim() || __('E-Learning Platform', 'iarf-network')}
                </Heading>
                {shownDescription && (
                    <SafeHtml
                        as="div"
                        className="catalogue-hero-description prose"
                        html={shownDescription}
                        lang={descriptionLang}
                    />
                )}
            </div>
        </header>
    );
}
