export const notificationFixtures = [
  {
    id: 105, component: 'pandatask', action: 'task_deadline', is_new: false,
    date: '2026-09-06T12:00:00Z',
    bp_formatted: { text: 'Task deadline: <b>Prepare the annual report</b>', link: '/network/members/luke/tasks?task=72' },
  },
  {
    id: 104, component: 'free_library', action: 'new_library_comment_rating', is_new: false,
    date: '2026-09-06T11:00:00Z',
    bp_formatted: { text: '<a href="/members/ada">Ada</a> commented on your item "Freedom &amp; Belief"', link: '/library/item/93#comment-72' },
  },
  {
    id: 103, component: 'groups', action: 'membership_request_accepted', is_new: false,
    date: '2026-09-06T10:00:00Z',
    bp_formatted: { text: '  ', link: '/network/groups/example' },
    description: { rendered: 'Your membership request was accepted' },
  },
  {
    id: 102, component: 'retired_plugin', action: 'internal_event_code', is_new: false,
    date: '2026-09-06T09:00:00Z',
  },
  {
    id: 101, component: 'example', action: 'event', is_new: false,
    date: '2026-09-06T08:00:00Z',
    bp_formatted: { text: '<script>alert("unsafe")</script><img src="/unexpected-image.png"><span> &nbsp; </span>', link: 'javascript:alert(1)' },
    description: { rendered: 'An update with a safe fallback label' },
  },
];
