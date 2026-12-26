import { useEffect, useState } from "react";
import {
  Link,
  useLocation,
  useRevalidator,
} from "react-router";
import type { Route } from "./+types/search";

import "./search.css";

interface Author {
  id: number;
  name: string;
}

interface LocalBook {
  id: number;
  title: string;
  cover_url: string | null;
  authors: Author[];
}

interface ExternalBook {
  title: string;
  author_names: string[];
  cover_url: string | null;
  open_library_key: string;
  importing: boolean;
}

export function meta({ params }: Route.MetaArgs) {
  return [{ title: "Ricerca - applibri" }];
}

export async function loader({ request }: Route.LoaderArgs) {
  const url = new URL(request.url);
  const q = url.searchParams.get("q") ?? "";
  const apiUrl = import.meta.env.VITE_API_URL;

  if (!q.trim()) {
    return { q, local: [], external: [] };
  }

  try {
    const res = await fetch(
      `${apiUrl}/books/search?q=${encodeURIComponent(q)}`,
    );
    if (!res.ok) return { q, local: [], external: [] };
    const json = await res.json();
    return {
      q,
      local: json.local?.data ?? [],
      external: json.external ?? [],
      importError: json.import_error ?? null,
    };
  } catch {
    return { q, local: [], external: [] };
  }
}

function BookCoverCard({
  title,
  coverUrl,
  authorLabel,
  isImporting,
  href,
}: {
  title: string;
  coverUrl: string | null;
  authorLabel: string | undefined;
  isImporting: boolean;
  href?: string;
}) {
  const location = useLocation();
  const content = (
    <div className="group flex min-w-0 items-start gap-3 rounded-lg px-2 py-3 transition-colors hover:bg-white/70">
      <div className="relative h-[84px] w-14 shrink-0 overflow-hidden rounded bg-gray-200">
        {coverUrl ? (
          <img
            src={coverUrl}
            alt={title}
            className="w-full h-full object-cover"
          />
        ) : (
          <div className="flex h-full w-full items-center justify-center text-gray-400">
            <svg
              xmlns="http://www.w3.org/2000/svg"
              width="24"
              height="24"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              strokeWidth="1.5">
              <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20" />
              <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z" />
            </svg>
          </div>
        )}
      </div>
      <div className="min-w-0 pt-0.5">
        <p className="line-clamp-2 break-words text-base font-semibold leading-snug text-gray-900 sm:text-lg">
          {title}
        </p>
        {authorLabel && (
          <p className="mt-1 line-clamp-1 text-sm text-gray-600">
            {authorLabel}
          </p>
        )}
        {isImporting && (
          <p className="mt-2 flex items-center gap-2 text-xs text-amber-700">
            <span className="h-3.5 w-3.5 animate-spin rounded-full border-2 border-amber-600 border-t-transparent" />
            Importazione in corso...
          </p>
        )}
      </div>
    </div>
  );

  if (href) {
    return (
      <Link
        to={href}
        state={{ from: `${location.pathname}${location.search}` }}
        className="block rounded-lg focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#285347]">
        {content}
      </Link>
    );
  }

  return content;
}

export default function SearchPage({ loaderData }: Route.ComponentProps) {
  const { q, local, external, importError } = loaderData;
  const revalidator = useRevalidator();

  const stillImporting = external.some((b: ExternalBook) => b.importing);

  const [timedOutQuery, setTimedOutQuery] = useState<string | null>(null);
  const [pollAttempts, setPollAttempts] = useState(0);
  const importTimedOut = timedOutQuery === q;
  const shouldPoll = stillImporting && !importError && !importTimedOut;

  useEffect(() => {
    setPollAttempts(0);
    setTimedOutQuery(null);
  }, [q]);

  useEffect(() => {
    if (!stillImporting || importError || importTimedOut) return;

    const timeout = window.setTimeout(() => {
      setTimedOutQuery(q);
    }, 60_000);

    return () => window.clearTimeout(timeout);
  }, [stillImporting, importError, importTimedOut, q]);

  useEffect(() => {
    if (!shouldPoll || revalidator.state !== "idle" || pollAttempts >= 5) return;

    const delay = Math.min(3000 * 2 ** pollAttempts, 15_000);
    const timeout = window.setTimeout(() => {
      setPollAttempts((attempts) => attempts + 1);
      revalidator.revalidate();
    }, delay);

    return () => window.clearTimeout(timeout);
  }, [
    shouldPoll,
    q,
    revalidator.state,
    revalidator.revalidate,
    pollAttempts,
  ]);

  const totalResults = local.length + external.length;

  return (
    <main className="px-4 md:px-8 py-6 max-w-7xl mx-auto">
      <h1 className="text-xl font-bold mb-1">
        Risultati per &ldquo;{q}&rdquo;
      </h1>

      {importError === "queue_worker_inactive" && (
        <p role="alert" className="mt-4 text-sm text-red-600">
          Importazione non disponibile. Avvia il worker e riprova.
        </p>
      )}

      {importTimedOut && (
        <p role="alert" className="mt-4 text-sm text-red-600">
          Importazione non completata. Verifica che il worker sia attivo e
          riprova.
        </p>
      )}

      {totalResults === 0 && (
        <p className="text-sm text-gray-500 mt-4">Nessun risultato trovato.</p>
      )}

      {totalResults > 0 && (
        <section className="mt-6">
          <div className="grid max-w-4xl grid-cols-1 gap-1">
            {local.map((book: LocalBook) => (
              <BookCoverCard
                key={`local-${book.id}`}
                title={book.title}
                coverUrl={book.cover_url}
                authorLabel={book.authors?.[0]?.name}
                isImporting={false}
                href={`/books/${book.id}`}
              />
            ))}
            {external.map((book: ExternalBook) => (
              <BookCoverCard
                key={`external-${book.open_library_key}`}
                title={book.title}
                coverUrl={book.cover_url}
                authorLabel={book.author_names?.[0]}
                isImporting={book.importing}
              />
            ))}
          </div>
        </section>
      )}
    </main>
  );
}
