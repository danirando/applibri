<?php

namespace App\Http\Controllers;

use App\Http\Resources\BookResource;
use App\Jobs\ImportBookFromGoogleBooks;
use App\Jobs\ImportBookFromOpenLibrary;
use App\Models\Author;
use App\Models\Book;
use App\Services\GoogleBooksService;
use App\Services\OpenLibraryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class BookController extends Controller
{
    /**
     * Suggest external books without dispatching import jobs.
     */
    public function suggestions(
        Request $request,
        OpenLibraryService $openLibraryService,
        GoogleBooksService $googleBooksService
    ): JsonResponse {
        $query = trim((string) $request->query('q', ''));

        if (mb_strlen($query) < 2) {
            return response()->json([
                'message' => 'Il parametro di ricerca "q" deve contenere almeno 2 caratteri.',
                'errors' => [
                    'q' => ['Il parametro "q" deve contenere almeno 2 caratteri.'],
                ],
            ], 422);
        }

        $suggestions = Cache::remember(
            'book-suggestions:'.sha1(mb_strtolower($query)),
            now()->addSeconds(60),
            function () use ($query, $openLibraryService, $googleBooksService): array {
                $books = $googleBooksService->searchItalianBooks($query);
                if ($books === []) {
                    $books = $openLibraryService->search($query);
                }

                return array_map(
                    fn (array $book): array => [
                        'title' => $book['title'],
                        'author_names' => $book['author_names'] ?? [],
                    ],
                    array_slice($books, 0, 6)
                );
            }
        );

        return response()->json(['suggestions' => $suggestions]);
    }

    /**
     * Search books in local database, and fetch from Open Library if few results are found.
     */
    public function search(
        Request $request,
        OpenLibraryService $openLibraryService,
        GoogleBooksService $googleBooksService
    ): JsonResponse {
        $query = trim((string) $request->query('q', ''));

        if ($query === '') {
            return response()->json([
                'message' => 'Il parametro di ricerca "q" è obbligatorio.',
                'errors' => [
                    'q' => ['Il parametro "q" non può essere vuoto.'],
                ],
            ], 422);
        }

        $queryTokens = $this->searchTokens($query);
        $matchingAuthorIds = $this->matchingAuthorIds($query);
        $localBooks = Book::with(['authors', 'genres'])
            ->where(function ($q) use ($query, $queryTokens, $matchingAuthorIds) {
                if ($queryTokens === []) {
                    $q->where('title', 'like', "%{$query}%")
                        ->orWhere('subtitle', 'like', "%{$query}%")
                        ->orWhereHas('authors', function ($authorQuery) use ($query) {
                            $authorQuery->where('name', 'like', "%{$query}%");
                        });
                } else {
                    foreach ($queryTokens as $token) {
                        $q->where(function ($tokenQuery) use ($token) {
                            $tokenQuery->where('title', 'like', "%{$token}%")
                                ->orWhere('subtitle', 'like', "%{$token}%")
                                ->orWhereHas('authors', function ($authorQuery) use ($token) {
                                    $authorQuery->where('name', 'like', "%{$token}%");
                                });
                        });
                    }
                }

                if ($matchingAuthorIds !== []) {
                    $q->orWhereHas(
                        'authors',
                        fn ($authorQuery) => $authorQuery->whereIn('authors.id', $matchingAuthorIds)
                    );
                }
            })
            ->paginate(15);

        $externalResults = [];

        $googleResults = Cache::remember(
            'google-books-search:'.sha1(mb_strtolower($query)),
            now()->addSeconds(60),
            fn (): array => $googleBooksService->searchItalianBooks($query)
        );
        $isGoogleSearch = $googleResults !== [];
        $searchResults = $isGoogleSearch
            ? $googleResults
            : Cache::remember(
                'open-library-search:'.sha1(mb_strtolower($query)),
                now()->addSeconds(60),
                fn (): array => $openLibraryService->search($query)
            );

        if (! $isGoogleSearch) {
            $searchResults = array_values(array_filter(
                $searchResults,
                fn (array $result): bool => $googleBooksService->matchesBookSearchQuery(
                    $query,
                    $result['title'],
                    $result['author_names'] ?? []
                )
            ));
        }

        $workerActive = Cache::has('books-import-worker-heartbeat');
        $importError = null;

        if ($searchResults !== []) {
            $keys = array_filter(array_map(
                fn (array $result): ?string => $isGoogleSearch
                    ? 'google_books:'.$result['google_books_id']
                    : ($result['open_library_key'] ?? null),
                $searchResults
            ));
            $isbn13s = array_filter(array_column($searchResults, 'isbn_13'));
            $isbn10s = array_filter(array_column($searchResults, 'isbn_10'));
            $existingBooks = Book::query()
                ->whereIn('external_id', $keys)
                ->orWhereIn('isbn_13', $isbn13s)
                ->orWhereIn('isbn_10', $isbn10s)
                ->get();

            foreach ($searchResults as $result) {
                $key = $isGoogleSearch
                    ? 'google_books:'.$result['google_books_id']
                    : ($result['open_library_key'] ?? null);
                $isbn13 = $result['isbn_13'] ?? null;
                $isbn10 = $result['isbn_10'] ?? null;
                $existingBook = $existingBooks->first(
                    fn (Book $book): bool => ($key !== null && $book->external_id === $key)
                        || ($isbn13 !== null && $book->isbn_13 === $isbn13)
                        || ($isbn10 !== null && $book->isbn_10 === $isbn10)
                );
                $dispatchCacheKey = $key ? 'book-import-dispatched:'.sha1($key) : null;
                $recentlyDispatched = $dispatchCacheKey !== null && Cache::has($dispatchCacheKey);
                $needsImport = ! $existingBook
                    || $existingBook->language !== 'it'
                    || (! $isGoogleSearch && $existingBook->description_language !== 'it')
                    || ($isGoogleSearch && $existingBook->title !== $result['title'])
                    || (
                        ($result['description'] ?? null) !== null
                        && $existingBook->description_language !== 'it'
                    );

                if ($needsImport && $key !== null) {
                    if (! $workerActive) {
                        $importError = 'queue_worker_inactive';
                    } elseif (! $recentlyDispatched) {
                        $this->dispatchImport($result, $key, $isGoogleSearch);
                        Cache::put($dispatchCacheKey, true, now()->addSeconds(60));
                    }
                }

                if ($existingBook) {
                    continue;
                }

                $externalResults[] = [
                    'title' => $result['title'],
                    'author_names' => $result['author_names'],
                    'cover_url' => $result['cover_url'],
                    'open_library_key' => $key,
                    'importing' => $key !== null && $workerActive,
                ];
            }
        }

        return response()->json([
            'local' => BookResource::collection($localBooks)->response()->getData(true),
            'external' => $externalResults,
            'import_error' => $importError,
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function dispatchImport(array $result, string $key, bool $isGoogleSearch): void
    {
        if ($isGoogleSearch) {
            ImportBookFromGoogleBooks::dispatch(
                $result['google_books_id'],
                $result['title'],
                $result['author_names'],
                $result['description'],
                $result['cover_url'],
                $result['isbn_13'],
                $result['isbn_10']
            );

            return;
        }

        ImportBookFromOpenLibrary::dispatch(
            $key,
            $result['title'],
            $result['author_names'],
            $result['cover_id'],
            $result['isbn']
        );
    }

    /**
     * Match author names despite accents when the database collation does not.
     *
     * @return array<int, int>
     */
    private function matchingAuthorIds(string $query): array
    {
        $tokens = $this->searchTokens($query);
        $lookupToken = collect($tokens)
            ->filter(fn (string $token): bool => strlen($token) >= 2)
            ->sortByDesc(fn (string $token): int => strlen($token))
            ->first();

        if ($tokens === [] || ! is_string($lookupToken)) {
            return [];
        }

        return Author::query()
            ->where('name', 'like', "%{$lookupToken}%")
            ->get(['id', 'name'])
            ->filter(function (Author $author) use ($tokens): bool {
                $normalizedName = $this->normalizeSearchText($author->name);

                foreach ($tokens as $token) {
                    if ($token !== '' && ! str_contains($normalizedName, $token)) {
                        return false;
                    }
                }

                return true;
            })
            ->modelKeys();
    }

    /**
     * @return array<int, string>
     */
    private function searchTokens(string $query): array
    {
        $tokens = preg_split('/[^a-z0-9]+/', mb_strtolower(Str::ascii($query))) ?: [];

        return array_values(array_filter($tokens, fn (string $token): bool => $token !== ''));
    }

    private function normalizeSearchText(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower(Str::ascii($value))) ?? '';
    }

    /**
     * Display the specified book.
     */
    public function show(int|string $id): BookResource
    {
        $book = Book::with(['authors', 'genres'])->findOrFail($id);

        return new BookResource($book);
    }

    /**
     * Get the latest published books.
     */
    public function latest(): AnonymousResourceCollection
    {
        $books = Book::with('authors')
            ->orderByDesc('published_date')
            ->paginate(20);

        return BookResource::collection($books);
    }
}
