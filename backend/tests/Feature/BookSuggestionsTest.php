<?php

namespace Tests\Feature;

use App\Services\GoogleBooksService;
use App\Services\OpenLibraryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class BookSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_returns_a_limited_number_of_google_books_suggestions_without_importing_them(): void
    {
        $books = array_map(
            fn (int $index): array => [
                'title' => "Titolo {$index}",
                'author_names' => ["Autore {$index}"],
            ],
            range(1, 8)
        );
        $googleBooksService = Mockery::mock(GoogleBooksService::class);
        $googleBooksService->shouldReceive('searchItalianBooks')
            ->once()
            ->with('ricerca test')
            ->andReturn($books);
        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldNotReceive('search');
        $this->app->instance(GoogleBooksService::class, $googleBooksService);
        $this->app->instance(OpenLibraryService::class, $openLibraryService);
        Queue::fake();

        $this->getJson('/api/books/suggestions?q=ricerca%20test')
            ->assertOk()
            ->assertJsonCount(6, 'suggestions')
            ->assertJsonPath('suggestions.0.title', 'Titolo 1')
            ->assertJsonPath('suggestions.0.author_names.0', 'Autore 1');

        Queue::assertNothingPushed();
    }

    public function test_it_falls_back_to_open_library_when_google_books_has_no_suggestions(): void
    {
        $googleBooksService = Mockery::mock(GoogleBooksService::class);
        $googleBooksService->shouldReceive('searchItalianBooks')
            ->once()
            ->with('open library')
            ->andReturn([]);
        $openLibraryService = Mockery::mock(OpenLibraryService::class);
        $openLibraryService->shouldReceive('search')
            ->once()
            ->with('open library')
            ->andReturn([[
                'title' => 'Titolo Open Library',
                'author_names' => ['Autore Open Library'],
            ]]);
        $this->app->instance(GoogleBooksService::class, $googleBooksService);
        $this->app->instance(OpenLibraryService::class, $openLibraryService);

        $this->getJson('/api/books/suggestions?q=open%20library')
            ->assertOk()
            ->assertJsonPath('suggestions.0.title', 'Titolo Open Library');
    }

    public function test_it_rejects_queries_shorter_than_two_characters(): void
    {
        $this->getJson('/api/books/suggestions?q=a')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('q');
    }
}
