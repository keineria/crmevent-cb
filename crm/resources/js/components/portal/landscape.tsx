import { cn } from '@/lib/utils';

/** Mountains, mist and birds in soft tints of the theme colour. Decoration only. */
export default function Landscape({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 640 200" preserveAspectRatio="xMidYMax slice" className={cn('text-primary block w-full', className)} aria-hidden>
            <circle cx="500" cy="66" r="30" fill="currentColor" opacity="0.12" />
            <path
                d="M0 122 C50 98 84 74 124 84 C160 93 178 118 214 108 C262 94 284 48 332 56 C376 63 392 104 436 104 C484 104 512 78 556 86 C592 92 616 112 640 116 V200 H0 Z"
                fill="currentColor"
                opacity="0.12"
            />
            <path
                d="M0 150 C58 132 92 112 146 122 C196 131 222 152 278 142 C334 132 362 104 418 116 C470 127 494 150 548 144 C586 140 616 130 640 128 V200 H0 Z"
                fill="currentColor"
                opacity="0.16"
            />
            <path
                d="M0 176 C70 160 120 156 186 166 C252 176 300 178 364 164 C430 150 484 158 540 168 C580 175 614 172 640 166 V200 H0 Z"
                fill="currentColor"
                opacity="0.24"
            />
            <g fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" opacity="0.55">
                <path d="M218 46 q9 -11 18 0 q9 -11 18 0" />
                <path d="M268 66 q6 -8 12 0 q6 -8 12 0" />
                <path d="M184 74 q5 -6 10 0 q5 -6 10 0" />
            </g>
        </svg>
    );
}
