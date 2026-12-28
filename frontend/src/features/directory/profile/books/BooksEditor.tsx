import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
    saveRecommendedBooks,
    type LibraryItem,
    type MemberProfile,
    type RecommendedBook,
    type RecommendedBooks,
} from '@/api';
import PostBookSearchPanel from '@/shared/components/PostBookSearchPanel';
import { Button, IconButton, LoadFailed, TextField } from '@/shared/components/ui';
import { usePostBookRetrieval } from '@/shared/components/usePostBookRetrieval';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import FieldVisibility from '../FieldVisibility';
import HeaderDialog from '../HeaderDialog';
import BookCover from './BookCover';
import OwnBookForm from './OwnBookForm';
import {
    bookKey,
    LONGEST_NOTE,
    MOST_BOOKS,
    moveBook,
    recommendedBook,
    shownBook,
    type ShownBook,
} from './bookList';
import { libraryAnswered, useLibraryBooks } from './useLibraryBooks';

interface Props {
    member: MemberProfile;
    recommended: RecommendedBooks;
    onClose: () => void;
}

/** What a row calls its book, which may still be on its way from the Library. */
function bookName(shown: ShownBook, failed: boolean): string {
    if (shown.pending)
        return failed
            ? __('Could not load this book.', 'iarf-network')
            : __('Loading...', 'iarf-network');
    return shown.missing
        ? __('A book that is no longer in the Library', 'iarf-network')
        : shown.title;
}

function BookRow({
    book,
    items,
    answered,
    failed,
    first,
    last,
    onMove,
    onNote,
    onRemove,
}: {
    book: RecommendedBook;
    items: LibraryItem[];
    answered: boolean;
    failed: boolean;
    first: boolean;
    last: boolean;
    onMove: (by: number) => void;
    onNote: (why: string) => void;
    onRemove: () => void;
}) {
    const shown = shownBook(book, items, answered);
    const name = bookName(shown, failed);
    /* translators: %s: the title of a book. */
    const named = (text: string) => sprintf(text, name);
    return (
        <li>
            <BookCover title={shown.title} src={shown.cover} />
            <div className="books-editor__book">
                <strong>{name}</strong>
                {shown.author && <span>{shown.author}</span>}
                <TextField
                    aria-label={named(
                        /* translators: %s: the title of a book. */
                        __('Why you recommend %s', 'iarf-network'),
                    )}
                    placeholder={__('Why you recommend it (optional)', 'iarf-network')}
                    maxLength={LONGEST_NOTE}
                    value={book.why}
                    onChange={(event) => onNote(event.target.value)}
                />
            </div>
            <div className="books-editor__tools">
                <IconButton
                    icon="chevron-up"
                    variant="ghost"
                    disabled={first}
                    aria-label={named(
                        /* translators: %s: the title of a book. */
                        __('Move %s up', 'iarf-network'),
                    )}
                    onClick={() => onMove(-1)}
                />
                <IconButton
                    icon="chevron-down"
                    variant="ghost"
                    disabled={last}
                    aria-label={named(
                        /* translators: %s: the title of a book. */
                        __('Move %s down', 'iarf-network'),
                    )}
                    onClick={() => onMove(1)}
                />
                <IconButton
                    icon="times"
                    variant="ghost"
                    aria-label={named(
                        /* translators: %s: the title of a book. */
                        __('Remove %s', 'iarf-network'),
                    )}
                    onClick={onRemove}
                />
            </div>
        </li>
    );
}

export default function BooksEditor({ member, recommended, onClose }: Props) {
    const queryClient = useQueryClient();
    const { visibility } = recommended;
    const [books, setBooks] = useState(recommended.items);
    const [level, setLevel] = useState(visibility?.level ?? 'loggedin');
    const [byHand, setByHand] = useState(false);
    const library = useLibraryBooks(books);
    const answered = libraryAnswered(library);
    const add = (book: RecommendedBook) => {
        setByHand(false);
        setBooks((current) =>
            current.some((other) => bookKey(other) === bookKey(book))
                ? current
                : [...current, book],
        );
    };
    const retrieval = usePostBookRetrieval({
        active: true,
        type: 'book',
        draftIdentity: member.id,
        restorationIdentity: null,
        fetchDetails: false,
        onSelected: (book) => add(recommendedBook(book)),
    });
    const save = useMutation({
        // The editor shows the save failure itself.
        meta: { showsOwnError: true },
        mutationFn: () => saveRecommendedBooks(member.id, books, level),
        onSuccess: (saved) => {
            queryClient.setQueryData<MemberProfile>(
                ['member', member.slug],
                (current) => current && { ...current, recommended_books: saved },
            );
            onClose();
        },
    });

    return (
        <HeaderDialog
            title={__('Recommended books', 'iarf-network')}
            closeLabel={__('Close', 'iarf-network')}
            onClose={onClose}
            error={
                save.isError
                    ? getApiErrorMessage(
                          save.error,
                          __('Your books could not be saved.', 'iarf-network'),
                      )
                    : null
            }
            actions={
                <>
                    <Button label={__('Cancel', 'iarf-network')} onClick={onClose} />
                    <Button
                        variant="primary"
                        label={
                            save.isPending
                                ? __('Saving...', 'iarf-network')
                                : __('Save books', 'iarf-network')
                        }
                        disabled={save.isPending}
                        onClick={() => save.mutate()}
                    />
                </>
            }
        >
            {visibility && (
                <div className="books-editor__level">
                    {__('Who can see this list', 'iarf-network')}
                    <FieldVisibility
                        fieldName={__('Recommended books', 'iarf-network')}
                        visibility={visibility}
                        level={level}
                        onChange={setLevel}
                        isOwnProfile
                    />
                </div>
            )}
            {library.isLoadingError && <LoadFailed query={library} />}
            {books.length > 0 && (
                <ol className="books-editor__list">
                    {books.map((book, index) => (
                        <BookRow
                            key={bookKey(book)}
                            book={book}
                            items={library.data ?? []}
                            answered={answered}
                            failed={library.isLoadingError}
                            first={index === 0}
                            last={index === books.length - 1}
                            onMove={(by) => setBooks(moveBook(books, index, index + by))}
                            onNote={(why) =>
                                setBooks(
                                    books.map((other, at) =>
                                        at === index ? { ...other, why } : other,
                                    ),
                                )
                            }
                            onRemove={() => setBooks(books.filter((_, at) => at !== index))}
                        />
                    ))}
                </ol>
            )}
            {books.length >= MOST_BOOKS ? (
                <p>{__('Six books is the most you can recommend.', 'iarf-network')}</p>
            ) : byHand ? (
                <OwnBookForm onAdd={add} onCancel={() => setByHand(false)} />
            ) : (
                <PostBookSearchPanel retrieval={retrieval} onManualEntry={() => setByHand(true)} />
            )}
        </HeaderDialog>
    );
}
