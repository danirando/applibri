import { Link } from "react-router";
import type { Route } from "./+types/home";

import "./home.css";

export function meta({}: Route.MetaArgs) {
  return [
    { title: "applibri" },
    { name: "description", content: "Esplora libri, trame, autori e novità" },
  ];
}

interface Book {
  id: number;
  title: string;
  cover_url: string | null;
  authors: { id: number; name: string }[];
}

async function safeFetchList(url: string): Promise<Book[]> {
  try {
    const res = await fetch(url);
    if (!res.ok) return [];
    const json = await res.json();
    return Array.isArray(json.data) ? json.data : [];
  } catch {
    return [];
  }
}

interface BestSellerData {
  trending: Book[];
  bestSellers: Book[];
  weekDates: Record<string, string | null>;
}

async function safeFetchBestSellers(url: string): Promise<BestSellerData> {
  try {
    const res = await fetch(url);
    if (!res.ok) {
      return { trending: [], bestSellers: [], weekDates: {} };
    }

    const json = await res.json();
    const getBooks = (listName: string): Book[] => {
      const entries = json.data?.[listName];
      if (!Array.isArray(entries)) return [];
      return entries.map((entry: { book: Book }) => entry.book).filter(Boolean);
    };

    return {
      trending: getBooks("popular"),
      bestSellers: getBooks("nyt"),
      weekDates:
        json.week_date && typeof json.week_date === "object"
          ? json.week_date
          : {},
    };
  } catch {
    return { trending: [], bestSellers: [], weekDates: {} };
  }
}

export async function loader() {
  const apiUrl = import.meta.env.VITE_API_URL;
  return safeFetchBestSellers(`${apiUrl}/best-sellers`);
}

function formatWeekDate(weekDate: string | null | undefined): string {
  const match = weekDate?.match(/^(\d{4})-(\d{2})-(\d{2})$/);
  if (!match) return "Data non disponibile";

  const [, parsedYear, parsedMonth, parsedDay] = match;
  const date = new Date(
    Number(parsedYear),
    Number(parsedMonth) - 1,
    Number(parsedDay),
  );
  if (
    date.getFullYear() !== Number(parsedYear) ||
    date.getMonth() !== Number(parsedMonth) - 1 ||
    date.getDate() !== Number(parsedDay)
  ) {
    return "Data non disponibile";
  }

  const day = String(date.getDate()).padStart(2, "0");
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const year = date.getFullYear();
  return `${day}-${month}-${year}`;
}

function BookCard({ book }: { book: Book }) {
  const author = book.authors?.[0]?.name;

  return (
    <Link
      to={`/books/${book.id}`}
      className="group flex min-w-0 items-start gap-3 rounded-lg p-2 transition-colors hover:bg-white/70">
      <div className="h-[72px] w-12 shrink-0 overflow-hidden rounded bg-gray-200">
        {book.cover_url ? (
          <img
            src={book.cover_url}
            alt={book.title}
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
        <p className="line-clamp-2 break-words text-sm font-semibold leading-snug text-gray-900 sm:text-base">
          {book.title}
        </p>
        {author && (
          <p className="mt-1 line-clamp-1 break-words text-sm text-gray-600">
            {author}
          </p>
        )}
      </div>
    </Link>
  );
}

function BookGrid({ books }: { books: Book[] }) {
  if (books.length === 0) {
    return <p className="text-sm text-gray-500">Nessun libro disponibile.</p>;
  }

  return (
    <div className="grid grid-cols-1 gap-2 md:grid-cols-2 md:gap-x-8">
      {books.map((book) => (
        <BookCard key={book.id} book={book} />
      ))}
    </div>
  );
}

export default function Home({ loaderData }: Route.ComponentProps) {
  const { trending, bestSellers, weekDates } = loaderData;

  return (
    <div className="main">
      <div className="px-4 md:px-8 py-6 max-w-7xl mx-auto">
        <section className="mb-10">
          <div className="mb-4">
            <h2 className="text-xl font-medium text-[#285347]">
              I più venduti del momento
            </h2>
            <p className="mt-1 text-sm text-gray-500">
              Ultimo aggiornamento: {formatWeekDate(weekDates.nyt)}
            </p>
          </div>
          <BookGrid books={bestSellers} />
        </section>

        <section>
          <div className="mb-4">
            <h2 className="text-xl font-medium text-[#285347]">
              Letture del momento
            </h2>
            <p className="mt-1 text-sm text-gray-500">
              Ultimo aggiornamento: {formatWeekDate(weekDates.popular)}
            </p>
          </div>
          <BookGrid books={trending} />
        </section>
      </div>
    </div>
  );
}
