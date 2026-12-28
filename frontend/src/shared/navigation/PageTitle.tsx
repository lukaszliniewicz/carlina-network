import { useDocumentTitle } from './usePageTitle';

/** Writes the window's title and says it to a screen reader after a move within the app, which loads no document. */
export default function PageTitle({ path }: { path: string | null }) {
    const title = useDocumentTitle(path);
    return (
        <p className="sr-only" aria-live="polite">
            {title}
        </p>
    );
}
