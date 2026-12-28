import { Link } from 'react-router';
import type { MouseEvent } from 'react';
import Avatar from '@/shared/components/Avatar';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';
import type { DirectoryMember, DirectoryView } from '@/shared/members/directoryModels';

export type DetailWording = Record<string, (stored: string) => string>;

interface Props {
    members: DirectoryMember[];
    view: DirectoryView;
    root: string;
    viewerId: number;
    administrator: boolean;
    preview?: boolean;
    /** For details stored in English: how to say one answer in the reader's language. */
    wording?: DetailWording;
}

function MemberLabels({ member }: { member: DirectoryMember }) {
    return (
        <div className="mb-2 flex flex-wrap justify-center gap-1">
            {member.member_types_display.map((label) => (
                <span
                    key={label}
                    className="rounded-full bg-blue-100 px-2 py-0.5 text-[11px] font-bold uppercase text-blue-700"
                >
                    {label}
                </span>
            ))}
            {member.directory_badges.map((badge) => (
                <span
                    key={badge.id}
                    className="flex items-center gap-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600"
                >
                    <Icon name={badge.icon} />
                    {badge.label}
                </span>
            ))}
        </div>
    );
}

function MemberDetails({ member, wording }: { member: DirectoryMember; wording: DetailWording }) {
    return (
        <div className="mb-4 flex w-full flex-col gap-1.5">
            {member.directory_details.map((detail) => (
                <span
                    key={detail.field_key}
                    className="flex items-start gap-2 text-xs font-medium leading-snug text-gray-500"
                    title={detail.label}
                >
                    <Icon
                        name={detail.icon}
                        className="mt-0.5 w-4 flex-shrink-0 text-center text-primary/80"
                    />
                    <span className="break-words">
                        <span className="sr-only">{detail.label}: </span>
                        {wording[detail.field_key]
                            ? detail.value
                                  .split(', ')
                                  .map((part) => wording[detail.field_key](part))
                                  .join(', ')
                            : detail.value}
                    </span>
                </span>
            ))}
        </div>
    );
}

export default function DirectoryMemberCards({
    members,
    view,
    root,
    viewerId,
    administrator,
    preview = false,
    wording = {},
}: Props) {
    const previewLink = preview
        ? {
              onClick: (event: MouseEvent<HTMLAnchorElement>) => event.preventDefault(),
              'aria-disabled': true as const,
              tabIndex: -1,
          }
        : {};
    return (
        <div
            className={
                view === 'grid'
                    ? 'grid grid-cols-1 items-stretch gap-6 md:grid-cols-3 lg:grid-cols-4'
                    : 'divide-y divide-gray-100 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm'
            }
        >
            {members.map((member) => {
                const profile = `${root}/members/${encodeURIComponent(member.slug)}`;
                const isMe = member.id === viewerId;
                return (
                    <article
                        key={member.id}
                        className={
                            view === 'grid'
                                ? 'member-directory-card group/card relative flex h-full flex-col overflow-hidden rounded-base border border-border bg-white transition-all duration-300 hover:shadow-xl'
                                : 'group/card relative flex flex-col gap-3 p-4 transition-colors hover:bg-gray-50 sm:flex-row sm:items-center sm:gap-5'
                        }
                    >
                        {administrator && !isMe && (
                            <Link
                                to={`${root}/admin/users?account=${member.id}`}
                                aria-label={sprintf(
                                    /* translators: %s: a member's name. The link opens their account in user management. */
                                    __('Manage the account of %s', 'iarf-network'),
                                    member.name,
                                )}
                                title={__('Manage account', 'iarf-network')}
                                className="absolute right-2 top-2 z-20 flex h-8 w-8 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-500 no-underline shadow-sm transition-all hover:text-primary pointer-fine:lg:opacity-0 lg:group-hover/card:opacity-100 lg:focus:opacity-100"
                            >
                                <Icon name="user-cog" className="text-sm" />
                            </Link>
                        )}
                        <Link
                            {...previewLink}
                            to={profile}
                            className={
                                view === 'grid'
                                    ? 'flex flex-grow flex-col items-center p-6'
                                    : 'flex min-w-0 flex-1 items-start gap-4'
                            }
                        >
                            <Avatar
                                userId={member.id}
                                url={
                                    member.avatar_urls?.thumb ||
                                    member.avatar_urls?.full ||
                                    member.avatar
                                }
                                srcSet={
                                    member.avatar_urls?.thumb && member.avatar_urls?.full
                                        ? `${member.avatar_urls.thumb} 1x, ${member.avatar_urls.full} 2x`
                                        : undefined
                                }
                                alt={member.name}
                                size={view === 'grid' ? '2xl' : 'lg'}
                                imageClassName="border-4 border-[var(--iarf-appearance-surface,#fff)] shadow-md"
                            />
                            <div className={view === 'grid' ? 'mt-4 w-full' : 'min-w-0 flex-1'}>
                                <Heading
                                    as="h3"
                                    size="card"
                                    className="mb-1 break-words text-center leading-tight text-primary"
                                >
                                    {member.name}
                                </Heading>
                                <MemberLabels member={member} />
                                <MemberDetails member={member} wording={wording} />
                                {member.directory_summary && (
                                    <p className="line-clamp-3 break-words text-center text-sm italic text-gray-500">
                                        {member.directory_summary}
                                    </p>
                                )}
                            </div>
                        </Link>
                        <div
                            className={
                                view === 'grid'
                                    ? 'member-directory-footer mt-auto flex items-center justify-center gap-3 border-t border-border bg-gray-50/50 p-4'
                                    : 'flex shrink-0 items-center justify-end gap-3 pr-6'
                            }
                        >
                            <Link
                                {...previewLink}
                                to={profile}
                                className="text-xs font-bold uppercase tracking-wide text-gray-500 transition-colors hover:text-primary"
                            >
                                {__('View Profile', 'iarf-network')}
                            </Link>
                            {!isMe && (
                                <Link
                                    {...previewLink}
                                    to={`${root}/messages?new_to=${member.id}`}
                                    className="flex items-center gap-2 rounded-full bg-primary px-5 py-2 text-xs font-bold text-white shadow-sm hover:bg-primary-dark hover:text-white"
                                >
                                    <Icon name="envelope" /> {__('Message', 'iarf-network')}
                                </Link>
                            )}
                        </div>
                    </article>
                );
            })}
        </div>
    );
}
