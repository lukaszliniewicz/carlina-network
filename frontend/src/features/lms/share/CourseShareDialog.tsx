import '../components/courseDialogs.css';
import './courseShare.css';
import { useEffect, useId, useRef, useState } from 'react';
import { useLocation } from 'react-router';
import type { Course, CourseSyllabusItem } from '@/types';
import Icon from '@/shared/components/Icon';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Heading from '@/shared/components/ui/Heading';
import useDocumentScrollLock from '@/shared/hooks/useDocumentScrollLock';
import { withRoutePrefix } from '@/shared/navigation/routePrefix';
import { __ } from '@/shared/i18n/wordpress';
import { coursePath, courseSessionPath } from '../utils/permalinks';
import CopyAddress from './CopyAddress';
import ShareLinkManager from './ShareLinkManager';
import { wholeItemWords } from './itemWords';
import { NETWORK_MARKS } from './networkMarks';
import { shareTargets, type ShareNetwork } from './shareLinks';

export type SharedPage = CourseSyllabusItem & { parent?: CourseSyllabusItem };

const networkName = (network: ShareNetwork): string =>
    ({
        whatsapp: 'WhatsApp',
        facebook: 'Facebook',
        linkedin: 'LinkedIn',
        x: 'X',
        bluesky: 'Bluesky',
        email: __('Email', 'iarf-network'),
    })[network];

/**
 * Share a session or the whole item: its address, the networks' own share pages and, for those
 * who may, links that open the content without signing in.
 */
export default function CourseShareDialog({
    course,
    page,
    onClose,
}: {
    course: Course;
    /** The session the reader is on, if any. */
    page: SharedPage | null;
    onClose: () => void;
}) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const addressRef = useRef<HTMLInputElement>(null);
    const titleId = useId();
    const addressId = useId();
    const { search } = useLocation();
    const [wholeChosen, setWholeChosen] = useState(false);
    const [copyRefused, setCopyRefused] = useState(false);
    useDocumentScrollLock();

    useEffect(() => {
        const dialog = dialogRef.current;
        const returnFocus =
            document.activeElement instanceof HTMLElement ? document.activeElement : null;
        dialog?.showModal();
        return () => {
            if (dialog?.open) dialog.close();
            if (returnFocus?.isConnected) returnFocus.focus({ preventScroll: true });
        };
    }, []);

    /** The page's address in the language being read, without anything else from the bar. */
    const addressOf = (unit: CourseSyllabusItem | null, tab = 'about'): string => {
        const path = withRoutePrefix(
            unit ? courseSessionPath(course, unit) : coursePath(course, tab),
            course,
        );
        const address = new URL(path, window.location.origin);
        const language = new URLSearchParams(search).get('lang');
        if (language && !address.searchParams.has('lang') && path.startsWith(coursePath(course)))
            address.searchParams.set('lang', language);
        return address.toString();
    };

    const shared = page && !wholeChosen ? page : null;
    const title = shared ? `${shared.title} – ${course.title}` : course.title;
    const address = addressOf(shared);
    const canUseDevice = typeof navigator.share === 'function';
    const rights = course.capabilities?.share_links;

    return (
        <ScopedPortal>
            <dialog
                ref={dialogRef}
                aria-labelledby={titleId}
                onCancel={(event) => {
                    event.preventDefault();
                    onClose();
                }}
                className="course-dialog course-share-dialog fixed inset-0 m-auto max-h-[calc(100dvh-24px)] w-[calc(100vw-24px)] max-w-xl overflow-y-auto rounded-2xl border p-0 shadow-2xl backdrop:bg-slate-950/60"
            >
                <header className="flex items-center justify-between gap-4 border-b px-5 py-3">
                    <Heading as="h2" size="section" weight="bold" id={titleId} className="m-0">
                        {__('Share', 'iarf-network')}
                    </Heading>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label={__('Close', 'iarf-network')}
                        className="course-dialog-close h-11 w-11 flex-none rounded-lg"
                    >
                        <Icon name="xmark" />
                    </button>
                </header>

                <div className="course-share-body">
                    {page ? (
                        <fieldset className="course-share-scope">
                            <legend className="sr-only">
                                {__('What to share', 'iarf-network')}
                            </legend>
                            {[false, true].map((whole) => (
                                <label
                                    key={String(whole)}
                                    className={`course-dialog-choice${whole === wholeChosen ? ' is-selected' : ''}`}
                                >
                                    <input
                                        type="radio"
                                        name={`${titleId}-scope`}
                                        className="course-dialog-radio"
                                        checked={whole === wholeChosen}
                                        onChange={() => {
                                            setWholeChosen(whole);
                                            setCopyRefused(false);
                                        }}
                                    />
                                    <span>
                                        <strong>
                                            {whole
                                                ? wholeItemWords(course.type)
                                                : __('This session', 'iarf-network')}
                                        </strong>
                                        <span>{whole ? course.title : page.title}</span>
                                    </span>
                                </label>
                            ))}
                        </fieldset>
                    ) : (
                        <p className="course-share-title">{course.title}</p>
                    )}

                    <div className="course-share-address">
                        <label htmlFor={addressId} className="sr-only">
                            {__('Address of this page', 'iarf-network')}
                        </label>
                        <input
                            ref={addressRef}
                            id={addressId}
                            type="text"
                            readOnly
                            value={address}
                            onFocus={(event) => event.currentTarget.select()}
                        />
                        <CopyAddress
                            key={address}
                            address={address}
                            label={__('Copy link', 'iarf-network')}
                            className="course-dialog-primary"
                            onRefused={() => {
                                setCopyRefused(true);
                                addressRef.current?.focus();
                            }}
                        />
                    </div>
                    {copyRefused && (
                        <p role="alert" className="course-share-help">
                            {__(
                                'Your browser did not allow copying. The address is selected above: copy it from there.',
                                'iarf-network',
                            )}
                        </p>
                    )}

                    <ul className="course-share-networks" role="list">
                        {shareTargets(address, title).map(({ id, href }) => (
                            <li key={id}>
                                <a
                                    href={href}
                                    {...(id === 'email'
                                        ? {}
                                        : { target: '_blank', rel: 'noopener noreferrer' })}
                                >
                                    {id === 'email' ? (
                                        <Icon name="envelope" />
                                    ) : (
                                        <svg
                                            viewBox="0 0 24 24"
                                            fill="currentColor"
                                            aria-hidden="true"
                                        >
                                            <path d={NETWORK_MARKS[id]} />
                                        </svg>
                                    )}
                                    {networkName(id)}
                                </a>
                            </li>
                        ))}
                        {canUseDevice && (
                            <li>
                                <button
                                    type="button"
                                    onClick={() => {
                                        // Closing the device's own sheet rejects: nothing to say.
                                        navigator
                                            .share({ title, url: address })
                                            .catch(() => undefined);
                                    }}
                                >
                                    <Icon name="ellipsis" />
                                    {__('More', 'iarf-network')}
                                </button>
                            </li>
                        )}
                    </ul>

                    {rights && (rights.whole || rights.units.length > 0) && (
                        <ShareLinkManager
                            course={course}
                            rights={rights}
                            unit={page ? (page.parent ?? page) : null}
                            addressOf={(unit) => addressOf(unit, 'content')}
                        />
                    )}
                </div>
            </dialog>
        </ScopedPortal>
    );
}
