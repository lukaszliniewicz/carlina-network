import type { PartnerLearningCatalogue, PartnerLearningItem } from '@/api';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';

interface PartnerLearningSectionProps {
    catalogue?: PartnerLearningCatalogue;
}

const plainText = (value: string): string =>
    value
        .replace(/<style\b[^>]*>[\s\S]*?<\/style>/gi, ' ')
        .replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, ' ')
        .replace(/<[^>]+>/g, ' ')
        .replace(/&nbsp;/gi, ' ')
        .replace(/&amp;/gi, '&')
        .replace(/&quot;/gi, '"')
        .replace(/&#0*39;|&apos;/gi, "'")
        .replace(/\s+/g, ' ')
        .trim();

const itemByline = (item: PartnerLearningItem): string =>
    item.authors
        .map((author) => author.display_name || author.name || '')
        .filter(Boolean)
        .slice(0, 2)
        .join(', ');

export default function PartnerLearningSection({ catalogue }: PartnerLearningSectionProps) {
    const providers = (catalogue?.providers || []).filter((provider) => provider.items.length > 0);
    if (!catalogue?.enabled || catalogue.status !== 'ready' || providers.length === 0) return null;

    return (
        <section aria-labelledby="partner-learning-results-heading">
            <div className="mb-8 flex flex-col gap-4 sm:mb-10 sm:flex-row sm:items-end sm:justify-between">
                <div className="max-w-3xl">
                    <Heading
                        as="h2"
                        size="catalogue"
                        weight="light"
                        id="partner-learning-results-heading"
                        className="text-gray-900"
                    >
                        {__('Partner Learning', 'iarf-network')}
                    </Heading>
                    <p className="mt-3 text-sm leading-6 text-gray-600">
                        {sprintf(
                            /* translators: %s: short name of the organisation. */
                            __(
                                "Selected learning delivered on our partners' platforms. Review the details in the %s Library before continuing to the provider.",
                                'iarf-network',
                            ),
                            networkShortName(),
                        )}
                    </p>
                </div>
                {catalogue.root?.permalink && (
                    <a
                        href={catalogue.root.permalink}
                        className="inline-flex flex-none items-center gap-2 text-sm font-medium text-primary hover:underline"
                    >
                        {__('Browse the Library collection', 'iarf-network')}{' '}
                        <Icon name="arrow-up-right-from-square" />
                    </a>
                )}
            </div>
            <div className="space-y-12">
                {providers.map((provider) => (
                    <article key={provider.id} aria-labelledby={`partner-provider-${provider.id}`}>
                        <div className="mb-7 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div className="max-w-3xl">
                                <Heading
                                    as="h3"
                                    size="subsection"
                                    id={`partner-provider-${provider.id}`}
                                    className="text-gray-900"
                                >
                                    {provider.title}
                                </Heading>
                                {provider.description && (
                                    <p className="mt-2 text-sm leading-6 text-gray-600">
                                        {plainText(provider.description)}
                                    </p>
                                )}
                            </div>
                            {provider.permalink && (
                                <a
                                    href={provider.permalink}
                                    className="inline-flex flex-none items-center gap-1.5 text-sm font-medium text-primary hover:underline"
                                >
                                    {sprintf(
                                        /* translators: %s: the name of the partner provider. */
                                        __('View all from %s', 'iarf-network'),
                                        provider.title,
                                    )}{' '}
                                    <Icon name="arrow-right" />
                                </a>
                            )}
                        </div>
                        <div className="grid grid-cols-1 gap-6 md:grid-cols-2 xl:grid-cols-3">
                            {provider.items.map((item) => {
                                const byline = itemByline(item);
                                return (
                                    <a
                                        key={item.id}
                                        href={item.permalink}
                                        className="group flex h-full flex-col overflow-hidden rounded-xl border border-border bg-white shadow-sm transition-all hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
                                    >
                                        <div className="relative aspect-video overflow-hidden bg-gray-100">
                                            {item.cover_url || item.thumbnail_url ? (
                                                <img
                                                    src={item.cover_url || item.thumbnail_url}
                                                    alt=""
                                                    loading="lazy"
                                                    decoding="async"
                                                    onError={(event) => {
                                                        const image = event.currentTarget;
                                                        if (
                                                            item.thumbnail_url &&
                                                            image.dataset.thumbnailFallback !==
                                                                'true'
                                                        ) {
                                                            image.dataset.thumbnailFallback =
                                                                'true';
                                                            image.src = item.thumbnail_url;
                                                        }
                                                    }}
                                                    className="h-full w-full object-cover transition-transform duration-500 group-hover:scale-105"
                                                />
                                            ) : (
                                                <div
                                                    className="flex h-full w-full items-center justify-center text-4xl text-gray-300"
                                                    aria-hidden="true"
                                                >
                                                    <Icon name="graduation-cap" />
                                                </div>
                                            )}
                                            <span className="absolute right-2 top-2 rounded bg-white/90 px-2 py-1 text-xs font-bold uppercase tracking-wider text-gray-700 shadow-sm backdrop-blur-sm">
                                                {__('Partner course', 'iarf-network')}
                                            </span>
                                        </div>
                                        <div className="flex flex-1 flex-col p-5">
                                            <div className="mb-3">
                                                <Heading
                                                    as="h4"
                                                    size="card"
                                                    weight="bold"
                                                    className="line-clamp-2 leading-tight text-gray-900 group-hover:text-primary"
                                                >
                                                    {item.title}
                                                </Heading>
                                            </div>
                                            <p className="mb-3 text-xs font-medium text-gray-500">
                                                {byline
                                                    ? sprintf(
                                                          /* translators: 1: the name of the partner provider, 2: the author names. */
                                                          __(
                                                              'Offered by %1$s · With %2$s',
                                                              'iarf-network',
                                                          ),
                                                          provider.title,
                                                          byline,
                                                      )
                                                    : sprintf(
                                                          /* translators: %s: the name of the partner provider. */
                                                          __('Offered by %s', 'iarf-network'),
                                                          provider.title,
                                                      )}
                                            </p>
                                            {item.description && (
                                                <div className="mb-4 flex-1">
                                                    <p className="m-0 text-sm text-gray-600 line-clamp-3">
                                                        {plainText(item.description)}
                                                    </p>
                                                </div>
                                            )}
                                            <span className="mt-auto block w-full rounded border border-gray-200 bg-gray-50 py-2 text-center text-sm font-bold text-gray-700 transition-colors group-hover:bg-gray-100">
                                                {__('View Course', 'iarf-network')}{' '}
                                                <Icon name="arrow-right" className="ml-1" />
                                            </span>
                                        </div>
                                    </a>
                                );
                            })}
                        </div>
                    </article>
                ))}
            </div>
        </section>
    );
}
