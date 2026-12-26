<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class OpenLibraryService
{
    protected string $baseUrl = 'https://openlibrary.org';
    protected string $coversBaseUrl = 'https://covers.openlibrary.org';
    protected int $timeout = 5;

    /**
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $editionCache = [];

    /**
     * Search books on Open Library.
     *
     * @return array<int, array{
     *     title: string,
     *     author_names: array<string>,
     *     first_publish_year: int|null,
     *     cover_id: int|null,
     *     cover_url: string|null,
     *     open_library_key: string|null,
     *     isbn: string|null
     * }>
     */
    public function search(string $query): array
    {
        try {
            $response = Http::timeout($this->timeout)
                ->get("{$this->baseUrl}/search.json", [
                    'q' => $query,
                    'limit' => 10,
                ]);

            if ($response->failed()) {
                Log::warning('OpenLibrary search request failed', [
                    'query' => $query,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return [];
            }

            $docs = $response->json('docs', []);

            return array_map(fn (array $doc): array => $this->mapSearchDoc($doc), $docs);
        } catch (Throwable $e) {
            Log::warning('OpenLibrary search exception', [
                'query' => $query,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Search a book on Open Library by ISBN.
     *
     * @return array{
     *     title: string,
     *     author_names: array<string>,
     *     first_publish_year: int|null,
     *     cover_id: int|null,
     *     cover_url: string|null,
     *     open_library_key: string|null,
     *     isbn: string|null
     * }|null
     */
    public function searchByIsbn(string $isbn): ?array
    {
        try {
            $response = Http::timeout(5)->get("{$this->baseUrl}/search.json", [
                'isbn' => $isbn,
                'limit' => 1,
            ]);

            if ($response->failed()) {
                Log::warning('OpenLibrary ISBN search request failed', [
                    'isbn' => $isbn,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return null;
            }

            $doc = $response->json('docs.0');

            return is_array($doc) ? $this->mapSearchDoc($doc) : null;
        } catch (Throwable $e) {
            Log::warning('OpenLibrary ISBN search exception', [
                'isbn' => $isbn,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Map an Open Library search document to the application's book shape.
     *
     * @param  array<string, mixed>  $doc
     * @return array{
     *     title: string,
     *     author_names: array<string>,
     *     first_publish_year: int|null,
     *     cover_id: int|null,
     *     cover_url: string|null,
     *     open_library_key: string|null,
     *     isbn: string|null
     * }
     */
    private function mapSearchDoc(array $doc): array
    {
        $coverId = isset($doc['cover_i']) ? (int) $doc['cover_i'] : null;
        $isbns = $doc['isbn'] ?? [];
        $firstIsbn = is_array($isbns) && ! empty($isbns) ? (string) $isbns[0] : null;

        return [
            'title' => $doc['title'] ?? '',
            'author_names' => $doc['author_name'] ?? [],
            'first_publish_year' => $doc['first_publish_year'] ?? null,
            'cover_id' => $coverId,
            'cover_url' => $this->getCoverUrl($coverId),
            'open_library_key' => $doc['key'] ?? null,
            'isbn' => $firstIsbn,
        ];
    }

    /**
     * Get trending books from Open Library.
     *
     * @return array<int, array{
     *     title: string,
     *     author_names: array<string>,
     *     cover_id: int|null,
     *     open_library_key: string|null,
     *     first_publish_year: int|null
     * }>
     */
    public function getTrendingBooks(string $period = 'weekly', int $limit = 5): array
    {
        try {
            $response = Http::timeout(8)->get("{$this->baseUrl}/trending/{$period}.json");

            if ($response->failed()) {
                Log::warning('OpenLibrary trending books request failed', [
                    'period' => $period,
                    'limit' => $limit,
                    'status' => $response->status(),
                ]);

                return [];
            }

            $works = array_slice($response->json('works', []), 0, $limit);

            return array_map(function (array $work): array {
                return [
                    'title' => $work['title'] ?? '',
                    'author_names' => is_array($work['author_name'] ?? null) ? $work['author_name'] : [],
                    'cover_id' => isset($work['cover_i']) ? (int) $work['cover_i'] : null,
                    'open_library_key' => $work['key'] ?? null,
                    'first_publish_year' => isset($work['first_publish_year']) ? (int) $work['first_publish_year'] : null,
                ];
            }, $works);
        } catch (Throwable $e) {
            Log::warning('OpenLibrary trending books exception', [
                'period' => $period,
                'limit' => $limit,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Build cover image URL from cover ID.
     */
    public function getCoverUrl(?int $coverId, string $size = 'M'): ?string
    {
        if ($coverId === null) {
            return null;
        }

        return "{$this->coversBaseUrl}/b/id/{$coverId}-{$size}.jpg";
    }

    /**
     * Get work details from Open Library by key (e.g. /works/OL12345W).
     *
     * @return array{description: string|null, subjects: array<string>}|null
     */
    public function getWorkDetails(string $openLibraryKey): ?array
    {
        try {
            $key = '/'.ltrim($openLibraryKey, '/');
            $url = "{$this->baseUrl}{$key}.json";

            $response = Http::timeout($this->timeout)->get($url);

            if ($response->failed()) {
                Log::warning('OpenLibrary getWorkDetails request failed', [
                    'key' => $openLibraryKey,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $data = $response->json();

            // Description can be a string or an object with 'value' key
            // Description can be a string or an object with 'value' key
            $rawDescription = $data['description'] ?? null;
            $description = null;
            if (is_string($rawDescription)) {
                $description = $rawDescription;
            } elseif (is_array($rawDescription) && isset($rawDescription['value'])) {
                $description = (string) $rawDescription['value'];
            }

            if ($description !== null) {
                $description = $this->cleanDescription($description);
            }

            $subjects = $data['subjects'] ?? [];

            return [
                'description' => $description,
                'subjects' => is_array($subjects) ? $subjects : [],
            ];
        } catch (Throwable $e) {
            Log::warning('OpenLibrary getWorkDetails exception', [
                'key' => $openLibraryKey,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
 * Clean up Open Library description markdown noise (source links, "see also" sections).
 */
    private function cleanDescription(string $text): string
    {
        // Cut everything after a "---" separator (OL appends "see also"/edition links there)
        $text = preg_split('/\n\s*-{3,}\s*\n/', $text)[0];

        // Remove parenthetical citations that wrap a markdown link, e.g. "(source)" or "([source](url))"
        $text = preg_replace('/\(\s*\[[^\]]+\]\([^)]+\)\s*\)/', '', $text);

        // Convert any remaining markdown links [label](url) to just the label text
        $text = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $text);

        // Remove leftover bare markdown reference links like [1]: http://...
        $text = preg_replace('/^\s*\[\d+\]:\s*\S+\s*$/m', '', $text);

        // Strip markdown bold/italic markers, keep the text inside
        $text = preg_replace('/\*\*(.+?)\*\*/', '$1', $text);
        $text = preg_replace('/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)/', '$1', $text);

        // Collapse extra blank lines/spaces left behind by the removals above
        $text = preg_replace('/[ \t]+/', ' ', $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }


    /**
     * Get the earliest publication date from editions.
     */
    public function getEarliestPublishDate(string $openLibraryKey): ?string
    {
        $earliest = null;

        foreach ($this->getWorkEditions($openLibraryKey) as $entry) {
            $rawDate = $entry['publish_date'] ?? null;
            if (! is_string($rawDate) || trim($rawDate) === '') {
                continue;
            }

            $trimmed = trim($rawDate);

            try {
                $parsed = Carbon::parse($trimmed)->startOfDay();
            } catch (Throwable) {
                if (preg_match('/\b(\d{4})\b/', $trimmed, $matches)) {
                    try {
                        $parsed = Carbon::createFromDate((int) $matches[1], 1, 1)->startOfDay();
                    } catch (Throwable) {
                        continue;
                    }
                } else {
                    continue;
                }
            }

            if ($parsed->year >= 1000 && $parsed->year <= 2100) {
                if ($earliest === null || $parsed->lt($earliest)) {
                    $earliest = $parsed;
                }
            }
        }

        return $earliest ? $earliest->format('Y-m-d') : null;
    }

    /**
     * Get a real Italian edition linked to an Open Library work.
     *
     * @return array{title: string, description: string|null, isbn: string|null}|null
     */
    public function getItalianEdition(string $openLibraryKey): ?array
    {
        $bestEdition = null;
        $bestScore = -1;

        foreach ($this->getWorkEditions($openLibraryKey) as $entry) {
            $languages = $entry['languages'] ?? [];
            $isItalian = is_array($languages) && collect($languages)->contains(
                fn ($language): bool => is_array($language)
                    && in_array($language['key'] ?? null, ['/languages/ita', 'ita'], true)
            );
            $title = $entry['title'] ?? null;

            if (! $isItalian || ! is_string($title) || trim($title) === '') {
                continue;
            }

            $rawDescription = $entry['description'] ?? null;
            $description = is_string($rawDescription)
                ? $rawDescription
                : (is_array($rawDescription) && is_string($rawDescription['value'] ?? null)
                    ? $rawDescription['value']
                    : null);
            $description = $description !== null ? $this->cleanDescription($description) : null;
            $description = $description !== '' ? $description : null;
            $isbn = $this->firstValidIsbn($entry['isbn_13'] ?? [], 13)
                ?? $this->firstValidIsbn($entry['isbn_10'] ?? [], 10);
            $score = ($description !== null ? 2 : 0) + ($isbn !== null ? 1 : 0);

            if ($score <= $bestScore) {
                continue;
            }

            $bestScore = $score;
            $bestEdition = [
                'title' => trim($title),
                'description' => $description,
                'isbn' => $isbn,
            ];
        }

        return $bestEdition;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getWorkEditions(string $openLibraryKey): array
    {
        $key = '/'.ltrim($openLibraryKey, '/');

        if (array_key_exists($key, $this->editionCache)) {
            return $this->editionCache[$key];
        }

        try {
            $response = Http::timeout($this->timeout)->get("{$this->baseUrl}{$key}/editions.json", [
                'limit' => 100,
            ]);

            if ($response->failed()) {
                Log::warning('OpenLibrary editions request failed', [
                    'key' => $openLibraryKey,
                    'status' => $response->status(),
                ]);

                return $this->editionCache[$key] = [];
            }

            $entries = $response->json('entries', []);

            return $this->editionCache[$key] = is_array($entries)
                ? array_values(array_filter($entries, 'is_array'))
                : [];
        } catch (Throwable $e) {
            Log::warning('OpenLibrary editions request exception', [
                'key' => $openLibraryKey,
                'error' => $e->getMessage(),
            ]);

            return $this->editionCache[$key] = [];
        }
    }

    /**
     * @param  mixed  $isbns
     */
    private function firstValidIsbn(mixed $isbns, int $length): ?string
    {
        if (! is_array($isbns)) {
            return null;
        }

        foreach ($isbns as $isbn) {
            $cleaned = preg_replace('/[^0-9X]/i', '', (string) $isbn);

            if (is_string($cleaned) && strlen($cleaned) === $length) {
                return strtoupper($cleaned);
            }
        }

        return null;
    }
}
