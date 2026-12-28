/** How many things wait behind a tab: a number to the eye, a sentence to a screen reader. */
export default function TabCount({ count, label }: { count: number; label: string }) {
    return (
        <>
            <span className="profile-tabs__count" aria-hidden="true">
                {count}
            </span>
            <span className="sr-only">{label}</span>
        </>
    );
}
