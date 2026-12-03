import { useState } from 'react';

/**
 * A product image that never breaks the layout.
 *
 * Every catalogue surface uses this so the three states look intentional:
 *  - ready: the image, cropped to a fixed aspect ratio so rows do not jump;
 *  - placeholder: initials/title on a tinted surface (no image, or fetch failed);
 *  - loading: a quiet skeleton, not a spinner in a table cell.
 *
 * Woo-synced URLs can be HTTP-only, private, or point at the seller's own
 * WordPress host. The portal caches images and serves them through an
 * authenticated route, so `src` is expected to be a portal URL where possible;
 * we still handle the fallback case rather than showing a broken-image icon.
 */
export default function ResourceImage({
    src,
    alt,
    size = 40,
    rounded = 'square',
    className = '',
    title,
}: {
    src?: string | null;
    alt: string;
    /** Rendered square size in px. */
    size?: number;
    rounded?: 'square' | 'full';
    className?: string;
    /** Used for the initials fallback when no alt is useful. */
    title?: string;
}) {
    const [failed, setFailed] = useState(false);
    const [loaded, setLoaded] = useState(false);

    const radius = rounded === 'full' ? '9999px' : '2px';
    const style = { width: size, height: size, borderRadius: radius };

    const initials = (title ?? alt ?? '')
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w[0]?.toUpperCase() ?? '')
        .join('');

    if (!src || failed) {
        return (
            <span
                className={`inline-flex shrink-0 items-center justify-center border border-line bg-surface-sunken text-ink-subtle ${className}`}
                style={style}
                aria-hidden={initials === '' ? true : undefined}
                title={alt}
            >
                <span className="sp-code text-[10px] font-semibold">{initials || '—'}</span>
            </span>
        );
    }

    return (
        <span
            className={`relative inline-flex shrink-0 overflow-hidden border border-line bg-surface-sunken ${className}`}
            style={style}
        >
            {!loaded && <span className="absolute inset-0 animate-pulse bg-line/40" aria-hidden="true" />}
            <img
                src={src}
                alt={alt}
                width={size}
                height={size}
                loading="lazy"
                decoding="async"
                onLoad={() => setLoaded(true)}
                onError={() => setFailed(true)}
                className="h-full w-full object-cover"
            />
        </span>
    );
}
