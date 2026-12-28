import { interpolate } from '@/shared/i18n/interpolate';
import { __ } from '@/shared/i18n/wordpress';
import Icon from '../../../../shared/components/Icon';

/**
 * The line after the courses that asks visitors to give to the site. It links to the site's donation
 * address, and is left out when the site has none.
 */
export default function CatalogueDonationNote({ href }: { href: string }) {
    if (!href) return null;
    return (
        <div className="mt-12 flex justify-center">
            <div className="flex items-center gap-2 rounded-full border border-gray-200 bg-white px-4 py-2 text-sm text-gray-500 shadow-sm">
                <Icon name="heart" className="flex-none text-red-400" />
                <span>
                    {interpolate(
                        __(
                            'If you enjoy this content, please consider <link>donating</link> to support our work.',
                            'iarf-network',
                        ),
                        {
                            link: (
                                <a
                                    href={href}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="font-bold text-primary hover:underline"
                                />
                            ),
                        },
                    )}
                </span>
            </div>
        </div>
    );
}
