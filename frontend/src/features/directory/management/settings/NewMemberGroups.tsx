import { useId, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    NEW_MEMBER_GROUPS_KEY,
    readNewMemberGroups,
    saveNewMemberGroups,
    type NewMemberGroupsState,
    type SelectableGroup,
} from '@/api/registrationSettings';
import { Button, IconButton, SelectField } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

const MOST = 20;

function groupLabel({ name, status }: SelectableGroup): string {
    if (status === 'private')
        /* translators: %s: name of a group. */
        return sprintf(__('%s (private)', 'iarf-network'), name);
    if (status === 'hidden')
        /* translators: %s: name of a group. */
        return sprintf(__('%s (hidden)', 'iarf-network'), name);
    return name;
}

function ChosenGroups({ state }: { state: NewMemberGroupsState }) {
    const queryClient = useQueryClient();
    const fieldId = useId();
    /** What is on the screen and not saved yet; null shows what the site has. */
    const [draft, setDraft] = useState<number[] | null>(null);
    const [picked, setPicked] = useState('');
    const chosen = draft ?? state.chosen;
    const save = useMutation({
        // The panel shows the failure itself.
        meta: { showsOwnError: true },
        mutationFn: () => saveNewMemberGroups(chosen),
        onSuccess: (result) => {
            queryClient.setQueryData(NEW_MEMBER_GROUPS_KEY, result);
            setDraft(null);
        },
    });
    const change = (next: number[]) => {
        save.reset();
        setDraft(next);
    };
    const groups = chosen
        .map((id) => state.groups.find((group) => group.id === id))
        .filter((group): group is SelectableGroup => group !== undefined);
    const others = state.groups.filter((group) => !chosen.includes(group.id));

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                save.mutate();
            }}
        >
            <fieldset disabled={save.isPending} className="space-y-5">
                {groups.length === 0 ? (
                    <p className="text-sm text-gray-600">
                        {__('None chosen: new members start without a group.', 'iarf-network')}
                    </p>
                ) : (
                    <ul className="m-0 list-none divide-y divide-gray-200 border-y border-gray-200 p-0">
                        {groups.map((group) => (
                            <li
                                key={group.id}
                                className="flex items-center justify-between gap-3 py-1 text-sm"
                            >
                                <span className="min-w-0 break-words">{groupLabel(group)}</span>
                                <IconButton
                                    icon="times"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => change(chosen.filter((id) => id !== group.id))}
                                    aria-label={sprintf(
                                        /* translators: %s: name of a group. */
                                        __('Take %s off the list', 'iarf-network'),
                                        group.name,
                                    )}
                                />
                            </li>
                        ))}
                    </ul>
                )}
                {chosen.length >= MOST ? (
                    <p className="text-sm text-gray-600">
                        {sprintf(
                            /* translators: %d: the largest number of groups. */
                            __('The list is full: %d groups at most.', 'iarf-network'),
                            MOST,
                        )}
                    </p>
                ) : (
                    others.length > 0 && (
                        <div>
                            <label htmlFor={fieldId} className="mb-2 block text-sm font-medium">
                                {__('Add a group', 'iarf-network')}
                            </label>
                            <div className="flex items-center gap-2">
                                <div className="min-w-0 flex-1">
                                    <SelectField
                                        id={fieldId}
                                        value={picked}
                                        onChange={(event) => setPicked(event.target.value)}
                                    >
                                        <option value="">
                                            {__('Choose a group', 'iarf-network')}
                                        </option>
                                        {others.map((group) => (
                                            <option key={group.id} value={group.id}>
                                                {groupLabel(group)}
                                            </option>
                                        ))}
                                    </SelectField>
                                </div>
                                <Button
                                    label={__('Add', 'iarf-network')}
                                    disabled={picked === ''}
                                    onClick={() => {
                                        change([...chosen, Number(picked)]);
                                        setPicked('');
                                    }}
                                />
                            </div>
                        </div>
                    )
                )}
                <Button type="submit" variant="primary">
                    {save.isPending
                        ? __('Saving…', 'iarf-network')
                        : __('Save these groups', 'iarf-network')}
                </Button>
            </fieldset>
            {save.isError && (
                <p role="alert" className="mt-4 text-sm text-red-700">
                    {getApiErrorMessage(
                        save.error,
                        __('The groups could not be saved.', 'iarf-network'),
                    )}
                </p>
            )}
            {save.isSuccess && (
                <p role="status" className="mt-4 text-sm text-green-800">
                    {__('Groups saved.', 'iarf-network')}
                </p>
            )}
        </form>
    );
}

/** The groups a person is in from the moment the account is approved. */
export default function NewMemberGroups() {
    const { data, error, isError, isPending } = useQuery({
        queryKey: NEW_MEMBER_GROUPS_KEY,
        queryFn: ({ signal }) => readNewMemberGroups(signal),
        retry: false,
        staleTime: Infinity,
        refetchOnWindowFocus: false,
    });
    return (
        <section className="space-y-5 rounded-xl border border-gray-200 bg-white p-5 sm:p-7">
            <h2 className="text-xl font-semibold">
                {__('Groups new members join', 'iarf-network')}
            </h2>
            <p className="text-sm text-gray-600">
                {__(
                    'People are put in these groups when their account is approved, and can leave them at any time. People who already have an account are not added.',
                    'iarf-network',
                )}
            </p>
            {isPending && <p role="status">{__('Loading groups…', 'iarf-network')}</p>}
            {isError && (
                <p role="alert" className="text-sm text-red-700">
                    {getApiErrorMessage(
                        error,
                        __('The groups could not be loaded.', 'iarf-network'),
                    )}
                </p>
            )}
            {data && <ChosenGroups state={data} />}
        </section>
    );
}
