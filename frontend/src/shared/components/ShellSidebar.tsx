import { toDocumentHref } from '@/shared/navigation/networkNavPolicy';
import { leaveFor } from './sidebar/leaveFor';
import SidebarFrame, { type SidebarFrameProps } from './sidebar/SidebarFrame';
import type { SidebarLinkComponent } from './sidebar/types';

const PageLink: SidebarLinkComponent = ({ to, ...link }) => (
    <a {...link} href={toDocumentHref(to)} />
);

/** The same menu on the pages of the site around the app, where every link loads a page. */
export default function ShellSidebar(props: Pick<SidebarFrameProps, 'drawer' | 'counts'>) {
    return (
        <SidebarFrame
            {...props}
            pathname={window.location.pathname}
            Link={PageLink}
            go={leaveFor}
        />
    );
}
