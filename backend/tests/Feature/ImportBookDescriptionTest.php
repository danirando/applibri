<?php

namespace Tests\Feature;

use App\Jobs\ImportBookFromGoogleBooks;
use App\Jobs\ImportBookFromOpenLibrary;
use App\Models\Author;
use App\Models\Book;
use App\Services\GoogleBooksService;
use App\Services\OpenLibraryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class ImportBookDescriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_saves_the_italian_google_description_when_available(): void
    {
        config(['services.google_books.api_key' => 'test-key']);
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [[
                    'volumeInfo' => [
                        'title' => 'Titolo',
                        'authors' => ['Autore'],
                        'language' => 'it',
                        'description' => '<p>Trama italiana</p>',
                    ],
                ]],
            ]),
        ]);

        $book = $this->importBook();

        $this->assertSame('Trama italiana', $book->description);
        $this->assertSame('it', $book->description_language);
    }

    public function test_it_keeps_the_open_library_description_when_google_books_is_rate_limited(): void
    {
        config(['services.google_books.api_key' => 'test-key']);
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([], 429),
        ]);

        $book = $this->importBook();

        $this->assertSame('Trama Open Library', $book->description);
        $this->assertNull($book->description_language);
    }

    public function test_it_updates_an_existing_book_when_an_italian_description_is_found(): void
    {
        $book = Book::create([
            'title' => 'Titolo',
            'description' => 'Trama Open Library',
            'external_id' => '/works/OL123W',
            'source' => 'open_library',
        ]);

        $googleBooksService = Mockery::mock(GoogleBooksService::class);
        $googleBooksService->shouldReceive('getItalianEdition')
            ->once()
            ->with('9788812345678', 'Titolo', ['Autore'])
            ->andReturn([
                'title' => 'Titolo italiano',
                'description' => 'Trama italiana',
                'language' => 'it',
            ]);
        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldReceive('getItalianEdition')
            ->once()
            ->with('/works/OL123W')
            ->andReturn(null);

        $result = (new ImportBookFromOpenLibrary(
            openLibraryKey: '/works/OL123W',
            title: 'Titolo',
            authorNames: ['Autore'],
            isbn: '9788812345678',
        ))->importAndReturnBook(
            $openLibraryService,
            $googleBooksService
        );

        $this->assertSame($book->id, $result?->id);
        $this->assertSame('Titolo italiano', $result?->title);
        $this->assertSame('Trama italiana', $result?->description);
        $this->assertSame('it', $result?->description_language);
        $this->assertSame('it', $result?->language);
    }

    public function test_it_uses_a_linked_italian_open_library_edition_when_google_has_no_match(): void
    {
        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldReceive('getWorkDetails')
            ->once()
            ->andReturn(['description' => 'English work description', 'subjects' => []]);
        $openLibraryService->shouldReceive('getCoverUrl')->once()->andReturn(null);
        $openLibraryService->shouldReceive('getEarliestPublishDate')->once()->andReturn(null);
        $openLibraryService->shouldReceive('getItalianEdition')
            ->once()
            ->with('/works/OL123W')
            ->andReturn([
                'title' => 'Padre ricco padre povero',
                'description' => 'Trama italiana originale',
                'isbn' => '9788871528300',
            ]);

        $googleBooksService = Mockery::mock(GoogleBooksService::class);
        $googleBooksService->shouldReceive('getItalianEdition')
            ->once()
            ->with('9788871528300', 'Padre ricco padre povero', ['Robert Kiyosaki'])
            ->andReturn(null);

        $book = (new ImportBookFromOpenLibrary(
            openLibraryKey: '/works/OL123W',
            title: 'Rich Dad, Poor Dad',
            authorNames: ['Robert Kiyosaki'],
            isbn: '9780446677455',
        ))->importAndReturnBook($openLibraryService, $googleBooksService);

        $this->assertSame('Padre ricco padre povero', $book?->title);
        $this->assertSame('Trama italiana originale', $book?->description);
        $this->assertSame('it', $book?->language);
        $this->assertSame('it', $book?->description_language);
        $this->assertSame('9788871528300', $book?->isbn_13);
    }

    public function test_search_queues_enrichment_for_an_existing_book_without_an_italian_description(): void
    {
        Book::create([
            'title' => 'Titolo',
            'description' => 'Trama Open Library',
            'external_id' => '/works/OL123W',
            'source' => 'open_library',
        ]);
        Cache::put('books-import-worker-heartbeat', now()->timestamp, now()->addSeconds(120));
        Queue::fake();

        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldReceive('search')
            ->once()
            ->with('Titolo')
            ->andReturn([[
                'title' => 'Titolo',
                'author_names' => ['Autore'],
                'first_publish_year' => 2020,
                'cover_id' => null,
                'cover_url' => null,
                'open_library_key' => '/works/OL123W',
                'isbn' => '9788812345678',
            ]]);
        $this->app->instance(OpenLibraryService::class, $openLibraryService);
        $googleBooksService = Mockery::mock(GoogleBooksService::class)->makePartial();
        $googleBooksService->shouldReceive('searchItalianBooks')
            ->once()
            ->with('Titolo')
            ->andReturn([]);
        $this->app->instance(GoogleBooksService::class, $googleBooksService);

        $this->getJson('/api/books/search?q=Titolo')
            ->assertOk()
            ->assertJsonPath('external', []);
        $this->getJson('/api/books/search?q=Titolo')->assertOk();

        Queue::assertPushed(ImportBookFromOpenLibrary::class, fn (ImportBookFromOpenLibrary $job): bool => $job->openLibraryKey === '/works/OL123W');
        $this->assertCount(1, Queue::pushed(ImportBookFromOpenLibrary::class));
    }

    public function test_search_filters_irrelevant_open_library_results_for_combined_author_and_title_queries(): void
    {
        $query = 'Andrea Camilleri Riccardino';
        $localBook = Book::create(['title' => 'Riccardino']);
        $localBook->authors()->attach(Author::create(['name' => 'Andrea Camilleri']));
        $unrelatedLocalBook = Book::create(['title' => 'Zibaldone per una terza repubblica']);
        $unrelatedLocalBook->authors()->attach(Author::create(['name' => 'Riccardino Massa']));
        Queue::fake();

        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldReceive('search')
            ->once()
            ->with($query)
            ->andReturn([
                [
                    'title' => 'Riccardino',
                    'author_names' => ['Andrea Camilleri'],
                    'cover_url' => null,
                    'open_library_key' => '/works/OL1W',
                    'isbn' => null,
                ],
                [
                    'title' => 'Zibaldone per una terza repubblica',
                    'author_names' => ['Riccardino Massa'],
                    'cover_url' => null,
                    'open_library_key' => '/works/OL2W',
                    'isbn' => null,
                ],
            ]);
        $this->app->instance(OpenLibraryService::class, $openLibraryService);

        $googleBooksService = Mockery::mock(GoogleBooksService::class)->makePartial();
        $googleBooksService->shouldReceive('searchItalianBooks')
            ->once()
            ->with($query)
            ->andReturn([]);
        $this->app->instance(GoogleBooksService::class, $googleBooksService);

        $this->getJson('/api/books/search?q='.urlencode($query))
            ->assertOk()
            ->assertJsonCount(1, 'local.data')
            ->assertJsonPath('local.data.0.id', $localBook->id)
            ->assertJsonPath('local.data.0.title', 'Riccardino')
            ->assertJsonCount(1, 'external')
            ->assertJsonPath('external.0.title', 'Riccardino')
            ->assertJsonPath('external.0.author_names.0', 'Andrea Camilleri');
    }

    public function test_search_uses_real_italian_google_books_results_first(): void
    {
        Cache::put('books-import-worker-heartbeat', now()->timestamp, now()->addSeconds(120));
        Queue::fake();

        $googleBooksService = Mockery::mock(GoogleBooksService::class);
        $googleBooksService->shouldReceive('searchItalianBooks')
            ->once()
            ->with('Joël Dicker')
            ->andReturn([[
                'google_books_id' => 'volume-123',
                'title' => 'La verità sul caso Harry Quebert',
                'author_names' => ['Joël Dicker'],
                'description' => 'Trama italiana',
                'cover_url' => null,
                'isbn_13' => '9788834611876',
                'isbn_10' => null,
            ]]);
        $this->app->instance(GoogleBooksService::class, $googleBooksService);

        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldNotReceive('search');
        $this->app->instance(OpenLibraryService::class, $openLibraryService);

        $this->getJson('/api/books/search?q=Joël%20Dicker')
            ->assertOk()
            ->assertJsonPath('external.0.title', 'La verità sul caso Harry Quebert')
            ->assertJsonPath('external.0.importing', true);

        Queue::assertPushed(
            ImportBookFromGoogleBooks::class,
            fn (ImportBookFromGoogleBooks $job): bool => $job->googleBooksId === 'volume-123'
        );
    }

    public function test_google_books_import_stores_the_real_italian_title_and_description(): void
    {
        (new ImportBookFromGoogleBooks(
            googleBooksId: 'volume-123',
            title: 'La verità sul caso Harry Quebert',
            authorNames: ['Joël Dicker'],
            description: 'Trama italiana',
            coverUrl: null,
            isbn13: '9788834611876',
            isbn10: null,
        ))->handle(app(GoogleBooksService::class));

        $this->assertDatabaseHas('books', [
            'title' => 'La verità sul caso Harry Quebert',
            'description' => 'Trama italiana',
            'description_language' => 'it',
            'language' => 'it',
            'isbn_13' => '9788834611876',
            'external_id' => 'google_books:volume-123',
            'source' => 'google_books',
        ]);
        $this->assertDatabaseHas('authors', ['name' => 'Joël Dicker']);
    }

    public function test_google_books_import_updates_a_book_already_found_by_isbn(): void
    {
        $book = Book::create([
            'title' => 'La Vérité sur l’affaire Harry Quebert',
            'isbn_13' => '9788834611876',
            'external_id' => '/works/OL123W',
            'source' => 'open_library',
        ]);

        (new ImportBookFromGoogleBooks(
            googleBooksId: 'volume-123',
            title: 'La verità sul caso Harry Quebert',
            authorNames: ['Joël Dicker'],
            description: 'Trama italiana',
            coverUrl: null,
            isbn13: '9788834611876',
            isbn10: null,
        ))->handle(app(GoogleBooksService::class));

        $this->assertSame(1, Book::count());
        $this->assertSame('La verità sul caso Harry Quebert', $book->fresh()->title);
        $this->assertSame('it', $book->fresh()->language);
        $this->assertSame('google_books', $book->fresh()->source);
    }

    public function test_google_books_import_enriches_an_existing_book_with_a_similar_italian_title(): void
    {
        $book = Book::create([
            'title' => 'Cane di terracotta',
            'description' => 'Trama originale',
            'external_id' => '/works/OL133593W',
            'source' => 'open_library',
        ]);
        $book->authors()->attach(Author::create(['name' => 'Andrea Camilleri']));

        (new ImportBookFromGoogleBooks(
            googleBooksId: 'italian-volume',
            title: 'Il cane di terracotta',
            authorNames: ['Andrea Camilleri'],
            description: 'Trama dell’edizione italiana',
            coverUrl: null,
            isbn13: '9788838921233',
            isbn10: null,
        ))->handle(app(GoogleBooksService::class));

        $this->assertSame(1, Book::count());
        $this->assertSame('Il cane di terracotta', $book->fresh()->title);
        $this->assertSame('Trama dell’edizione italiana', $book->fresh()->description);
        $this->assertSame('it', $book->fresh()->description_language);
        $this->assertSame('9788838921233', $book->fresh()->isbn_13);
        $this->assertSame('/works/OL133593W', $book->fresh()->external_id);
    }

    public function test_local_author_search_matches_accents_and_keeps_existing_google_books(): void
    {
        $book = Book::create([
            'title' => 'La verità sul caso Harry Quebert',
            'description' => 'Trama italiana',
            'description_language' => 'it',
            'language' => 'it',
            'isbn_13' => '9788834611876',
            'external_id' => 'google_books:volume-123',
            'source' => 'google_books',
        ]);
        $book->authors()->attach(Author::create(['name' => 'Joël Dicker']));

        $googleBooksService = Mockery::mock(GoogleBooksService::class);
        $googleBooksService->shouldReceive('searchItalianBooks')
            ->once()
            ->with('Joel Dicker')
            ->andReturn([[
                'google_books_id' => 'volume-123',
                'title' => 'La verità sul caso Harry Quebert',
                'author_names' => ['Joël Dicker'],
                'description' => 'Trama italiana',
                'cover_url' => null,
                'isbn_13' => '9788834611876',
                'isbn_10' => null,
            ]]);
        $this->app->instance(GoogleBooksService::class, $googleBooksService);

        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldNotReceive('search');
        $this->app->instance(OpenLibraryService::class, $openLibraryService);

        $this->getJson('/api/books/search?q=Joel%20Dicker')
            ->assertOk()
            ->assertJsonPath('local.data.0.id', $book->id)
            ->assertJsonPath('local.data.0.title', 'La verità sul caso Harry Quebert')
            ->assertJsonPath('external', []);
    }

    private function importBook(): Book
    {
        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldReceive('getWorkDetails')
            ->once()
            ->andReturn(['description' => 'Trama Open Library', 'subjects' => []]);
        $openLibraryService->shouldReceive('getCoverUrl')->once()->andReturn(null);
        $openLibraryService->shouldReceive('getEarliestPublishDate')->once()->andReturn(null);
        $openLibraryService->shouldReceive('getItalianEdition')
            ->once()
            ->andReturn(null);

        return (new ImportBookFromOpenLibrary(
            openLibraryKey: '/works/OL123W',
            title: 'Titolo',
            authorNames: ['Autore'],
            isbn: '9788812345678',
        ))->importAndReturnBook(
            $openLibraryService,
            app(GoogleBooksService::class)
        );
    }

    public function test_open_library_italian_edition_lookup_ignores_other_languages(): void
    {
        Http::fake([
            'openlibrary.org/works/OL123W/editions.json*' => Http::response([
                'entries' => [
                    [
                        'title' => 'Rich Dad, Poor Dad',
                        'languages' => [['key' => '/languages/eng']],
                    ],
                    [
                        'title' => 'Padre ricco, padre povero',
                        'languages' => [['key' => '/languages/ita']],
                    ],
                    [
                        'title' => 'Padre ricco padre povero',
                        'description' => ['value' => 'Una trama italiana.'],
                        'languages' => [['key' => '/languages/ita']],
                        'isbn_13' => ['9788871528300'],
                    ],
                ],
            ]),
        ]);

        $edition = app(OpenLibraryService::class)->getItalianEdition('/works/OL123W');

        $this->assertSame([
            'title' => 'Padre ricco padre povero',
            'description' => 'Una trama italiana.',
            'isbn' => '9788871528300',
        ], $edition);
    }
}
