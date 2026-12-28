import Button from '@/shared/components/ui/Button';
import { __ } from '@/shared/i18n/wordpress';

/** Says why a section of the catalogue has nothing running, and what the reader can do about it. */
export default function CatalogueEmpty({
    scope,
    isArchive,
    hasPast,
    isFiltered,
    onClear,
    onBrowse,
}: {
    scope: string;
    /** The archive filter is on. */
    isArchive: boolean;
    /** Finished courses are listed further down. */
    hasPast: boolean;
    /** A search or a filter other than the archive's is on. */
    isFiltered: boolean;
    onClear: () => void;
    onBrowse: () => void;
}) {
    const reason = () => {
        if (isFiltered) return __('No courses match these filters.', 'iarf-network');
        if (isArchive) return __('There is nothing in the archive yet.', 'iarf-network');
        if (scope === 'mine')
            return hasPast
                ? __('None of your courses is running at the moment.', 'iarf-network')
                : __('You have not joined any courses yet.', 'iarf-network');
        if (scope === 'instructor' && !hasPast)
            return __('You do not lead any courses yet.', 'iarf-network');
        return __('No courses are running at the moment.', 'iarf-network');
    };
    return (
        <div className="rounded-xl border-2 border-dashed border-gray-200 bg-gray-50 px-4 py-16 text-center text-gray-600">
            <p>{reason()}</p>
            {(isFiltered || isArchive) && (
                <Button variant="outline" className="mt-4" onClick={onClear}>
                    {__('Clear filters', 'iarf-network')}
                </Button>
            )}
            {scope === 'mine' && !isFiltered && !isArchive && (
                <Button variant="outline" className="mt-4" onClick={onBrowse}>
                    {__('Browse the catalogue', 'iarf-network')}
                </Button>
            )}
        </div>
    );
}
