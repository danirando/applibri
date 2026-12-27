<?php

namespace Tests\Feature;

use App\Services\AppleBooksService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class AppleBooksServiceTest extends TestCase
{
    public function test_it_retries_and_only_maps_the_first_six_feed_results(): void
    {
        $feedUrl = 'https://example.test/apple-books.json';
        config(['services.apple_books.feed_url' => $feedUrl]);

        $results = [];
        for ($index = 1; $index <= 8; $index++) {
            $results[] = [
                'id' => 'apple-'.$index,
                'name' => 'Libro '.$index,
                'artistName' => 'Autore '.$index,
                'artworkUrl100' => 'https://example.test/covers/'.$index.'.jpg',
                'url' => 'https://books.apple.com/book/'.$index,
            ];
        }

        Http::fake([
            $feedUrl => Http::sequence()
                ->push(['error' => 'temporarily unavailable'], 503)
                ->push(['feed' => ['results' => $results]], 200),
        ]);

        $books = app(AppleBooksService::class)->getTopPaidBooks();

        $this->assertNotNull($books);
        $this->assertCount(6, $books);
        $this->assertSame('apple-1', $books[0]['id']);
        $this->assertSame('Libro 6', $books[5]['title']);
        $this->assertSame('Autore 6', $books[5]['author']);
        $this->assertSame('https://example.test/covers/6.jpg', $books[5]['cover_url']);
        $this->assertSame('https://books.apple.com/book/6', $books[5]['url']);
        $this->assertSame(6, $books[5]['rank']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => $request->url() === $feedUrl);
    }

    public function test_it_logs_and_returns_null_when_the_feed_is_empty(): void
    {
        $feedUrl = 'https://example.test/apple-books.json';
        config(['services.apple_books.feed_url' => $feedUrl]);
        Http::fake([
            $feedUrl => Http::response(['feed' => ['results' => []]], 200),
        ]);

        Log::shouldReceive('error')
            ->once()
            ->with('Apple Books feed contains no valid book results');

        $this->assertNull(app(AppleBooksService::class)->getTopPaidBooks());
    }

    public function test_it_logs_and_returns_null_when_all_feed_requests_fail(): void
    {
        $feedUrl = 'https://example.test/apple-books.json';
        config(['services.apple_books.feed_url' => $feedUrl]);
        Http::fake([
            $feedUrl => Http::sequence()
                ->push([], 503)
                ->push([], 503)
                ->push([], 503),
        ]);

        Log::shouldReceive('error')
            ->once()
            ->with('Apple Books feed request failed', ['status' => 503]);

        $this->assertNull(app(AppleBooksService::class)->getTopPaidBooks());
        Http::assertSentCount(3);
    }
}
