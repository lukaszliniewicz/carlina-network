import type { HTMLAttributes, ReactNode } from 'react';
import { createElement } from 'react';
import { joinClasses } from './classNames';

type HeadingLevel = 1 | 2 | 3 | 4 | 5 | 6;
type HeadingSize =
    'page' | 'catalogue' | 'section' | 'subsection' | 'card' | 'body' | 'widget' | 'caption';
type HeadingWeight = 'default' | 'bold' | 'light';

interface HeadingProps extends HTMLAttributes<HTMLHeadingElement> {
    as?: `h${HeadingLevel}`;
    size?: HeadingSize;
    weight?: HeadingWeight;
    children: ReactNode;
}

export default function Heading({
    as = 'h2',
    size = 'section',
    weight = 'default',
    className,
    children,
    ...props
}: HeadingProps) {
    return createElement(
        as,
        {
            className: joinClasses(
                'iarf-ui-heading',
                `iarf-ui-heading--${size}`,
                weight !== 'default' && `iarf-ui-heading--weight-${weight}`,
                className,
            ),
            ...props,
        },
        children,
    );
}
