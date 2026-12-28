import { useId, useState } from 'react';
import type { RecommendedBook } from '@/api';
import { Button, TextField } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';

/** For a book that no catalogue knows. */
export default function OwnBookForm({
    onAdd,
    onCancel,
}: {
    onAdd: (book: RecommendedBook) => void;
    onCancel: () => void;
}) {
    const id = useId();
    const [book, setBook] = useState({ title: '', author: '', url: '' });
    const fields = [
        ['title', __('Title', 'iarf-network')],
        ['author', __('Author', 'iarf-network')],
        ['url', __('Web address (optional)', 'iarf-network')],
    ] as const;
    return (
        <form
            className="books-editor__own"
            onSubmit={(event) => {
                event.preventDefault();
                onAdd({
                    title: book.title.trim(),
                    author: book.author.trim(),
                    url: book.url.trim(),
                    why: '',
                });
            }}
        >
            {fields.map(([name, label]) => (
                <label key={name} htmlFor={`${id}-${name}`}>
                    {label}
                    <TextField
                        id={`${id}-${name}`}
                        value={book[name]}
                        maxLength={name === 'url' ? 500 : 200}
                        inputMode={name === 'url' ? 'url' : undefined}
                        required={name === 'title'}
                        onChange={(event) => setBook({ ...book, [name]: event.target.value })}
                    />
                </label>
            ))}
            <div>
                <Button label={__('Back to search', 'iarf-network')} onClick={onCancel} />
                <Button
                    type="submit"
                    variant="primary"
                    label={__('Add book', 'iarf-network')}
                    disabled={book.title.trim() === ''}
                />
            </div>
        </form>
    );
}
