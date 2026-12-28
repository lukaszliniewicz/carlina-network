import { z } from 'zod';
import client, { silentRequestConfig } from '../client';

export type AudienceObject = 'course' | 'session' | 'text' | 'resource' | 'video';
export type AudienceMetric =
    'open' | 'start' | 'reached_25' | 'reached_50' | 'reached_75' | 'finished';

export interface AudienceEvent {
    object: AudienceObject;
    id: number;
    metric: AudienceMetric;
}

/** `YYYY-MM`, or everything since counting began. */
export type AudiencePeriod = string;

export const AUDIENCE_ALL: AudiencePeriod = 'all';

const splitSchema = z.object({ member: z.number(), visitor: z.number() });

const videoSchema = z.object({
    plays: splitSchema,
    reached: z.object({
        '25': z.number(),
        '50': z.number(),
        '75': z.number(),
        finished: z.number(),
    }),
    people: z.object({ started: z.number(), finished: z.number() }).nullable(),
});

const itemSchema = z.object({
    object: z.enum(['session', 'text', 'resource']),
    id: z.number(),
    title: z.string().nullable(),
    position: z.number().nullable(),
    parent_id: z.number().nullable(),
    removed: z.boolean(),
    opens: splitSchema,
    people: z.number().nullable(),
    video: videoSchema.nullable(),
});

const periodSchema = z.object({
    period: z.string(),
    periods: z.array(z.string()),
    measured_since: z.string().nullable(),
});

const courseAudienceSchema = periodSchema.extend({
    course: z.object({
        opens: splitSchema,
        people: z.number().nullable(),
        people_watched: z.number().nullable(),
        video: videoSchema,
    }),
    trend: z.array(splitSchema.extend({ date: z.string() })),
    items: z.array(itemSchema),
});

const coursesAudienceSchema = periodSchema.extend({
    courses: z.array(
        z.object({
            id: z.number(),
            slug: z.string(),
            title: z.string(),
            status: z.string(),
            opens: splitSchema,
            people: z.number().nullable(),
            people_watched: z.number().nullable(),
            plays: splitSchema,
            finished: z.number(),
        }),
    ),
});

export type AudienceSplit = z.infer<typeof splitSchema>;
export type AudienceVideo = z.infer<typeof videoSchema>;
export type AudienceItem = z.infer<typeof itemSchema>;
export type CourseAudience = z.infer<typeof courseAudienceSchema>;
export type CoursesAudience = z.infer<typeof coursesAudienceSchema>;

const audiencePath = (courseId: number) => `iarf-lms/v1/courses/${courseId}/audience`;

/** Silent: a page that cannot be counted is not a problem of the person reading it. */
export const postAudienceEvents = (courseId: number, events: AudienceEvent[]): Promise<unknown> =>
    client.post(audiencePath(courseId), { events }, silentRequestConfig());

/** The same while the page goes away, which only a keepalive request survives. */
export const postAudienceEventsOnLeave = (courseId: number, events: AudienceEvent[]): void => {
    const settings = window.IARF_Settings || {};
    const root = new URL(settings.root || '/wp-json/', window.location.origin).href;
    void fetch(`${root.replace(/\/?$/, '/')}${audiencePath(courseId)}`, {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: true,
        headers: {
            'Content-Type': 'application/json',
            ...(Number(settings.user_id) > 0 ? { 'X-WP-Nonce': String(settings.nonce || '') } : {}),
        },
        body: JSON.stringify({ events }),
    }).catch(() => {});
};

export const getCourseAudience = (
    courseId: number,
    period?: AudiencePeriod,
): Promise<CourseAudience> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/audience`, {
            params: period ? { period } : {},
        })
        .then((response) => courseAudienceSchema.parse(response.data));

export const getCoursesAudience = (period?: AudiencePeriod): Promise<CoursesAudience> =>
    client
        .get('iarf/v1/admin/stats/courses', { params: period ? { period } : {} })
        .then((response) => coursesAudienceSchema.parse(response.data));
