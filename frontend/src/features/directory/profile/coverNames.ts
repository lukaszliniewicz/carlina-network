import { __ } from '@/shared/i18n/wordpress';
import type { CoverPicture, MemberProfile } from '@/api';

export const COVER_NAMES = [
    'currents',
    'tide',
    'orbits',
    'contours',
    'folds',
    'reeds',
    'mosaic',
    'horizon',
] as const;
export type CoverName = (typeof COVER_NAMES)[number];

export const isCoverName = (name: unknown): name is CoverName =>
    (COVER_NAMES as readonly unknown[]).includes(name);

/** Somebody who has not chosen a cover always gets the same one. */
export const defaultCover = (memberId: number): CoverName =>
    COVER_NAMES[Math.abs(Math.trunc(memberId) || 0) % COVER_NAMES.length];

export const coverOf = ({ id, cover }: MemberProfile): CoverName =>
    cover && 'art' in cover && isCoverName(cover.art) ? cover.art : defaultCover(id);

export const pictureOf = ({ cover }: MemberProfile): CoverPicture | null =>
    cover && 'picture' in cover ? cover.picture : null;

export function coverLabel(name: CoverName): string {
    switch (name) {
        case 'currents':
            return __('Currents', 'iarf-network');
        case 'tide':
            return __('Tide', 'iarf-network');
        case 'orbits':
            return __('Orbits', 'iarf-network');
        case 'contours':
            return __('Contours', 'iarf-network');
        case 'folds':
            return __('Folds', 'iarf-network');
        case 'reeds':
            return __('Reeds', 'iarf-network');
        case 'mosaic':
            return __('Mosaic', 'iarf-network');
        case 'horizon':
            return __('Horizon', 'iarf-network');
    }
}
