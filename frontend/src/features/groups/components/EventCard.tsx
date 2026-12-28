import React from 'react';
import { eventDate } from './eventDate';
import Icon from '../../../shared/components/Icon';
import type { CalendarEvent } from '@/api';
import { __ } from '@/shared/i18n/wordpress';

interface EventCardProps {
    event: CalendarEvent;
    displayTimezone: string;
    onOpen: (eventId: number, click: React.MouseEvent) => void;
    onCopyLink?: (event: React.MouseEvent, eventId: number) => void;
}

export default function EventCard({ event, displayTimezone, onOpen, onCopyLink }: EventCardProps) {
    const isMultiSession =
        event.event_type === 'parent' || (event.sessions && event.sessions.length > 0);

    // Calculate display date based on preference
    const dateInfo = eventDate(event, displayTimezone);

    if (!dateInfo) return null;

    return (
        <div
            className={`event-card group bg-white border border-border rounded-xl overflow-hidden hover:shadow-lg transition-all cursor-pointer flex flex-col h-full relative ${event.highlighted ? 'ring-2 ring-primary/20' : ''}`}
        >
            {/* Copy Link Button */}
            {onCopyLink && (
                <button
                    type="button"
                    onClick={(e) => onCopyLink(e, event.id)}
                    className="event-card-copy-button absolute top-2 right-2 z-20 w-8 h-8 rounded-full bg-white/90 backdrop-blur-sm text-gray-500 hover:text-primary flex items-center justify-center reveal-on-hover group-hover:opacity-100 transition-all shadow-sm border border-gray-200"
                    title={__('Copy Event Link', 'iarf-network')}
                >
                    <Icon name="link" className="text-xs" />
                </button>
            )}

            {/* Image / Header */}
            <div className="event-card-media relative h-40 bg-gray-100 overflow-hidden">
                {event.image_url ? (
                    <img
                        src={event.image_url}
                        alt={event.title}
                        className="w-full h-full object-cover group-hover:scale-105 transition-transform duration-500"
                    />
                ) : (
                    <div className="event-card-media-fallback w-full h-full flex items-center justify-center text-gray-500 bg-gray-50">
                        <Icon name="calendar-alt" className="text-4xl" />
                    </div>
                )}

                {/* Date Badge */}
                <div className="event-card-date-badge absolute top-3 left-3 bg-white/95 backdrop-blur-sm rounded-lg shadow-sm border border-gray-100 p-2 text-center min-w-[60px]">
                    <span className="event-card-date-day block text-xl font-bold text-gray-800 leading-none">
                        {dateInfo.day}
                    </span>
                    <span className="event-card-accent block text-xs font-bold text-primary uppercase leading-none mt-1">
                        {dateInfo.month}
                    </span>
                </div>

                {Boolean(event.highlighted) && (
                    <div className="event-card-featured absolute bottom-3 left-3 bg-yellow-400 text-yellow-900 text-xs font-bold px-2 py-1 rounded shadow-sm flex items-center gap-1">
                        <Icon name="star" /> {__('Featured', 'iarf-network')}
                    </div>
                )}
            </div>

            {/* Content */}
            <div className="p-5 flex-1 flex flex-col">
                <h3 className="event-card-title font-heading font-bold text-lg text-gray-800 mb-2 leading-tight group-hover:text-primary transition-colors line-clamp-2">
                    <a
                        href={`?event_id=${event.id}`}
                        onClick={(click) => onOpen(event.id, click)}
                        className="after:absolute after:inset-0 rounded focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                    >
                        {event.title}
                    </a>
                </h3>

                <div className="event-card-meta space-y-2 mb-4">
                    <div className="flex items-center gap-2 text-sm text-gray-600">
                        <Icon
                            name="clock"
                            className="event-card-accent w-4 text-center text-primary"
                        />
                        <span>
                            {dateInfo.time}{' '}
                            {dateInfo.label && (
                                <span className="text-xs text-gray-500">({dateInfo.label})</span>
                            )}
                        </span>
                    </div>

                    <div className="flex items-center gap-2 text-sm text-gray-600">
                        <Icon
                            name={event.location_type === 'online' ? 'globe' : 'map-marker-alt'}
                            className="event-card-accent w-4 text-center text-primary"
                        />
                        <span className="truncate">
                            {event.location_type === 'online'
                                ? __('Online', 'iarf-network')
                                : event.country || __('Physical Location', 'iarf-network')}
                        </span>
                    </div>
                </div>

                {isMultiSession && (
                    <div className="mt-auto pt-3 border-t border-gray-100">
                        <span className="event-card-footnote inline-flex items-center gap-1.5 text-xs font-bold text-blue-600 bg-blue-50 px-2 py-1 rounded">
                            <Icon name="layer-group" /> {__('Multi-session', 'iarf-network')}
                        </span>
                    </div>
                )}
            </div>
        </div>
    );
}
