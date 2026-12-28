import { mergeAttributes, Node } from '@tiptap/core';
import { localTimeFallbackLabel } from './localTime';
import { __, sprintf } from '@/shared/i18n/wordpress';

const LocalTimeNode = Node.create({
    name: 'localTime',
    group: 'inline',
    inline: true,
    atom: true,
    selectable: true,

    addAttributes() {
        return {
            instant: {
                default: null,
                parseHTML: (element) => element.getAttribute('datetime'),
            },
            sourceLocal: {
                default: null,
                parseHTML: (element) => element.getAttribute('data-iarf-source-local'),
            },
            sourceTimezone: {
                default: null,
                parseHTML: (element) => element.getAttribute('data-iarf-source-timezone'),
            },
        };
    },

    parseHTML() {
        return [{ tag: 'time.iarf-local-time' }];
    },

    renderHTML({ HTMLAttributes }) {
        const content = {
            instant: String(HTMLAttributes.instant || ''),
            sourceLocal: String(HTMLAttributes.sourceLocal || ''),
            sourceTimezone: String(HTMLAttributes.sourceTimezone || ''),
        };
        return [
            'time',
            mergeAttributes({
                class: 'iarf-local-time',
                datetime: content.instant,
                'data-iarf-source-local': content.sourceLocal,
                'data-iarf-source-timezone': content.sourceTimezone,
                'data-iarf-time-version': '1',
                contenteditable: 'false',
                title: sprintf(
                    /* translators: 1: original time, 2: time zone of the original time. */
                    __(
                        'Original time: %1$s %2$s. Viewers see this in their own time zone.',
                        'iarf-network',
                    ),
                    content.sourceLocal,
                    content.sourceTimezone,
                ),
            }),
            localTimeFallbackLabel(content),
        ];
    },
});

export default LocalTimeNode;
