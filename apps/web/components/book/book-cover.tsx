"use client";

import { useState } from "react";
import Image from "next/image";
import { BookOpen } from "lucide-react";

const PLACEHOLDER_MAX_PX = 2;

interface BookCoverProps {
  src?: string | null;
  title: string;
  author?: string | null;
  alt?: string;
  sizes: string;
  priority?: boolean;
  unoptimized?: boolean;
  compact?: boolean;
  className?: string;
}

export function BookCover({
  src,
  title,
  author,
  alt = title,
  sizes,
  priority,
  unoptimized,
  compact,
  className,
}: BookCoverProps) {
  const [failedSrc, setFailedSrc] = useState<string | null>(null);

  if (!src || failedSrc === src) {
    return <CoverPlaceholder title={title} author={author} label={alt} compact={compact} />;
  }

  return (
    <Image
      key={src}
      src={src}
      alt={alt}
      fill
      sizes={sizes}
      priority={priority}
      unoptimized={unoptimized}
      className={className}
      onLoad={(e) => {
        const img = e.currentTarget;
        if (img.naturalWidth > PLACEHOLDER_MAX_PX && img.naturalHeight > PLACEHOLDER_MAX_PX) return;
        const probe = new window.Image();
        probe.onload = () => {
          if (probe.naturalWidth <= PLACEHOLDER_MAX_PX || probe.naturalHeight <= PLACEHOLDER_MAX_PX) {
            setFailedSrc(src);
          }
        };
        probe.onerror = () => setFailedSrc(src);
        probe.src = img.currentSrc || img.src;
      }}
      onError={() => setFailedSrc(src)}
    />
  );
}

function CoverPlaceholder({
  title,
  author,
  label,
  compact,
}: {
  title: string;
  author?: string | null;
  label: string;
  compact?: boolean;
}) {
  const a11y = label ? { role: "img", "aria-label": label } : { "aria-hidden": true };
  const iconSize = compact ? "min(42cqw, 4rem)" : "clamp(18px, 15cqw, 44px)";

  return (
    <div
      {...a11y}
      className="absolute inset-0 flex select-none flex-col items-center justify-center overflow-hidden bg-[linear-gradient(155deg,oklch(0.27_0.05_255)_0%,oklch(0.19_0.04_255)_55%,oklch(0.14_0.03_255)_100%)] text-center [container-type:inline-size]"
    >
      <span aria-hidden className="pointer-events-none absolute inset-[6%] rounded-[2px] border border-primary/35" />
      <BookOpen
        aria-hidden
        strokeWidth={1.5}
        className="relative shrink-0 text-primary/85"
        style={{ width: iconSize, height: iconSize }}
      />
      {!compact && (
        <>
          <span
            aria-hidden
            className="relative mt-[6cqw] line-clamp-3 break-words px-[14%] font-serif font-semibold leading-snug text-[oklch(0.9_0.05_85)]"
            style={{ fontSize: "clamp(10px, 8.5cqw, 24px)" }}
          >
            {title}
          </span>
          {author && (
            <span
              aria-hidden
              className="relative mt-[2cqw] line-clamp-1 px-[16%] text-primary/70"
              style={{ fontSize: "clamp(8px, 5.5cqw, 14px)" }}
            >
              {author}
            </span>
          )}
          <span
            aria-hidden
            className="absolute inset-x-0 bottom-[9%] font-semibold uppercase tracking-[0.3em] text-primary/50"
            style={{ fontSize: "clamp(6px, 3.6cqw, 11px)" }}
          >
            CharBook
          </span>
        </>
      )}
    </div>
  );
}
