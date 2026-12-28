import React from 'react';
import {
    AlertTriangle,
    ArrowLeft,
    ArrowRight,
    ArrowUpRight,
    Bed,
    Bell,
    Bold,
    BookOpen,
    Bookmark,
    Bus,
    Calendar,
    CalendarDays,
    CalendarPlus,
    Camera,
    Car,
    Check,
    CheckCircle,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ChevronUp,
    Circle,
    CircleAlert,
    CircleHelp,
    ClipboardList,
    Clock,
    CloudUpload,
    Copy,
    Diamond,
    Download,
    Earth,
    Expand,
    ExternalLink,
    Eye,
    FileDown,
    FileText,
    FileUp,
    Filter,
    Flag,
    FolderOpen,
    Ghost,
    Globe,
    GripVertical,
    Heart,
    Highlighter,
    Image,
    Images,
    Inbox,
    Info,
    Italic,
    Key,
    Layers,
    Lightbulb,
    Link,
    List,
    ListOrdered,
    ListPlus,
    LocateFixed,
    Lock,
    LogIn,
    LogOut,
    Map,
    MapPin,
    Mail,
    Megaphone,
    Menu,
    MessageCircle,
    MessagesSquare,
    Minus,
    MousePointer,
    Move,
    MoveDiagonal,
    Pentagon,
    RectangleHorizontal,
    Slash,
    Spline,
    Type,
    Navigation,
    Paperclip,
    Pen,
    Pencil,
    PenLine,
    Plane,
    Play,
    Plus,
    RefreshCcw,
    RefreshCw,
    Route,
    Save,
    Search,
    Send,
    Settings,
    Share2,
    Ship,
    Sliders,
    Sparkles,
    Square,
    Star,
    Train,
    TrainFront,
    TramFront,
    Trash,
    Trash2,
    TriangleAlert,
    Upload,
    User,
    Users,
    Utensils,
    Video,
    WandSparkles,
    X,
} from 'lucide-react';

const icons = {
    'arrow-left': ArrowLeft,
    'arrow-pointer': MousePointer,
    'arrow-right': ArrowRight,
    'arrow-right-long': ArrowRight,
    'arrow-right-from-bracket': LogOut,
    'arrow-right-to-bracket': LogIn,
    bars: Menu,
    'arrow-up-right-from-square': ArrowUpRight,
    bed: Bed,
    bell: Bell,
    bold: Bold,
    'book-open': BookOpen,
    bookmark: Bookmark,
    bullhorn: Megaphone,
    bus: Bus,
    calendar: Calendar,
    'calendar-day': CalendarDays,
    'calendar-days': CalendarDays,
    'calendar-plus': CalendarPlus,
    camera: Camera,
    car: Car,
    check: Check,
    'check-circle': CheckCircle,
    'chevron-down': ChevronDown,
    'chevron-left': ChevronLeft,
    'chevron-right': ChevronRight,
    'chevron-up': ChevronUp,
    circle: Circle,
    'circle-exclamation': CircleAlert,
    'circle-info': Info,
    'circle-notch': RefreshCw,
    'circle-question': CircleHelp,
    'clipboard-list': ClipboardList,
    clock: Clock,
    'cloud-arrow-up': CloudUpload,
    comment: MessageCircle,
    'comment-dots': MessageCircle,
    comments: MessagesSquare,
    compress: MoveDiagonal,
    copy: Copy,
    diamond: Diamond,
    download: Download,
    'earth-americas': Earth,
    envelope: Mail,
    expand: Expand,
    'external-link-alt': ExternalLink,
    'face-meh': Circle,
    'file-export': FileUp,
    'file-import': FileDown,
    'file-lines': FileText,
    'file-pdf': FileText,
    filter: Filter,
    flag: Flag,
    'floppy-disk': Save,
    'folder-open': FolderOpen,
    font: PenLine,
    gear: Settings,
    ghost: Ghost,
    globe: Globe,
    'grip-vertical': GripVertical,
    'hand-pointer': MousePointer,
    heart: Heart,
    highlighter: Highlighter,
    image: Image,
    images: Images,
    inbox: Inbox,
    'info-circle': Info,
    italic: Italic,
    key: Key,
    'layer-group': Layers,
    lightbulb: Lightbulb,
    link: Link,
    list: List,
    'list-ol': ListOrdered,
    'list-ul': List,
    'location-crosshairs': LocateFixed,
    'location-dot': MapPin,
    lock: Lock,
    'magnifying-glass': Search,
    'magnifying-glass-location': Search,
    'magnifying-glass-minus': Search,
    'magnifying-glass-plus': Search,
    map: Map,
    'map-location-dot': MapPin,
    'map-pin': MapPin,
    'paper-plane': Send,
    paste: ClipboardList,
    pen: Pen,
    'pen-nib': PenLine,
    'pen-ruler': Pencil,
    'pen-to-square': Pencil,
    'person-walking': User,
    'person-walking-luggage': User,
    phone: Navigation,
    'photo-film': Images,
    plane: Plane,
    play: Play,
    plus: Plus,
    reply: ArrowLeft,
    'rotate-left': RefreshCcw,
    'rotate-right': RefreshCw,
    route: Route,
    shapes: Layers,
    'shape-area': Pentagon,
    'shape-line': Slash,
    'shape-move': Move,
    'shape-points': Spline,
    'shape-rectangle': RectangleHorizontal,
    'shape-text': Type,
    'share-nodes': Share2,
    ship: Ship,
    sliders: Sliders,
    spinner: RefreshCw,
    square: Square,
    star: Star,
    taxi: Car,
    ticket: ClipboardList,
    times: X,
    train: Train,
    'train-subway': TrainFront,
    'train-tram': TramFront,
    trash: Trash,
    'trash-can': Trash2,
    'triangle-exclamation': TriangleAlert,
    'up-right-and-down-left-from-center': Expand,
    upload: Upload,
    user: User,
    users: Users,
    utensils: Utensils,
    video: Video,
    'wand-magic-sparkles': WandSparkles,
    'wikipedia-w': Globe,
    xmark: X,
};

const squareSizeClassPattern = /^((?:[\w-]+:)*)w-(\d+(?:\.\d+)?|\[[^\]]+\]|px)$/;
const squareHeightClassPattern = /^((?:[\w-]+:)*)h-(\d+(?:\.\d+)?|\[[^\]]+\]|px)$/;
const squareDimensionClassPattern = /^((?:[\w-]+:)*)size-(\d+(?:\.\d+)?|\[[^\]]+\]|px)$/;

function normalizeIconClassName(className = '') {
    return getIconClassInfo(className).className;
}

function getIconClassInfo(className = '') {
    const tokens = className.trim().split(/\s+/).filter(Boolean);
    const additions = [];
    const heightPrefixes = new Set();
    const widthPrefixes = new Set();
    const sizePrefixes = new Set();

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
            if (!widthPrefixes.has(sizeMatch[1])) additions.push(`${sizeMatch[1]}w-${sizeMatch[2]}`);
            if (!heightPrefixes.has(sizeMatch[1])) additions.push(`${sizeMatch[1]}h-${sizeMatch[2]}`);
        }

        const widthMatch = token.match(squareSizeClassPattern);
        if (widthMatch && !heightPrefixes.has(widthMatch[1]) && !sizePrefixes.has(widthMatch[1])) {
            additions.push(`${widthMatch[1]}h-${widthMatch[2]}`);
        }

        const heightMatch = token.match(squareHeightClassPattern);
        if (heightMatch && !widthPrefixes.has(heightMatch[1]) && !sizePrefixes.has(heightMatch[1])) {
            additions.push(`${heightMatch[1]}w-${heightMatch[2]}`);
        }
    }

    return {
        className: ['community-tour-icon', ...tokens, ...additions].join(' '),
        style: getInlineIconSize(tokens),
    };
}

function getInlineIconSize(tokens) {
    let width;
    let height;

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

function getTailwindSizeValue(size) {
    if (size === 'px') return '1px';
    if (size.startsWith('[') && size.endsWith(']')) {
        return size.slice(1, -1).replace(/_/g, ' ');
    }

    const numericSize = Number(size);
    return `${Number.parseFloat((numericSize * 0.25).toFixed(4))}rem`;
}

export function Icon({ name, className = '', 'aria-label': ariaLabel, style, ...props }) {
    const IconComponent = icons[name] || Circle;
    const iconClassInfo = getIconClassInfo(className);
    // Two display classes on one icon would leave it to the order of the stylesheet which one counts.
    const display = /(^|\s)hidden(\s|$)/.test(className) ? '' : 'inline-block ';
    const iconStyle = iconClassInfo.style ? { ...iconClassInfo.style, ...style } : style;
    const hiddenProps = ariaLabel
        ? { role: 'img', 'aria-label': ariaLabel }
        : { 'aria-hidden': 'true' };

    return (
        <IconComponent
            focusable="false"
            width="1em"
            height="1em"
            data-community-tour-icon={name}
            style={iconStyle}
            className={`${display}shrink-0 align-[-0.125em] ${iconClassInfo.className}`.trim()}
            {...hiddenProps}
            {...props}
        />
    );
}

export default Icon;
