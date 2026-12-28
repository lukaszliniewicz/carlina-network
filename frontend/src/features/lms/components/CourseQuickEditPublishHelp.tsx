import { Link } from 'react-router';
import type { Course } from '@/types';
import { __ } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import { courseManagementPath } from '../utils/permalinks';

export default function CourseQuickEditPublishHelp({ course }: { course: Course }) {
    return (
        <span>
            {__(
                'Save Draft keeps your changes for later. Publish includes all current draft changes.',
                'iarf-network',
            )}{' '}
            {interpolate(__('<link>Review in the full editor</link>.', 'iarf-network'), {
                link: (
                    <Link
                        to={courseManagementPath(course, 'content')}
                        className="text-primary underline"
                    />
                ),
            })}
        </span>
    );
}
