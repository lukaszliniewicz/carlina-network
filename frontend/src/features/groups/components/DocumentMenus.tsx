import Icon, { type IconName } from '@/shared/components/Icon';
import useMenuButton from '@/shared/components/ui/useMenuButton';
import { promptDialog } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';

export type DocumentSort = 'name' | 'modified';

const LIST = 'absolute right-0 top-full z-50 mt-1 rounded-lg border border-gray-200 bg-white py-1';

export function DocumentSortMenu({
    sortBy,
    onSort,
}: {
    sortBy: DocumentSort;
    onSort: (sort: DocumentSort) => void;
}) {
    const menu = useMenuButton();
    const label = __('Sort by', 'iarf-network');
    const choices: Array<[DocumentSort, string]> = [
        ['name', __('Name', 'iarf-network')],
        ['modified', __('Date Modified', 'iarf-network')],
    ];
    return (
        <div className="relative">
            <button
                {...menu.button}
                aria-label={label}
                title={label}
                className="text-xs bg-white border border-gray-300 rounded hover:bg-gray-50 text-gray-500 w-8 h-8 flex items-center justify-center transition-colors"
            >
                <Icon name="sort" />
            </button>
            {menu.isOpen && (
                <div {...menu.list} aria-label={label} className={`${LIST} w-40 shadow-lg`}>
                    {choices.map(([value, text]) => (
                        <button
                            key={value}
                            type="button"
                            role="menuitemradio"
                            aria-checked={sortBy === value}
                            onClick={menu.choose(() => onSort(value))}
                            className={`block w-full px-3 py-2 text-left text-sm hover:bg-gray-50 ${sortBy === value ? 'font-bold text-primary' : 'text-gray-700'}`}
                        >
                            {text}
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

export function DocumentCreateMenu({
    onCreateFolder,
    onCreateFile,
}: {
    onCreateFolder: (name: string) => void;
    onCreateFile: (file: { name: string; type: 'doc' | 'sheet' }) => void;
}) {
    const menu = useMenuButton();
    const label = __('Create New', 'iarf-network');
    const ask = async (
        question: { title: string; message: string; inputLabel: string },
        create: (name: string) => void,
    ) => {
        const name = await promptDialog({ ...question, required: true });
        if (name) create(name);
    };
    const item = (icon: IconName, tone: string, text: string, action: () => void) => (
        <button
            type="button"
            role="menuitem"
            onClick={menu.choose(action)}
            className="w-full text-left px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 flex items-center gap-2"
        >
            <Icon name={icon} className={tone} /> {text}
        </button>
    );
    return (
        <div className="relative">
            <button
                {...menu.button}
                className="text-xs bg-white border border-gray-300 px-3 h-8 rounded hover:bg-gray-50 flex items-center gap-2 transition-colors"
            >
                <Icon name="plus" /> <span className="sr-only sm:not-sr-only">{label}</span>{' '}
                <Icon name="chevron-down" className="text-[10px]" />
            </button>
            {menu.isOpen && (
                <div {...menu.list} aria-label={label} className={`${LIST} w-48 shadow-xl`}>
                    {item('folder', 'text-gray-500', __('Folder', 'iarf-network'), () =>
                        ask(
                            {
                                title: __('Create folder', 'iarf-network'),
                                message: __('Choose a name for the folder.', 'iarf-network'),
                                inputLabel: __('Folder name', 'iarf-network'),
                            },
                            onCreateFolder,
                        ),
                    )}
                    {item('file-word', 'text-blue-500', __('Google Doc', 'iarf-network'), () =>
                        ask(
                            {
                                title: __('Create Google Doc', 'iarf-network'),
                                message: __('Choose a name for the document.', 'iarf-network'),
                                inputLabel: __('Document name', 'iarf-network'),
                            },
                            (name) => onCreateFile({ name, type: 'doc' }),
                        ),
                    )}
                    {item('file-excel', 'text-green-500', __('Google Sheet', 'iarf-network'), () =>
                        ask(
                            {
                                title: __('Create Google Sheet', 'iarf-network'),
                                message: __('Choose a name for the spreadsheet.', 'iarf-network'),
                                inputLabel: __('Spreadsheet name', 'iarf-network'),
                            },
                            (name) => onCreateFile({ name, type: 'sheet' }),
                        ),
                    )}
                </div>
            )}
        </div>
    );
}
