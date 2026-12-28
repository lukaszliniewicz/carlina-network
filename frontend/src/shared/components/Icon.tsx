import type { ComponentType, CSSProperties, SVGProps } from 'react';
import {
    AlertCircle,
    AlertTriangle,
    Archive,
    ArrowLeft,
    ArrowRight,
    ArrowRightFromLine,
    ArrowUpRight,
    AudioLines,
    BadgeCheck,
    BadgeInfo,
    Bell,
    BellOff,
    Bold,
    Book,
    BookOpen,
    Bookmark,
    Briefcase,
    Bug,
    Building,
    Calendar,
    CalendarCheck,
    CalendarDays,
    CalendarPlus,
    Camera,
    ChartLine,
    Check,
    CheckCircle,
    CheckSquare,
    ChevronsRight,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ChevronUp,
    Circle,
    CircleAlert,
    CircleCheck,
    CircleHelp,
    CircleX,
    ClipboardList,
    Clock,
    Compass,
    CloudDownload,
    CloudUpload,
    Columns2,
    Contrast,
    Copy,
    Download,
    Ellipsis,
    EllipsisVertical,
    Eye,
    EyeOff,
    File,
    FileCode,
    FileSpreadsheet,
    FileText,
    FileUp,
    FileVideo,
    FileWarning,
    Film,
    Filter,
    Flag,
    Folder,
    FolderOpen,
    FolderTree,
    Globe,
    GraduationCap,
    GitBranch,
    GripVertical,
    Handshake,
    Hash,
    Heading2,
    Heading3,
    Heart,
    History,
    Home,
    Hourglass,
    IdCard,
    Image,
    Images,
    Info,
    Italic,
    Key,
    Layers,
    Languages,
    Link,
    List,
    ListCheck,
    ListOrdered,
    Lock,
    Mail,
    MailOpen,
    MapPin,
    Maximize2,
    Megaphone,
    MessageCircle,
    MessageSquare,
    MessagesSquare,
    Minimize2,
    Minus,
    Newspaper,
    Paperclip,
    Pen,
    Pencil,
    Phone,
    Pilcrow,
    Pin,
    PinOff,
    Play,
    PlayCircle,
    Plus,
    PlusCircle,
    Quote,
    Redo2,
    RefreshCcw,
    RefreshCw,
    Repeat2,
    Rss,
    Save,
    Search,
    Send,
    Settings,
    Share,
    Share2,
    Shield,
    ShieldCheck,
    ShieldQuestion,
    SlidersHorizontal,
    SortAsc,
    SortDesc,
    Star,
    Table,
    Tags,
    Tag,
    ThumbsUp,
    Trash,
    Trash2,
    TriangleAlert,
    Undo2,
    UnlockKeyhole,
    Upload,
    User,
    UserCheck,
    UserCircle,
    UserCog,
    UserLock,
    UserMinus,
    UserPlus,
    UserRoundCheck,
    UserRoundCog,
    UserSearch,
    UserX,
    Users,
    Video,
    VolumeX,
    X,
} from 'lucide-react';
import { siYoutube } from 'simple-icons';

type LucideIcon = ComponentType<
    SVGProps<SVGSVGElement> & { size?: number | string; strokeWidth?: number | string }
>;

const Youtube: LucideIcon = (props) => (
    <svg viewBox="0 0 24 24" {...props}>
        <path d={siYoutube.path} fill="currentColor" stroke="none" />
    </svg>
);

const icons: Record<string, LucideIcon> = {
    'address-card': IdCard,
    'angles-right': ChevronsRight,
    'arrow-left': ArrowLeft,
    'arrow-right': ArrowRight,
    'arrow-right-from-bracket': ArrowRightFromLine,
    'arrow-up-right-from-square': ArrowUpRight,
    'arrows-rotate': RefreshCw,
    'audio-description': AudioLines,
    bell: Bell,
    'bell-slash': BellOff,
    bold: Bold,
    book: Book,
    'book-open': BookOpen,
    bookmark: Bookmark,
    'box-archive': Archive,
    briefcase: Briefcase,
    bug: Bug,
    building: Building,
    bullhorn: Megaphone,
    calendar: Calendar,
    'calendar-alt': CalendarDays,
    'calendar-check': CalendarCheck,
    'calendar-days': CalendarDays,
    'calendar-plus': CalendarPlus,
    'calendar-times': CalendarDays,
    camera: Camera,
    'chart-line': ChartLine,
    check: Check,
    'check-circle': CheckCircle,
    'check-double': BadgeCheck,
    'check-square': CheckSquare,
    'chevron-down': ChevronDown,
    'chevron-left': ChevronLeft,
    'chevron-right': ChevronRight,
    'chevron-up': ChevronUp,
    circle: Circle,
    'circle-half-stroke': Contrast,
    'circle-check': CircleCheck,
    'circle-exclamation': CircleAlert,
    'circle-info': Info,
    'circle-notch': RefreshCw,
    'clipboard-list': ClipboardList,
    clock: Clock,
    compass: Compass,
    'closed-captioning': MessageSquare,
    'cloud-arrow-down': CloudDownload,
    'cloud-arrow-up': CloudUpload,
    'cloud-upload-alt': CloudUpload,
    'code-branch': GitBranch,
    'code-merge': GitBranch,
    cog: Settings,
    comment: MessageCircle,
    'comment-dots': MessageCircle,
    'comment-slash': VolumeX,
    comments: MessagesSquare,
    compress: Columns2,
    copy: Copy,
    download: Download,
    edit: Pencil,
    ellipsis: Ellipsis,
    'ellipsis-v': EllipsisVertical,
    'ellipsis-vertical': EllipsisVertical,
    envelope: Mail,
    'envelope-open': MailOpen,
    'envelope-open-text': MailOpen,
    'exclamation-circle': AlertCircle,
    'exclamation-triangle': AlertTriangle,
    expand: Columns2,
    'external-link-alt': ArrowUpRight,
    eye: Eye,
    'eye-slash': EyeOff,
    'face-sad-tear': CircleHelp,
    'facebook-messenger': MessageCircle,
    file: File,
    'file-alt': FileText,
    'file-code': FileCode,
    'file-excel': FileSpreadsheet,
    'file-export': FileUp,
    'file-lines': FileText,
    'file-pdf': FileText,
    'file-shield': FileWarning,
    'file-video': FileVideo,
    'file-word': FileText,
    film: Film,
    filter: Filter,
    flag: Flag,
    folder: Folder,
    'folder-open': FolderOpen,
    'folder-tree': FolderTree,
    globe: Globe,
    'globe-americas': Globe,
    'google-drive': FolderOpen,
    'graduation-cap': GraduationCap,
    'grid-2': Columns2,
    'grip-vertical': GripVertical,
    handshake: Handshake,
    hashtag: Hash,
    'heading-2': Heading2,
    'heading-3': Heading3,
    heart: Heart,
    history: History,
    'hourglass-end': Hourglass,
    'hourglass-half': Hourglass,
    house: Home,
    'id-badge': IdCard,
    'id-card': IdCard,
    image: Image,
    images: Images,
    info: Info,
    'info-circle': BadgeInfo,
    italic: Italic,
    key: Key,
    'layer-group': Layers,
    language: Languages,
    languages: Languages,
    'level-up-alt': ArrowRight,
    link: Link,
    list: List,
    'list-check': ListCheck,
    'list-ol': ListOrdered,
    'list-ul': List,
    'location-dot': MapPin,
    lock: Lock,
    'magnifying-glass-minus': Search,
    'magnifying-glass-plus': Search,
    'map-location-dot': MapPin,
    'map-marker-alt': MapPin,
    maximize: Maximize2,
    minimize: Minimize2,
    minus: Minus,
    newspaper: Newspaper,
    'paper-plane': Send,
    paperclip: Paperclip,
    paragraph: Pilcrow,
    pen: Pen,
    'pen-to-square': Pencil,
    pencil: Pencil,
    'pencil-alt': Pencil,
    phone: Phone,
    pin: Pin,
    'pin-off': PinOff,
    play: Play,
    'play-circle': PlayCircle,
    plus: Plus,
    'plus-circle': PlusCircle,
    'quote-left': Quote,
    'quote-right': Quote,
    redo: Redo2,
    reply: ArrowLeft,
    retweet: Repeat2,
    rotate: RefreshCw,
    'rotate-left': RefreshCcw,
    'rotate-right': RefreshCw,
    rss: Rss,
    save: Save,
    search: Search,
    share: Share,
    'share-nodes': Share2,
    shield: Shield,
    'shield-alt': ShieldCheck,
    'sign-out-alt': ArrowRightFromLine,
    sitemap: FolderTree,
    sliders: SlidersHorizontal,
    sort: List,
    'sort-up': SortAsc,
    'sort-down': SortDesc,
    spinner: RefreshCw,
    'square-poll-horizontal': ChartLine,
    'square-poll-vertical': ChartLine,
    star: Star,
    stream: List,
    'sync-alt': RefreshCw,
    table: Table,
    tag: Tag,
    tags: Tags,
    'telegram-plane': Send,
    'th-large': Columns2,
    'thumbs-up': ThumbsUp,
    thumbtack: Pin,
    times: X,
    'times-circle': CircleX,
    trash: Trash,
    'trash-can': Trash2,
    'triangle-exclamation': TriangleAlert,
    undo: Undo2,
    'unlock-keyhole': UnlockKeyhole,
    'up-right-and-down-left-from-center': Columns2,
    upload: Upload,
    user: User,
    'user-check': UserCheck,
    'user-circle': UserCircle,
    'user-clock': UserSearch,
    'user-cog': UserCog,
    'user-friends': Users,
    'user-lock': UserLock,
    'user-minus': UserMinus,
    'user-plus': UserPlus,
    'user-secret': ShieldQuestion,
    'user-tie': UserRoundCheck,
    'user-times': UserX,
    'users-cog': UserRoundCog,
    'users-gear': UserRoundCog,
    'users-slash': UserMinus,
    users: Users,
    video: Video,
    whatsapp: MessageCircle,
    xmark: X,
    youtube: Youtube,
};

export type IconName = keyof typeof icons | string;

interface IconProps extends Omit<SVGProps<SVGSVGElement>, 'name'> {
    name?: IconName;
    'aria-label'?: string;
}

const squareSizeClassPattern = /^((?:[\w-]+:)*)w-(\d+(?:\.\d+)?|\[[^\]]+\]|px)$/;
const squareHeightClassPattern = /^((?:[\w-]+:)*)h-(\d+(?:\.\d+)?|\[[^\]]+\]|px)$/;
const squareDimensionClassPattern = /^((?:[\w-]+:)*)size-(\d+(?:\.\d+)?|\[[^\]]+\]|px)$/;

function getIconClassInfo(className = '') {
    const tokens = className.trim().split(/\s+/).filter(Boolean);
    const additions: string[] = [];
    const heightPrefixes = new Set<string>();
    const widthPrefixes = new Set<string>();
    const sizePrefixes = new Set<string>();

    for (const token of tokens) {
        const heightMatch = token.match(squareHeightClassPattern);
        const widthMatch = token.match(squareSizeClassPattern);
        const sizeMatch = token.match(squareDimensionClassPattern);

        if (heightMatch) heightPrefixes.add(heightMatch[1]);
        if (widthMatch) widthPrefixes.add(widthMatch[1]);
        if (sizeMatch) sizePrefixes.add(sizeMatch[1]);
    }

    for (const token of tokens) {
        const sizeMatch = token.match(squareDimensionClassPattern);
        if (sizeMatch) {
            if (!widthPrefixes.has(sizeMatch[1]))
                additions.push(`${sizeMatch[1]}w-${sizeMatch[2]}`);
            if (!heightPrefixes.has(sizeMatch[1]))
                additions.push(`${sizeMatch[1]}h-${sizeMatch[2]}`);
        }

        const widthMatch = token.match(squareSizeClassPattern);
        if (widthMatch && !heightPrefixes.has(widthMatch[1]) && !sizePrefixes.has(widthMatch[1])) {
            additions.push(`${widthMatch[1]}h-${widthMatch[2]}`);
        }

        const heightMatch = token.match(squareHeightClassPattern);
        if (
            heightMatch &&
            !widthPrefixes.has(heightMatch[1]) &&
            !sizePrefixes.has(heightMatch[1])
        ) {
            additions.push(`${heightMatch[1]}w-${heightMatch[2]}`);
        }
    }

    return {
        className: ['iarf-icon', ...tokens, ...additions].join(' '),
        style: getInlineIconSize(tokens),
    };
}

function getInlineIconSize(tokens: string[]): CSSProperties | undefined {
    let width: string | undefined;
    let height: string | undefined;

    for (const token of tokens) {
        const sizeMatch = token.match(squareDimensionClassPattern);
        if (sizeMatch?.[1] === '') {
            const size = getTailwindSizeValue(sizeMatch[2]);
            width = size;
            height = size;
        }

        const widthMatch = token.match(squareSizeClassPattern);
        if (widthMatch?.[1] === '') {
            width = getTailwindSizeValue(widthMatch[2]);
        }

        const heightMatch = token.match(squareHeightClassPattern);
        if (heightMatch?.[1] === '') {
            height = getTailwindSizeValue(heightMatch[2]);
        }
    }

    if (!width && !height) return undefined;
    return {
        width: width ?? height,
        height: height ?? width,
    };
}

function getTailwindSizeValue(size: string) {
    if (size === 'px') return '1px';
    if (size.startsWith('[') && size.endsWith(']')) {
        return size.slice(1, -1).replace(/_/g, ' ');
    }

    const numericSize = Number(size);
    return `${Number.parseFloat((numericSize * 0.25).toFixed(4))}rem`;
}

export function Icon({
    name = 'circle',
    className = '',
    'aria-label': ariaLabel,
    width = '1em',
    height = '1em',
    strokeWidth = 2,
    style,
    ...props
}: IconProps) {
    const IconComponent = icons[name] || Circle;
    const iconClassInfo = getIconClassInfo(className);
    const iconStyle = iconClassInfo.style ? { ...iconClassInfo.style, ...style } : style;
    const accessibilityProps = ariaLabel
        ? { role: 'img' as const, 'aria-label': ariaLabel }
        : { 'aria-hidden': true as const };

    return (
        <IconComponent
            focusable="false"
            width={width}
            height={height}
            strokeWidth={strokeWidth}
            data-iarf-icon={name}
            style={iconStyle}
            className={`inline-block shrink-0 align-[-0.125em] ${iconClassInfo.className}`.trim()}
            {...accessibilityProps}
            {...props}
        />
    );
}

export default Icon;
