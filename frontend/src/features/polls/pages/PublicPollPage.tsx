import { __ } from '@/shared/i18n/wordpress';
import React from 'react';
import { useParams } from 'react-router';
import PollVote from '../components/PollVote';

export default function PublicPollPage() {
    const { slug = '', token = '' } = useParams();

    if (!slug || !token) {
        return (
            <div className="max-w-3xl mx-auto p-8 text-center text-red-500">
                {__('Poll link is invalid.', 'iarf-network')}
            </div>
        );
    }

    return (
        <div className="min-h-screen bg-gray-50 py-8 px-4">
            <div className="max-w-5xl mx-auto">
                <PollVote pollSlug={slug} pollToken={token} canAdmin={false} />
            </div>
        </div>
    );
}
