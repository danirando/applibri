import { useState } from "react";

interface BookCoverImageProps {
  src: string | null;
  alt: string;
  placeholderSize?: 24 | 28;
}

export function BookCoverImage({
  src,
  alt,
  placeholderSize = 24,
}: BookCoverImageProps) {
  const [loadedSrc, setLoadedSrc] = useState<string | null>(null);
  const [failedSrc, setFailedSrc] = useState<string | null>(null);
  const hasCover = Boolean(src);
  const isLoaded = hasCover && loadedSrc === src;
  const hasFailed = !hasCover || failedSrc === src;

  return (
    <div className="relative h-full w-full">
      {!isLoaded && !hasFailed && (
        <div
          role="status"
          aria-label="Caricamento copertina"
          className="absolute inset-0 flex items-center justify-center">
          <span
            aria-hidden="true"
            className="h-5 w-5 animate-spin rounded-full border-2 border-[#285347] border-t-transparent"
          />
        </div>
      )}
      {!src || hasFailed ? (
        <div className="flex h-full w-full items-center justify-center text-gray-400">
          <svg
            xmlns="http://www.w3.org/2000/svg"
            width={placeholderSize}
            height={placeholderSize}
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="1.5">
            <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20" />
            <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z" />
          </svg>
        </div>
      ) : (
        <img
          key={src}
          src={src}
          alt={alt}
          onLoad={() => setLoadedSrc(src)}
          onError={() => setFailedSrc(src)}
          className={`absolute inset-0 h-full w-full object-cover transition-opacity duration-200 ${
            isLoaded ? "opacity-100" : "opacity-0"
          }`}
        />
      )}
    </div>
  );
}
