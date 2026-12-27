<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class GoogleBooksService
{
    private const API_URL = 'https://www.googleapis.com/books/v1/volumes';

    private const TITLE_STOP_WORDS = [
        'a', 'an', 'and', 'at', 'con', 'da', 'de', 'del', 'della', 'di', 'du', 'e', 'el', 'en',
        'et', 'for', 'from', 'il', 'in', 'la', 'le', 'les', 'lo', 'los', 'of', 'on', 'per', 'sur',
        'l', 'sul', 'sulla', 'sulle', 'sullo', 'sui', 'sugli', 'the', 'to', 'un', 'una', 'uno', 'y',
    ];

    /**
     * Find an Italian description for a book, preferring its ISBN.
     *
     * @param  array<int, string>  $authorNames
     */
    public function getItalianDescription(?string $isbn, string $title, array $authorNames): ?string
    {
        return $this->getItalianEdition($isbn, $title, $authorNames)['description'] ?? null;
    }

    /**
     * Search actual Italian Google Books volumes, filtering out non-Italian API results.
     *
     * @return array<int, array{
     *     google_books_id: string,
     *     title: string,
     *     author_names: array<int, string>,
     *     description: string|null,
     *     cover_url: string|null,
     *     isbn_13: string|null,
     *     isbn_10: string|null
     * }>
     */
    public function searchItalianBooks(string $query): array
    {
        $apiKey = config('services.google_books.api_key');

        if (! is_string($apiKey) || trim($apiKey) === '') {
            Log::warning('Google Books API key is not configured');

            return [];
        }

        $items = $this->search([
            'q' => $query,
            'langRestrict' => 'it',
            'maxResults' => 20,
            'key' => $apiKey,
        ]);

        if ($items === null) {
            return [];
        }

        $authorSearch = $this->isAuthorSearch($items, $query);
        $books = [];
        $seen = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $volumeInfo = $item['volumeInfo'] ?? null;
            $edition = $this->mapItalianEdition($item);
            $id = $item['id'] ?? null;
            $authors = $volumeInfo['authors'] ?? [];

            if (
                $edition === null
                || ! is_array($volumeInfo)
                || ! is_string($id)
                || ! is_array($authors)
                || $authors === []
            ) {
                continue;
            }

            if ($authorSearch) {
                if (! $this->queryMatchesAuthors($query, $authors)) {
                    continue;
                }
            } elseif (! $this->matchesBookSearchQuery($query, $edition['title'], $authors)) {
                continue;
            }

            $isbn13 = $this->isbnFromIdentifiers($volumeInfo['industryIdentifiers'] ?? [], 'ISBN_13', 13);
            $isbn10 = $this->isbnFromIdentifiers($volumeInfo['industryIdentifiers'] ?? [], 'ISBN_10', 10);
            $dedupeKey = $isbn13 ?? $isbn10 ?? $id;

            if (isset($seen[$dedupeKey])) {
                continue;
            }

            $seen[$dedupeKey] = true;
            $thumbnail = $volumeInfo['imageLinks']['thumbnail'] ?? null;

            $books[] = [
                'google_books_id' => $id,
                'title' => $edition['title'],
                'author_names' => array_values(array_filter($authors, 'is_string')),
                'description' => $edition['description'],
                'cover_url' => is_string($thumbnail) ? preg_replace('/^http:/', 'https:', $thumbnail) : null,
                'isbn_13' => $isbn13,
                'isbn_10' => $isbn10,
            ];
        }

        return $books;
    }

    /**
     * Find the matching Italian edition and its original Italian metadata.
     *
     * @param  array<int, string>  $authorNames
     * @return array{title: string, description: string|null, language: 'it'}|null
     */
    public function getItalianEdition(?string $isbn, string $title, array $authorNames): ?array
    {
        $apiKey = config('services.google_books.api_key');

        if (! is_string($apiKey) || trim($apiKey) === '') {
            Log::warning('Google Books API key is not configured');

            return null;
        }

        if ($isbn !== null && trim($isbn) !== '') {
            $items = $this->search([
                'q' => 'isbn:'.preg_replace('/[^0-9X]/i', '', $isbn),
                'maxResults' => 1,
                'key' => $apiKey,
            ]);

            if ($items === null) {
                return null;
            }

            foreach ($items as $item) {
                $edition = is_array($item) ? $this->mapItalianEdition($item) : null;

                if ($edition !== null) {
                    if ($edition['description'] !== null) {
                        return $edition;
                    }

                    $isbnEdition = $edition;
                    break;
                }
            }
        }

        $individualAuthors = $this->individualAuthorNames($authorNames);
        $author = $individualAuthors[0] ?? null;

        if (trim($title) === '' || $author === null) {
            return $isbnEdition ?? null;
        }

        $textEdition = null;
        $titleSearchSucceeded = false;

        foreach ($this->titleSearchVariants($title) as $searchTitle) {
            $items = $this->search([
                'q' => "intitle:{$searchTitle} inauthor:{$author}",
                'langRestrict' => 'it',
                'maxResults' => 10,
                'key' => $apiKey,
            ]);

            if ($items === null) {
                continue;
            }

            $titleSearchSucceeded = true;
            $candidate = $this->bestItalianMatch($items, $title, $authorNames);

            if ($candidate !== null && $candidate['description'] !== null) {
                return $candidate;
            }

            $textEdition ??= $candidate;
        }

        if (! $titleSearchSucceeded) {
            return $textEdition ?? $isbnEdition ?? null;
        }

        if (
            $textEdition !== null
            && $textEdition['description'] === null
            && $this->normalize($textEdition['title']) !== $this->normalize($title)
        ) {
            $translatedItems = $this->search([
                'q' => "intitle:{$textEdition['title']} inauthor:{$author}",
                'langRestrict' => 'it',
                'maxResults' => 10,
                'key' => $apiKey,
            ]);

            if ($translatedItems === null) {
                return $textEdition;
            }

            $translatedEdition = $this->bestItalianMatch(
                $translatedItems,
                $textEdition['title'],
                $authorNames
            );

            if ($translatedEdition !== null && $translatedEdition['description'] !== null) {
                return $translatedEdition;
            }

            $textEdition = $translatedEdition ?? $textEdition;
        }

        $authorItems = $this->search([
            'q' => "inauthor:{$author}",
            'langRestrict' => 'it',
            'maxResults' => 40,
            'key' => $apiKey,
        ]);

        if ($authorItems !== null) {
            $authorEdition = $this->bestItalianMatch($authorItems, $title, $authorNames);

            if ($authorEdition !== null && $authorEdition['description'] !== null) {
                return $authorEdition;
            }

            $textEdition ??= $authorEdition;
        }

        return $textEdition ?? $isbnEdition ?? null;
    }

    /**
     * @return array<int, string>
     */
    private function titleSearchVariants(string $title): array
    {
        $baseTitle = preg_replace(
            '/\s*\([^)]*\b(?:edition|edizione)\b[^)]*\)\s*$/iu',
            '',
            trim($title)
        );
        $variants = [trim($title)];

        if (is_string($baseTitle) && trim($baseTitle) !== '' && trim($baseTitle) !== trim($title)) {
            $variants[] = trim($baseTitle);
        }

        return array_values(array_unique($variants));
    }

    /**
     * @param  array<int, string>  $authorNames
     * @return array<int, string>
     */
    private function individualAuthorNames(array $authorNames): array
    {
        $individualAuthors = [];

        foreach ($authorNames as $authorName) {
            foreach (preg_split('/\s*(?:&|;|\band\b|\be\b)\s*/iu', trim($authorName)) ?: [] as $name) {
                if ($name !== '') {
                    $individualAuthors[] = $name;
                }
            }
        }

        return array_values(array_unique($individualAuthors));
    }

    /**
     * @param  array<string, int|string>  $parameters
     * @return array<int, array<string, mixed>>|null
     */
    private function search(array $parameters): ?array
    {
        try {
            $response = Http::timeout(3)->get(self::API_URL, $parameters);

            if ($response->status() === 429) {
                Log::warning('Google Books request was rate limited', [
                    'query' => $parameters['q'],
                ]);

                return null;
            }

            if ($response->failed()) {
                Log::warning('Google Books request failed', [
                    'query' => $parameters['q'],
                    'status' => $response->status(),
                ]);

                return null;
            }

            $items = $response->json('items', []);

            return is_array($items) ? $items : [];
        } catch (Throwable $exception) {
            Log::warning('Google Books request exception', [
                'query' => $parameters['q'],
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function mapItalianEdition(array $item): ?array
    {
        $volumeInfo = $item['volumeInfo'] ?? null;

        if (! is_array($volumeInfo) || ($volumeInfo['language'] ?? null) !== 'it') {
            return null;
        }

        $title = $volumeInfo['title'] ?? null;

        if (! is_string($title) || trim($title) === '') {
            return null;
        }

        $description = $volumeInfo['description'] ?? null;

        return [
            'title' => trim($title),
            'description' => is_string($description) ? $this->cleanDescription($description) : null,
            'language' => 'it',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, string>  $authorNames
     * @return array{title: string, description: string|null, language: 'it'}|null
     */
    private function bestItalianMatch(array $items, string $title, array $authorNames): ?array
    {
        $best = null;
        $bestScore = 0.0;
        $ambiguous = false;

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $volumeInfo = $item['volumeInfo'] ?? null;
            $edition = $this->mapItalianEdition($item);

            if (
                $edition === null
                || ! is_array($volumeInfo)
                || ! $this->authorsMatch($volumeInfo['authors'] ?? [], $authorNames)
            ) {
                continue;
            }

            $score = $this->titleSimilarity($title, $edition['title']);

            if ($score === null) {
                continue;
            }

            if ($score > $bestScore) {
                $best = $edition;
                $bestScore = $score;
                $ambiguous = false;
            } elseif ($score === $bestScore && $best !== null) {
                if ($this->normalize($edition['title']) !== $this->normalize($best['title'])) {
                    $ambiguous = true;
                } elseif ($best['description'] === null && $edition['description'] !== null) {
                    $best = $edition;
                }
            }
        }

        return $ambiguous ? null : $best;
    }

    public function titleSimilarity(string $sourceTitle, string $candidateTitle): ?float
    {
        if ($this->normalize($sourceTitle) === $this->normalize($candidateTitle)) {
            return 1.0;
        }

        $sourceTokens = $this->titleTokens($sourceTitle);
        $candidateTokens = $this->titleTokens($candidateTitle);

        if ($sourceTokens === [] || $candidateTokens === []) {
            return null;
        }

        $sharedTokens = array_values(array_intersect($sourceTokens, $candidateTokens));
        $sharedCount = count($sharedTokens);
        $score = $sharedCount / min(count($sourceTokens), count($candidateTokens));

        if ($sharedCount >= 2 && $score >= 0.5) {
            return $score;
        }

        if ($sharedCount === 1 && (strlen($sharedTokens[0]) >= 6 || ctype_digit($sharedTokens[0]))) {
            return $score;
        }

        return null;
    }

    /**
     * Match combined title and author queries without accepting a shared title token alone.
     *
     * @param  array<int, mixed>  $authors
     */
    public function matchesBookSearchQuery(string $query, string $title, array $authors): bool
    {
        $queryTokens = $this->titleTokens($query);
        $authorTokens = [];

        foreach ($authors as $author) {
            if (is_string($author)) {
                $authorTokens = array_merge($authorTokens, $this->titleTokens($author));
            }
        }

        if (array_intersect($queryTokens, $authorTokens) !== []) {
            return array_diff(
                $queryTokens,
                array_merge($this->titleTokens($title), $authorTokens)
            ) === [];
        }

        return $this->titleSimilarity($query, $title) !== null;
    }

    /**
     * @return array<int, string>
     */
    private function titleTokens(string $title): array
    {
        $normalized = mb_strtolower(Str::ascii($title));
        $tokens = preg_split('/[^a-z0-9]+/', $normalized) ?: [];

        return array_values(array_unique(array_filter(
            $tokens,
            fn (string $token): bool => $token !== ''
                && ! in_array($token, self::TITLE_STOP_WORDS, true)
        )));
    }

    private function cleanDescription(string $description): ?string
    {
        if (trim($description) === '') {
            return null;
        }

        $description = html_entity_decode($description, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $description = preg_replace('/<br\s*\/?>|<\/(?:p|div|li|h[1-6])\s*>/i', "\n", $description);
        $description = strip_tags($description);
        $description = html_entity_decode($description, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $description = preg_replace('/\s+/u', ' ', $description);
        $description = trim($description ?? '');

        return $description !== '' ? $description : null;
    }

    /**
     * @param  array<int, string>  $authorNames
     */
    private function authorsMatch(mixed $googleAuthors, array $authorNames): bool
    {
        if (! is_array($googleAuthors)) {
            return false;
        }

        $expectedAuthors = array_filter(array_map(
            fn ($author): string => is_string($author) ? $this->normalize($author) : '',
            $this->individualAuthorNames($authorNames)
        ));

        foreach ($googleAuthors as $googleAuthor) {
            if (is_string($googleAuthor) && in_array($this->normalize($googleAuthor), $expectedAuthors, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function isAuthorSearch(array $items, string $query): bool
    {
        foreach ($items as $item) {
            $authors = is_array($item) ? ($item['volumeInfo']['authors'] ?? []) : [];

            if (is_array($authors) && $this->queryMatchesAuthors($query, $authors)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, mixed>  $authors
     */
    private function queryMatchesAuthors(string $query, array $authors): bool
    {
        $queryTokens = $this->titleTokens($query);

        if ($queryTokens === []) {
            return false;
        }

        $authorTokens = [];

        foreach ($authors as $author) {
            if (is_string($author)) {
                $authorTokens = array_merge($authorTokens, $this->titleTokens($author));
            }
        }

        return array_diff($queryTokens, $authorTokens) === [];
    }

    private function isbnFromIdentifiers(mixed $identifiers, string $type, int $length): ?string
    {
        if (! is_array($identifiers)) {
            return null;
        }

        foreach ($identifiers as $identifier) {
            if (! is_array($identifier) || ($identifier['type'] ?? null) !== $type) {
                continue;
            }

            $isbn = preg_replace('/[^0-9X]/i', '', (string) ($identifier['identifier'] ?? ''));

            if (is_string($isbn) && strlen($isbn) === $length) {
                return strtoupper($isbn);
            }
        }

        return null;
    }

    private function normalize(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower(Str::ascii($value))) ?? '';
    }
}
