<?php

namespace Tests\Feature;

use App\Models\Author;
use App\Models\BestSeller;
use App\Models\Book;
use App\Services\AppleBooksService;
use App\Services\GoogleBooksService;
use App\Services\OpenLibraryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class BestSellerSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_popular_sync_is_idempotent_for_a_book_and_date(): void
    {
        $book = $this->createItalianBook('/works/OL123W');
        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldReceive('getTrendingBooks')
            ->twice()
            ->with('weekly', 6)
            ->andReturn([[
                'title' => 'Titolo',
                'author_names' => ['Autore'],
                'cover_id' => null,
                'open_library_key' => '/works/OL123W',
                'first_publish_year' => 2020,
            ]]);
        $this->app->instance(OpenLibraryService::class, $openLibraryService);

        $googleBooksService = Mockery::mock(GoogleBooksService::class);
        $googleBooksService->shouldNotReceive('getItalianEdition');
        $this->app->instance(GoogleBooksService::class, $googleBooksService);

        $this->artisan('books:sync-popular')->assertExitCode(0);
        $this->artisan('books:sync-popular')->assertExitCode(0);

        $this->assertSame(
            1,
            BestSeller::query()
                ->where('book_id', $book->id)
                ->where('list_name', 'popular')
                ->whereDate('week_date', today())
                ->count()
        );
    }

    public function test_apple_sync_matches_normalized_local_books_and_replaces_only_its_list(): void
    {
        $localBook = Book::create([
            'title' => 'L’été (in città)',
            'source' => 'open_library',
        ]);
        $author = Author::create(['name' => 'Áutore Uno']);
        $localBook->authors()->attach($author->id);

        $oldAppleBook = $this->createItalianBook(externalId: 'apple_books:old');
        BestSeller::create([
            'book_id' => $oldAppleBook->id,
            'list_name' => 'apple-it-ebooks',
            'rank' => 6,
            'week_date' => today()->subDay(),
        ]);

        $popularBook = $this->createItalianBook(externalId: '/works/OLPOPULARW');
        BestSeller::create([
            'book_id' => $popularBook->id,
            'list_name' => 'popular',
            'rank' => 1,
            'week_date' => today(),
        ]);

        $feedBooks = [
            [
                'id' => 'apple-existing',
                'title' => "L'ETE in Citta",
                'author' => 'Autore Uno',
                'cover_url' => 'https://example.test/apple-cover.jpg',
                'url' => 'https://books.apple.com/book/existing',
                'rank' => 1,
            ],
            [
                'id' => 'apple-new',
                'title' => 'Libro nuovo',
                'author' => 'Nuovo Autore',
                'cover_url' => 'https://example.test/new-cover.jpg',
                'url' => 'https://books.apple.com/book/new',
                'rank' => 2,
            ],
        ];

        $appleBooksService = Mockery::mock(AppleBooksService::class);
        $appleBooksService->shouldReceive('getTopPaidBooks')
            ->twice()
            ->andReturn($feedBooks);
        $this->app->instance(AppleBooksService::class, $appleBooksService);

        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldReceive('search')
            ->once()
            ->with('Libro nuovo Nuovo Autore')
            ->andReturn([]);
        $this->app->instance(OpenLibraryService::class, $openLibraryService);

        $googleBooksService = Mockery::mock(GoogleBooksService::class);
        $googleBooksService->shouldNotReceive('getItalianEdition');
        $googleBooksService->shouldReceive('getItalianDescription')
            ->twice()
            ->andReturn('Trama recuperata da Google Books');
        $this->app->instance(GoogleBooksService::class, $googleBooksService);

        $this->artisan('books:sync-newest')->assertExitCode(0);
        $this->artisan('books:sync-newest')->assertExitCode(0);

        $rankings = BestSeller::query()
            ->where('list_name', 'apple-it-ebooks')
            ->orderBy('rank')
            ->get();

        $this->assertCount(2, $rankings);
        $this->assertSame([$localBook->id, Book::where('external_id', 'apple_books:apple-new')->value('id')], $rankings->pluck('book_id')->all());
        $this->assertSame([1, 2], $rankings->pluck('rank')->all());
        $this->assertSame(1, BestSeller::where('list_name', 'popular')->count());
        $this->assertDatabaseMissing('best_sellers', [
            'book_id' => $oldAppleBook->id,
            'list_name' => 'apple-it-ebooks',
        ]);
        $this->assertDatabaseHas('books', [
            'external_id' => 'apple_books:apple-new',
            'cover_url' => 'https://example.test/new-cover.jpg',
            'description' => 'Trama recuperata da Google Books',
            'description_language' => 'it',
        ]);
        $this->assertDatabaseHas('authors', ['name' => 'Nuovo Autore']);
        $this->assertDatabaseHas('book_author', [
            'book_id' => Book::where('external_id', 'apple_books:apple-new')->value('id'),
            'author_id' => Author::where('name', 'Nuovo Autore')->value('id'),
        ]);
    }

    public function test_apple_sync_uses_normalized_open_library_title_match(): void
    {
        $appleBooksService = Mockery::mock(AppleBooksService::class);
        $appleBooksService->shouldReceive('getTopPaidBooks')
            ->once()
            ->andReturn([[
                'id' => 'apple-ol-match',
                'title' => 'Il libro!',
                'author' => 'Autore',
                'cover_url' => 'https://example.test/apple.jpg',
                'url' => 'https://books.apple.com/book/match',
                'rank' => 1,
            ]]);
        $this->app->instance(AppleBooksService::class, $appleBooksService);

        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldReceive('search')
            ->once()
            ->with('Il libro! Autore')
            ->andReturn([[
                'title' => 'il libro',
                'author_names' => ['Autore'],
                'cover_id' => 77,
                'open_library_key' => '/works/OL321W',
                'isbn' => null,
            ]]);
        $openLibraryService->shouldReceive('getWorkDetails')
            ->once()
            ->with('/works/OL321W')
            ->andReturn(['description' => null, 'subjects' => []]);
        $openLibraryService->shouldReceive('getCoverUrl')
            ->once()
            ->with(77, 'L')
            ->andReturn('https://covers.openlibrary.org/b/id/77-L.jpg');
        $openLibraryService->shouldReceive('getEarliestPublishDate')
            ->once()
            ->with('/works/OL321W')
            ->andReturn(null);
        $openLibraryService->shouldReceive('getItalianEdition')
            ->once()
            ->with('/works/OL321W')
            ->andReturn([
                'title' => 'il libro',
                'description' => 'Trama recuperata da Google Books',
                'language' => 'it',
            ]);
        $this->app->instance(OpenLibraryService::class, $openLibraryService);

        $googleBooksService = Mockery::mock(GoogleBooksService::class);
        $googleBooksService->shouldReceive('getItalianEdition')
            ->once()
            ->with(null, 'il libro', ['Autore'])
            ->andReturn(null);
        $googleBooksService->shouldNotReceive('getItalianDescription');
        $this->app->instance(GoogleBooksService::class, $googleBooksService);

        $this->artisan('books:sync-newest')->assertExitCode(0);

        $book = Book::where('external_id', '/works/OL321W')->firstOrFail();
        $this->assertSame('https://covers.openlibrary.org/b/id/77-L.jpg', $book->cover_url);
        $this->assertSame('Trama recuperata da Google Books', $book->description);
        $this->assertDatabaseHas('best_sellers', [
            'book_id' => $book->id,
            'list_name' => 'apple-it-ebooks',
            'rank' => 1,
        ]);
    }

    public function test_failed_apple_feed_does_not_replace_existing_rankings(): void
    {
        $book = $this->createItalianBook();
        $existingRanking = BestSeller::create([
            'book_id' => $book->id,
            'list_name' => 'apple-it-ebooks',
            'rank' => 3,
            'week_date' => today()->subDay(),
        ]);

        $appleBooksService = Mockery::mock(AppleBooksService::class);
        $appleBooksService->shouldReceive('getTopPaidBooks')
            ->once()
            ->andReturn(null);
        $this->app->instance(AppleBooksService::class, $appleBooksService);

        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldNotReceive('search');
        $this->app->instance(OpenLibraryService::class, $openLibraryService);

        $googleBooksService = Mockery::mock(GoogleBooksService::class);
        $googleBooksService->shouldNotReceive('getItalianEdition');
        $this->app->instance(GoogleBooksService::class, $googleBooksService);

        $this->artisan('books:sync-newest')->assertExitCode(1);

        $this->assertDatabaseHas('best_sellers', [
            'id' => $existingRanking->id,
            'rank' => 3,
        ]);
        $this->assertSame(
            today()->subDay()->toDateString(),
            BestSeller::findOrFail($existingRanking->id)->week_date->toDateString()
        );
    }

    public function test_best_sellers_endpoint_returns_only_six_latest_apple_books(): void
    {
        for ($rank = 1; $rank <= 7; $rank++) {
            $book = $this->createItalianBook(externalId: 'apple_books:'.$rank);
            BestSeller::create([
                'book_id' => $book->id,
                'list_name' => 'apple-it-ebooks',
                'rank' => $rank,
                'week_date' => '2026-12-26',
            ]);
        }

        $oldAppleBook = $this->createItalianBook(externalId: 'apple_books:old');
        BestSeller::create([
            'book_id' => $oldAppleBook->id,
            'list_name' => 'apple-it-ebooks',
            'rank' => 1,
            'week_date' => '2026-12-25',
        ]);

        $popularBook = $this->createItalianBook(externalId: '/works/OLPOPULARW');
        BestSeller::create([
            'book_id' => $popularBook->id,
            'list_name' => 'popular',
            'rank' => 1,
            'week_date' => '2026-12-27',
        ]);

        $this->getJson('/api/best-sellers')
            ->assertOk()
            ->assertJsonPath('week_date.apple-it-ebooks', '2026-12-26')
            ->assertJsonCount(6, 'data.apple-it-ebooks')
            ->assertJsonPath('data.apple-it-ebooks.0.rank', 1)
            ->assertJsonPath('data.apple-it-ebooks.5.rank', 6)
            ->assertJsonMissingPath('week_date.popular')
            ->assertJsonMissingPath('data.popular');
    }

    public function test_popular_books_have_a_separate_endpoint_for_the_homepage(): void
    {
        $book = $this->createItalianBook();
        BestSeller::create([
            'book_id' => $book->id,
            'list_name' => 'popular',
            'rank' => 1,
            'week_date' => '2026-12-26',
        ]);

        $this->getJson('/api/best-sellers/popular')
            ->assertOk()
            ->assertJsonPath('data.0.id', $book->id)
            ->assertJsonPath('data.0.title', 'Titolo')
            ->assertJsonPath('week_date.popular', '2026-12-26');
    }

    private function createItalianBook(?string $externalId = null, ?string $isbn = null): Book
    {
        return Book::create([
            'title' => 'Titolo',
            'description' => 'Trama',
            'description_language' => 'it',
            'language' => 'it',
            'isbn_13' => $isbn,
            'external_id' => $externalId,
            'source' => 'open_library',
        ]);
    }
}
