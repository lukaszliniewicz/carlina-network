import type { ComponentType, CSSProperties, SVGProps } from 'react';
import {
    ArrowLeft,
    ArrowRight,
    ArrowRightFromLine,
    Bell,
    BellOff,
    BellPlus,
    Book,
    BookUser,
    Bookmark,
    Briefcase,
    CalendarCheck,
    CalendarDays,
    ChartLine,
    Check,
    CheckSquare,
    ChevronDown,
    ChevronRight,
    ChevronUp,
    Download,
    Contact,
    Edit,
    Folder,
    GraduationCap,
    Globe,
    Grid2X2,
    GripVertical,
    IdCard,
    Languages,
    List,
    Lock,
    Mail,
    MapPin,
    MessageCircle,
    EllipsisVertical,
    Flag,
    Newspaper,
    Pencil,
    Plus,
    PlusCircle,
    RefreshCw,
    Rss,
    Search,
    Settings,
    Share2,
    ShieldCheck,
    SlidersHorizontal,
    Tags,
    Trash,
    Trash2,
    User,
    UserCheck,
    UserCircle,
    UserCog,
    Users,
    Video,
    X,
} from 'lucide-react';

type LucideIcon = ComponentType<
    SVGProps<SVGSVGElement> & { size?: number | string; strokeWidth?: number | string }
>;

const shellIcons = {
    'address-card': Contact,
    'arrow-left': ArrowLeft,
    'arrow-right': ArrowRight,
    bell: Bell,
    'bell-plus': BellPlus,
    'bell-slash': BellOff,
    book: Book,
    bookmark: Bookmark,
    briefcase: Briefcase,
    'calendar-alt': CalendarDays,
    'calendar-check': CalendarCheck,
    'chart-line': ChartLine,
    check: Check,
    'check-square': CheckSquare,
    'chevron-right': ChevronRight,
    'chevron-down': ChevronDown,
    'chevron-up': ChevronUp,
    'circle-notch': RefreshCw,
    cog: Settings,
    'comment-dots': MessageCircle,
    download: Download,
    edit: Edit,
    envelope: Mail,
    'ellipsis-vertical': EllipsisVertical,
    flag: Flag,
    folder: Folder,
    globe: Globe,
    'graduation-cap': GraduationCap,
    'grid-2': Grid2X2,
    'grip-vertical': GripVertical,
    'id-card': IdCard,
    language: Languages,
    lock: Lock,
    'map-location-dot': MapPin,
    newspaper: Newspaper,
    'pen-to-square': Pencil,
    'pencil-alt': Pencil,
    plus: Plus,
    'plus-circle': PlusCircle,
    'share-nodes': Share2,
    'shield-alt': ShieldCheck,
    'sign-out-alt': ArrowRightFromLine,
    search: Search,
    rss: Rss,
    share: Share2,
    sliders: SlidersHorizontal,
    sort: List,
    spinner: RefreshCw,
    stream: List,
    tags: Tags,
    times: X,
    trash: Trash,
    'trash-can': Trash2,
    user: User,
    'user-check': UserCheck,
    'user-circle': UserCircle,
    'user-cog': UserCog,
    'address-book': BookUser,
    users: Users,
    video: Video,
} satisfies Record<string, LucideIcon>;

export type ShellIconName = keyof typeof shellIcons;

type ShellIconProps = SVGProps<SVGSVGElement> & {
    name: ShellIconName;
    className?: string;
    style?: CSSProperties;
    size?: number | string;
    strokeWidth?: number | string;
};

export default function ShellIcon({
    name,
    className = '',
    size = 16,
    strokeWidth = 2,
    ...props
}: ShellIconProps) {
    const IconComponent = shellIcons[name];
    const iconClassName = `inline-block shrink-0 align-[-0.125em] iarf-icon ${className}`.trim();

    return (
        <IconComponent
            aria-hidden="true"
            focusable="false"
            data-iarf-icon={name}
            className={iconClassName}
            size={size}
            strokeWidth={strokeWidth}
            {...props}
        />
    );
}
