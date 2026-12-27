<?php

namespace Tests\Feature;

use App\Services\GoogleBooksService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleBooksServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google_books.api_key' => 'test-key']);
    }

    public function test_it_uses_an_italian_isbn_description_and_removes_html(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [[
                    'volumeInfo' => [
                        'title' => 'Titolo',
                        'authors' => ['Autore'],
                        'language' => 'it',
                        'description' => '<p>Una &amp; bella <b>storia</b>.</p>',
                    ],
                ]],
            ]),
        ]);

        $description = app(GoogleBooksService::class)->getItalianDescription(
            '978-88-1234-567-8',
            'Titolo',
            ['Autore']
        );

        $this->assertSame('Una & bella storia.', $description);
        Http::assertSent(fn ($request): bool => $request['q'] === 'isbn:9788812345678');
        Http::assertSentCount(1);
    }

    public function test_text_search_requires_matching_normalized_title_author_and_italian_language(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [
                    ['volumeInfo' => [
                        'title' => 'Titolo diverso',
                        'authors' => ['Autore Rossi'],
                        'language' => 'it',
                        'description' => 'Da ignorare',
                    ]],
                    ['volumeInfo' => [
                        'title' => 'L\'Été, à Rome!',
                        'authors' => ['Autore diverso'],
                        'language' => 'it',
                        'description' => 'Da ignorare',
                    ]],
                    ['volumeInfo' => [
                        'title' => 'L\'Été, à Rome!',
                        'authors' => ['Autore Rossi'],
                        'language' => 'it',
                        'description' => '<p>Descrizione corretta</p>',
                    ]],
                ],
            ]),
        ]);

        $description = app(GoogleBooksService::class)->getItalianDescription(
            null,
            'L’Ete a Rome',
            ['Autore-Rossi']
        );

        $this->assertSame('Descrizione corretta', $description);
        Http::assertSent(fn ($request): bool => str_contains($request['q'], 'intitle:L’Ete a Rome')
            && str_contains($request['q'], 'inauthor:Autore-Rossi')
            && $request['langRestrict'] === 'it');
    }

    public function test_it_finds_the_actual_italian_edition_when_its_title_is_translated(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::sequence()
                ->push(['items' => []])
                ->push([
                    'items' => [
                        ['volumeInfo' => [
                            'title' => 'La verità sul caso Harry Quebert',
                            'authors' => ['Joël Dicker'],
                            'language' => 'it',
                            'description' => '<p>Trama dell’edizione italiana</p>',
                        ]],
                        ['volumeInfo' => [
                            'title' => 'Un altro romanzo',
                            'authors' => ['Altro autore'],
                            'language' => 'it',
                            'description' => 'Da ignorare',
                        ]],
                    ],
                ]),
        ]);

        $edition = app(GoogleBooksService::class)->getItalianEdition(
            null,
            "La Vérité sur l'affaire Harry Quebert",
            ['Joel Dicker']
        );

        $this->assertSame('La verità sul caso Harry Quebert', $edition['title']);
        $this->assertSame('Trama dell’edizione italiana', $edition['description']);
        $this->assertSame('it', $edition['language']);
        Http::assertSent(fn ($request): bool => str_starts_with($request['q'], 'inauthor:')
            && $request['langRestrict'] === 'it');
        Http::assertSentCount(2);
    }

    public function test_it_retries_search_without_a_parenthetical_edition_suffix(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::sequence()
                ->push([], 503)
                ->push([
                    'items' => [[
                        'volumeInfo' => [
                            'title' => 'Harry Potter e la Pietra Filosofale',
                            'authors' => ['J. K. Rowling'],
                            'language' => 'it',
                            'description' => 'La trama del libro.',
                        ],
                    ]],
                ]),
        ]);

        $description = app(GoogleBooksService::class)->getItalianDescription(
            null,
            'Harry Potter e la Pietra Filosofale (Enhanced Edition)',
            ['J. K. Rowling']
        );

        $this->assertSame('La trama del libro.', $description);
        Http::assertSent(fn ($request): bool => str_contains(
            $request['q'],
            'intitle:Harry Potter e la Pietra Filosofale inauthor:J. K. Rowling'
        ));
        Http::assertSentCount(2);
    }

    public function test_it_matches_a_google_edition_when_the_feed_author_has_multiple_contributors(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [[
                    'volumeInfo' => [
                        'title' => 'Harry Potter e la Pietra Filosofale',
                        'authors' => ['J. K. Rowling'],
                        'language' => 'it',
                        'description' => 'La trama italiana.',
                    ],
                ]],
            ]),
        ]);

        $description = app(GoogleBooksService::class)->getItalianDescription(
            null,
            'Harry Potter e la Pietra Filosofale (Enhanced Edition)',
            ['J.K. Rowling & Marina Astrologo']
        );

        $this->assertSame('La trama italiana.', $description);
        Http::assertSent(fn ($request): bool => str_contains(
            $request['q'],
            'inauthor:J.K. Rowling'
        ) && ! str_contains($request['q'], 'Marina Astrologo'));
        Http::assertSentCount(1);
    }

    public function test_it_retries_a_discovered_italian_title_to_find_its_description(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::sequence()
                ->push([
                    'items' => [[
                        'volumeInfo' => [
                            'title' => 'La gita a Tindari',
                            'authors' => ['Andrea Camilleri'],
                            'language' => 'it',
                        ],
                    ]],
                ])
                ->push([
                    'items' => [[
                        'volumeInfo' => [
                            'title' => 'La gita a Tindari',
                            'authors' => ['Andrea Camilleri'],
                            'language' => 'it',
                            'description' => 'Trama italiana della gita.',
                        ],
                    ]],
                ]),
        ]);

        $edition = app(GoogleBooksService::class)->getItalianEdition(
            null,
            'Excursion to Tindari',
            ['Andrea Camilleri']
        );

        $this->assertSame('La gita a Tindari', $edition['title']);
        $this->assertSame('Trama italiana della gita.', $edition['description']);
        Http::assertSentCount(2);
    }

    public function test_author_search_returns_only_italian_books_written_by_that_author(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [
                    ['id' => 'foreign-edition', 'volumeInfo' => [
                        'title' => 'The Truth About the Harry Quebert Affair',
                        'authors' => ['Joël Dicker'],
                        'language' => 'en',
                        'description' => 'Foreign description',
                    ]],
                    ['id' => 'biography', 'volumeInfo' => [
                        'title' => 'Joël Dicker',
                        'authors' => ['Altro autore'],
                        'language' => 'it',
                        'description' => 'Biografia',
                    ]],
                    ['id' => 'italian-edition', 'volumeInfo' => [
                        'title' => 'La verità sul caso Harry Quebert',
                        'authors' => ['Joël Dicker'],
                        'language' => 'it',
                        'description' => '<p>Trama italiana</p>',
                        'industryIdentifiers' => [[
                            'type' => 'ISBN_13',
                            'identifier' => '9788834611876',
                        ]],
                    ]],
                ],
            ]),
        ]);

        $books = app(GoogleBooksService::class)->searchItalianBooks('Joël Dicker');

        $this->assertCount(1, $books);
        $this->assertSame('La verità sul caso Harry Quebert', $books[0]['title']);
        $this->assertSame('Trama italiana', $books[0]['description']);
        $this->assertSame('9788834611876', $books[0]['isbn_13']);
        Http::assertSent(fn ($request): bool => $request['langRestrict'] === 'it');
    }

    public function test_combined_author_and_title_search_rejects_a_shared_title_word_from_an_unrelated_author(): void
    {
        config(['services.google_books.api_key' => 'test-key']);
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [
                    ['id' => 'riccardino', 'volumeInfo' => [
                        'title' => 'Riccardino',
                        'authors' => ['Andrea Camilleri'],
                        'language' => 'it',
                    ]],
                    ['id' => 'zibaldone', 'volumeInfo' => [
                        'title' => 'Zibaldone per una terza repubblica',
                        'authors' => ['Riccardino Massa'],
                        'language' => 'it',
                    ]],
                ],
            ]),
        ]);

        $books = app(GoogleBooksService::class)->searchItalianBooks('Andrea Camilleri Riccardino');

        $this->assertCount(1, $books);
        $this->assertSame('Riccardino', $books[0]['title']);
        $this->assertSame(['Andrea Camilleri'], $books[0]['author_names']);
    }

    public function test_a_rate_limited_isbn_search_does_not_block_or_retry_the_import_lookup(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([], 429),
        ]);

        $description = app(GoogleBooksService::class)->getItalianDescription(
            '9788812345678',
            'Titolo',
            ['Autore']
        );

        $this->assertNull($description);
        Http::assertSentCount(1);
    }

    public function test_text_search_rejects_a_matching_non_italian_volume(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [[
                    'volumeInfo' => [
                        'title' => 'Titolo',
                        'authors' => ['Autore'],
                        'language' => 'en',
                        'description' => 'English description',
                    ],
                ]],
            ]),
        ]);

        $this->assertNull(app(GoogleBooksService::class)->getItalianDescription(
            null,
            'Titolo',
            ['Autore']
        ));
    }

    public function test_non_italian_descriptions_are_rejected(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [[
                    'volumeInfo' => [
                        'language' => 'en',
                        'description' => 'English description',
                    ],
                ]],
            ]),
        ]);

        $this->assertNull(app(GoogleBooksService::class)->getItalianDescription(
            '9788812345678',
            'Titolo',
            ['Autore']
        ));
    }
}
