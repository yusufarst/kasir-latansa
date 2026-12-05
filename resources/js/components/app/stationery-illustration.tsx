/**
 * The sign-in image side (COMMON-STANDARD §6.2, docs/04 §10.1): a restrained, warm still life of
 * stationery on a desk, drawn with the brand tokens, with no text. Decorative only.
 */
export function StationeryIllustration() {
    return (
        <svg
            viewBox="0 0 800 900"
            preserveAspectRatio="xMidYMid slice"
            className="size-full"
            role="presentation"
            focusable="false"
        >
            <rect width="800" height="900" fill="var(--secondary)" />
            <rect x="0" y="560" width="800" height="340" fill="var(--accent)" />
            {/* Leather notebook */}
            <g transform="rotate(-8 360 470)">
                <rect x="210" y="300" width="320" height="400" rx="14" fill="var(--primary)" />
                <rect x="210" y="300" width="34" height="400" rx="10" fill="var(--primary-strong)" />
                <rect x="492" y="300" width="12" height="400" fill="var(--primary-strong)" opacity="0.6" />
                <rect x="268" y="360" width="190" height="4" rx="2" fill="var(--secondary)" opacity="0.35" />
            </g>
            {/* Paper sheets */}
            <g transform="rotate(6 560 520)">
                <rect x="470" y="380" width="230" height="300" rx="6" fill="var(--background)" />
                <rect x="500" y="430" width="170" height="3" rx="1.5" fill="var(--border)" />
                <rect x="500" y="460" width="170" height="3" rx="1.5" fill="var(--border)" />
                <rect x="500" y="490" width="140" height="3" rx="1.5" fill="var(--border)" />
                <rect x="500" y="520" width="160" height="3" rx="1.5" fill="var(--border)" />
            </g>
            {/* Pencils */}
            <g transform="rotate(-28 420 720)">
                <rect x="250" y="705" width="330" height="22" rx="3" fill="var(--chart-2)" />
                <polygon points="580,705 620,716 580,727" fill="var(--secondary-foreground)" />
                <rect x="232" y="705" width="20" height="22" rx="3" fill="var(--primary-strong)" />
            </g>
            <g transform="rotate(-18 470 780)">
                <rect x="300" y="770" width="300" height="20" rx="3" fill="var(--primary)" />
                <polygon points="600,770 636,780 600,790" fill="var(--secondary-foreground)" />
            </g>
            {/* Paper clip */}
            <path
                d="M620 300 v-70 a22 22 0 0 1 44 0 v90 a14 14 0 0 1 -28 0 v-80"
                fill="none"
                stroke="var(--input)"
                strokeWidth="6"
                strokeLinecap="round"
            />
        </svg>
    );
}
