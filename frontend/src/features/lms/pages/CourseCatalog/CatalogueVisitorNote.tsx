import { useLocation } from 'react-router';
import { interpolate } from '@/shared/i18n/interpolate';
import { __ } from '@/shared/i18n/wordpress';
import { getLoginUrl } from '../CourseView/courseLoginUrl';
import { REGISTER_URL } from '../CourseView/courseSettings';

/** What a visitor needs to take part, said once above the courses instead of on every card. */
export default function CatalogueVisitorNote() {
    const { pathname, search } = useLocation();
    const link = 'font-bold text-primary underline';
    return (
        <p className="mb-8 text-sm leading-6 text-gray-600">
            {interpolate(
                /* translators: <join></join> and <signin></signin> are links. */
                __(
                    'Courses are free. <join>Create an account</join> or <signin>sign in</signin> to take part.',
                    'iarf-network',
                ),
                {
                    join: <a className={link} href={REGISTER_URL} />,
                    signin: <a className={link} href={getLoginUrl(`${pathname}${search}`)} />,
                },
            )}
        </p>
    );
}
