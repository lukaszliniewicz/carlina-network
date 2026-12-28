import { useEffect, useRef, useState, type CSSProperties, type FocusEvent } from 'react';
import { Link } from 'react-router';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import {
    isMeetingLive,
    isPageMeeting,
    pageMeetings,
    slotName,
    type NextCourseMeeting,
    type PageRow,
} from '../../utils/liveMeetings';
import { coveredTop } from '../../utils/coveredTop';
import { CourseNextSessionLine, type TitleLanguage } from './CourseNextMeeting';
import './courseBanner.css';

interface Placement {
    top: number;
    left: number;
    width: number;
}

/** The row's height (courseBanner.css): 3.5rem, 3rem below 768 px. */
function rowHeight(): number {
    const rem = parseFloat(window.getComputedStyle(document.documentElement).fontSize) || 16;
    return Math.round(rem * (window.matchMedia('(max-width: 767px)').matches ? 3 : 3.5));
}

/**
 * While a course page is open, the height the site's header and this row cover at the top,
 * as `--course-covered-top` on the root, which is also its `scroll-padding-top`: a section
 * scrolled to, or a control reached with the keyboard, lands below them.
 */
function publishCovered(px: number | null) {
    const root = document.documentElement.style;
    if (px === null) {
        root.removeProperty('--course-covered-top');
        root.removeProperty('scroll-padding-top');
        return;
    }
    root.setProperty('--course-covered-top', `${px}px`);
    root.setProperty('scroll-padding-top', 'var(--course-covered-top)');
}

/**
 * One row that takes the course banner's place once the banner has scrolled away (lessons plan
 * 6.2): back, the title (the session's on a unit's page, the course's elsewhere), and the
 * next-session line in its quiet form: a meeting live now first, then the page's own, then the
 * course's next. It sits under the site's own header and over the course page's column only,
 * never over the app's sidebar, and stays while it holds the focus. Not shown on a text's
 * reading page, which has its own bar.
 */
export default function CourseStickyRow({
    course,
    page,
    lang,
    titleLang,
    backHref,
    backLabel,
    next,
    now,
    timeZone,
    canViewContent,
}: {
    course: Course;
    /** The unit open on the Course Content tab, or null on any other view. */
    page: PageRow | null;
    /** The `lang` of the course's own text. */
    lang?: string;
    /** The `lang` of a session's or a time slot's own title. */
    titleLang: TitleLanguage;
    backHref: string;
    backLabel: string;
    /** The course's next meeting. */
    next: NextCourseMeeting | null;
    now: number;
    timeZone: string;
    canViewContent: boolean;
}) {
    const markerRef = useRef<HTMLSpanElement>(null);
    const rowRef = useRef<HTMLDivElement>(null);
    const remeasureRef = useRef<() => void>(() => undefined);
    const [placement, setPlacement] = useState<Placement | null>(null);

    useEffect(() => {
        const found = markerRef.current?.parentElement;
        if (!found) return;
        const shell: HTMLElement = found;
        let frame = 0;
        let covered: number | null = null;
        let hero: Element | null = null;
        function schedule() {
            if (!frame) frame = window.requestAnimationFrame(measure);
        }
        const resized = new ResizeObserver(schedule);
        function measure() {
            frame = 0;
            // The banner can be replaced, and grows back into view (a font, a notice).
            const currentHero = shell.querySelector('.course-hero');
            if (currentHero !== hero) {
                if (hero) resized.unobserve(hero);
                if (currentHero) resized.observe(currentHero);
                hero = currentHero;
            }
            const heroBottom = currentHero?.getBoundingClientRect().bottom;
            const top = coveredTop();
            const box = shell.getBoundingClientRect();
            const gone = heroBottom !== undefined && heroBottom <= top && box.bottom > top;
            const placed = gone ? { top, left: box.left, width: box.width } : null;
            // Never take the row away from under the focus.
            const focused = rowRef.current?.contains(document.activeElement) ?? false;
            setPlacement((current) =>
                (!placed && focused) ||
                current === placed ||
                (current &&
                    placed &&
                    current.top === placed.top &&
                    current.left === placed.left &&
                    current.width === placed.width)
                    ? current
                    : placed,
            );
            const nextCovered = top + rowHeight();
            if (nextCovered !== covered) {
                covered = nextCovered;
                publishCovered(covered);
            }
        }
        remeasureRef.current = schedule;
        resized.observe(shell);
        const header = document.querySelector('#masthead');
        if (header) resized.observe(header);
        window.addEventListener('scroll', schedule, { passive: true });
        window.addEventListener('resize', schedule);
        schedule();
        return () => {
            window.cancelAnimationFrame(frame);
            resized.disconnect();
            window.removeEventListener('scroll', schedule);
            window.removeEventListener('resize', schedule);
            remeasureRef.current = () => undefined;
            publishCovered(null);
        };
    }, []);

    // When the focus leaves the row, it may go.
    const onBlur = (event: FocusEvent<HTMLDivElement>) => {
        if (!event.currentTarget.contains(event.relatedTarget)) remeasureRef.current();
    };

    const pageOwn = page ? pageMeetings(course, page, now).own : null;
    const own = placement ? pageOwn : null;
    const live = next && isMeetingLive(next.meeting, now) ? next : null;
    const shown = live ?? own ?? next;
    const unit = page ? (page.parent ?? page) : null;
    // A meeting live now that is not this page's: the row names it, its time slot when it is
    // another slot of this page's session, so "Live now" is not read as this page's.
    const liveElsewhere =
        live && unit && !isPageMeeting(live.meeting, pageOwn) ? live.meeting : null;
    const liveName = liveElsewhere
        ? liveElsewhere.slot && String(liveElsewhere.unit.id) === String(unit?.id)
            ? { title: slotName(liveElsewhere), row: liveElsewhere.slot }
            : { title: liveElsewhere.unit.title, row: liveElsewhere.unit }
        : undefined;
    const style = placement
        ? ({
              top: `${placement.top}px`,
              left: `${placement.left}px`,
              width: `${placement.width}px`,
          } satisfies CSSProperties)
        : undefined;

    return (
        <>
            <span ref={markerRef} hidden />
            {placement && (
                <div ref={rowRef} className="course-sticky-row" style={style} onBlur={onBlur}>
                    <div className="course-sticky-row-inner">
                        <Link to={backHref} aria-label={backLabel} className="course-sticky-back">
                            <Icon name="arrow-left" />
                        </Link>
                        <p className="course-sticky-title" lang={unit ? titleLang(unit) : lang}>
                            {unit ? unit.title : course.title}
                        </p>
                        <CourseNextSessionLine
                            next={shown}
                            now={now}
                            timeZone={timeZone}
                            canViewContent={canViewContent}
                            variant="bar"
                            own={shown !== null && shown === own}
                            liveName={liveName}
                            titleLang={titleLang}
                        />
                    </div>
                </div>
            )}
        </>
    );
}
