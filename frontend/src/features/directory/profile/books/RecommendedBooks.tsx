import { lazy, Suspense, useState } from 'react';
import type { MemberProfile, RecommendedBooks as Recommended } from '@/api';
import { Button, LoadFailed } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import BookCover from './BookCover';
import { shownBook } from './bookList';
import { libraryAnswered, useLibraryBooks } from './useLibraryBooks';
import './books.css';

const BooksEditor = lazy(() => loadChunkWithRecovery(() => import('./BooksEditor')));

interface Props {
    member: MemberProfile;
    recommended: Recommended;
    isOwnProfile: boolean;
}

export default function RecommendedBooks({ member, recommended, isOwnProfile }: Props) {
    const [editing, setEditing] = useState(false);
    const library = useLibraryBooks(recommended.items);
    const shown = recommended.items.map((book) =>
        shownBook(book, library.data ?? [], libraryAnswered(library)),
    );
    const books = shown.filter((book) => !book.missing && !book.pending);
    const waiting = !library.isLoadingError && shown.some((book) => book.pending);
    if (!isOwnProfile && books.length === 0 && !waiting && !library.isLoadingError) return null;

    return (
        <section className="profile-books">
            <h2>{__('Recommended books', 'iarf-network')}</h2>
            {books.length > 0 && (
                <ul>
                    {books.map((book) => (
                        <li key={book.key}>
                            <BookCover title={book.title} src={book.cover} />
                            <div>
                                {book.href ? (
                                    <a
                                        href={book.href}
                                        target="_blank"
                                        rel="nofollow ugc noopener"
                                        className="profile-books__title"
                                    >
                                        {book.title}
                                    </a>
                                ) : (
                                    <span className="profile-books__title">{book.title}</span>
                                )}
                                {book.author && (
                                    <p className="profile-books__author">{book.author}</p>
                                )}
                                {book.why && <p>{book.why}</p>}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {waiting && <p>{__('Loading...', 'iarf-network')}</p>}
            {library.isLoadingError && <LoadFailed query={library} />}
            {books.length === 0 && !waiting && !library.isLoadingError && (
                <p>{__('Share up to six books that mean something to you.', 'iarf-network')}</p>
            )}
            {isOwnProfile && (
                <Button
                    icon={recommended.items.length > 0 ? 'pen' : 'plus'}
                    label={
                        recommended.items.length > 0
                            ? __('Edit books', 'iarf-network')
                            : __('Add books', 'iarf-network')
                    }
                    onClick={() => setEditing(true)}
                />
            )}
            {editing && (
                <Suspense fallback={null}>
                    <BooksEditor
                        member={member}
                        recommended={recommended}
                        onClose={() => setEditing(false)}
                    />
                </Suspense>
            )}
        </section>
    );
}
