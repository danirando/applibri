<?php

namespace Tests\Feature;

use App\Models\BestSeller;
use App\Models\Book;
use App\Services\GoogleBooksService;
use App\Services\NytBooksService;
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

    public function test_newest_sync_is_idempotent_for_a_book_and_date(): void
    {
        $book = $this->createItalianBook(isbn: '9788812345678');
        $nytBooksService = Mockery::mock(NytBooksService::class);
        $nytBooksService->shouldReceive('getCurrentBestSellers')
            ->twice()
            ->with('combined-print-and-e-book-fiction', 6)
            ->andReturn([[
                'title' => 'Titolo',
                'author' => 'Autore',
                'isbn13' => '9788812345678',
            ]]);
        $this->app->instance(NytBooksService::class, $nytBooksService);

        $googleBooksService = Mockery::mock(GoogleBooksService::class);
        $googleBooksService->shouldNotReceive('getItalianEdition');
        $this->app->instance(GoogleBooksService::class, $googleBooksService);

        $this->artisan('books:sync-newest')->assertExitCode(0);
        $this->artisan('books:sync-newest')->assertExitCode(0);

        $this->assertSame(
            1,
            BestSeller::query()
                ->where('book_id', $book->id)
                ->where('list_name', 'nyt')
                ->whereDate('week_date', today())
                ->count()
        );
    }

    public function test_best_sellers_endpoint_returns_date_only_values_for_each_list(): void
    {
        $book = $this->createItalianBook();
        BestSeller::create([
            'book_id' => $book->id,
            'list_name' => 'nyt',
            'rank' => 1,
            'week_date' => '2026-12-26',
        ]);
        BestSeller::create([
            'book_id' => $book->id,
            'list_name' => 'popular',
            'rank' => 1,
            'week_date' => '2026-12-26',
        ]);

        $this->getJson('/api/best-sellers')
            ->assertOk()
            ->assertJsonPath('week_date.nyt', '2026-12-26')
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
