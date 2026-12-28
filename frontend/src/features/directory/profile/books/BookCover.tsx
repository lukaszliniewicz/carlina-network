import { useState } from 'react';

/** The book's own cover, or a plain one with its title when there is none. */
export default function BookCover({ title, src }: { title: string; src?: string }) {
    const [failed, setFailed] = useState('');
    if (src && src !== failed)
        return (
            <img
                className="book-cover"
                src={src}
                alt=""
                loading="lazy"
                decoding="async"
                onError={() => setFailed(src)}
            />
        );
    return (
        <span className="book-cover book-cover--drawn" aria-hidden="true">
            <span>{title}</span>
        </span>
    );
}
