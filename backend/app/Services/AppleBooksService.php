<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AppleBooksService
{
    /**
     * @return array<int, array{
     *     id: string,
     *     title: string,
     *     author: string,
     *     cover_url: string|null,
     *     url: string|null,
     *     rank: int
     * }>|null
     */
    public function getTopPaidBooks(): ?array
    {
        try {
            $response = Http::timeout(8)
                ->retry(3, 250)
                ->get(config('services.apple_books.feed_url'));
        } catch (RequestException $exception) {
            Log::error('Apple Books feed request failed', [
                'status' => $exception->response->status(),
            ]);

            return null;
        } catch (ConnectionException $exception) {
            Log::error('Apple Books feed request failed', [
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if ($response->failed()) {
            Log::error('Apple Books feed request failed', [
                'status' => $response->status(),
            ]);

            return null;
        }

        $feedResults = $response->json('feed.results');

        if (! is_array($feedResults)) {
            Log::error('Apple Books feed response has no results array');

            return null;
        }

        $books = [];
        $seenIds = [];

        foreach (array_slice($feedResults, 0, 6) as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $id = $item['id'] ?? null;
            $title = $item['name'] ?? null;
            $author = $item['artistName'] ?? null;

            if (
                (! is_string($id) && ! is_int($id))
                || ! is_string($title)
                || ! is_string($author)
                || trim((string) $id) === ''
                || trim($title) === ''
                || trim($author) === ''
            ) {
                continue;
            }

            $id = trim((string) $id);
            if (isset($seenIds[$id])) {
                continue;
            }
            $seenIds[$id] = true;

            $books[] = [
                'id' => $id,
                'title' => trim($title),
                'author' => trim($author),
                'cover_url' => $this->optionalString($item['artworkUrl100'] ?? null),
                'url' => $this->optionalString($item['url'] ?? null),
                'rank' => $index + 1,
            ];
        }

        if ($books === []) {
            Log::error('Apple Books feed contains no valid book results');

            return null;
        }

        return $books;
    }

    private function optionalString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }
}
