<?php

namespace App\Console\Commands;

use App\Jobs\ImportBookFromOpenLibrary;
use App\Models\Author;
use App\Models\BestSeller;
use App\Models\Book;
use App\Services\AppleBooksService;
use App\Services\GoogleBooksService;
use App\Services\OpenLibraryService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

class NewestBooksSync extends Command
{
    protected $signature = 'books:sync-newest';

    protected $description = 'Sync top paid books from Apple Books Italia';

    public function handle(
        AppleBooksService $appleBooksService,
        OpenLibraryService $openLibraryService,
        GoogleBooksService $googleBooksService
    ): int {
        $feedBooks = $appleBooksService->getTopPaidBooks();

        if ($feedBooks === null) {
            $this->error('Feed Apple Books non disponibile o vuoto; classifica esistente mantenuta.');

            return SymfonyCommand::FAILURE;
        }

        $books = Book::with('authors')->get();
        $rankedBooks = [];
        $seenBookIds = [];

        foreach ($feedBooks as $feedBook) {
            $openLibraryImportAttempted = false;
            $book = $this->findBookByTitleAndAuthor(
                $books,
                $feedBook['title'],
                $feedBook['author']
            );

            if (! $book) {
                $book = Book::with('authors')
                    ->where('external_id', $this->appleExternalId($feedBook['id']))
                    ->first();
            }

            if (! $book) {
                $matchingResult = $this->findOpenLibraryMatch($feedBook, $openLibraryService);

                if ($matchingResult !== null) {
                    $openLibraryImportAttempted = true;
                    $openLibraryKey = $matchingResult['open_library_key'];
                    $authorNames = $matchingResult['author_names'] ?: [$feedBook['author']];

                    $book = (new ImportBookFromOpenLibrary(
                        openLibraryKey: $openLibraryKey,
                        title: $matchingResult['title'] ?: $feedBook['title'],
                        authorNames: $authorNames,
                        coverId: $matchingResult['cover_id'],
                    ))->importAndReturnBook($openLibraryService, $googleBooksService);
                }
            }

            $book ??= $this->createAppleBook($feedBook);

            if ($book->source === 'apple_books') {
                $book->title = $feedBook['title'];
                if ($feedBook['cover_url'] !== null) {
                    $book->cover_url = $feedBook['cover_url'];
                }
                $book->save();
            } elseif ($book->cover_url === null && $feedBook['cover_url'] !== null) {
                $book->cover_url = $feedBook['cover_url'];
                $book->save();
            }

            $this->attachAuthor($book, $feedBook['author']);

            if (! $openLibraryImportAttempted && trim((string) $book->description) === '') {
                $description = $googleBooksService->getItalianDescription(
                    null,
                    $feedBook['title'],
                    [$feedBook['author']]
                );

                if ($description !== null) {
                    $book->description = $description;
                    $book->description_language = 'it';
                    $book->save();
                }
            }

            $books->push($book->load('authors'));

            if (isset($seenBookIds[$book->id])) {
                continue;
            }

            $seenBookIds[$book->id] = true;
            $rankedBooks[] = [
                'book_id' => $book->id,
                'rank' => $feedBook['rank'],
            ];
        }

        if ($rankedBooks === []) {
            Log::error('Apple Books synchronization produced no books');
            $this->error('Nessun libro Apple Books valido; classifica esistente mantenuta.');

            return SymfonyCommand::FAILURE;
        }

        DB::transaction(function () use ($rankedBooks): void {
            BestSeller::query()
                ->where('list_name', 'apple-it-ebooks')
                ->delete();

            foreach ($rankedBooks as $rankedBook) {
                BestSeller::create([
                    'book_id' => $rankedBook['book_id'],
                    'list_name' => 'apple-it-ebooks',
                    'rank' => $rankedBook['rank'],
                    'week_date' => today()->toDateString(),
                ]);
            }
        });

        $this->info('Sincronizzati '.count($rankedBooks).' libri Apple Books Italia.');

        return SymfonyCommand::SUCCESS;
    }

    /**
     * @param  EloquentCollection<int, Book>  $books
     */
    private function findBookByTitleAndAuthor(
        EloquentCollection $books,
        string $title,
        string $author
    ): ?Book {
        $normalizedTitle = $this->normalizeText($title);
        $normalizedAuthor = $this->normalizeText($author);

        if ($normalizedTitle === '' || $normalizedAuthor === '') {
            return null;
        }

        return $books->first(
            fn (Book $book): bool => $this->normalizeText($book->title) === $normalizedTitle
                && $book->authors->contains(
                    fn (Author $bookAuthor): bool => $this->normalizeText($bookAuthor->name)
                        === $normalizedAuthor
                )
        );
    }

    /**
     * @param  array{id: string, title: string, author: string, cover_url: string|null, url: string|null, rank: int}  $feedBook
     * @return array<string, mixed>|null
     */
    private function findOpenLibraryMatch(
        array $feedBook,
        OpenLibraryService $openLibraryService
    ): ?array {
        $normalizedTitle = $this->normalizeText($feedBook['title']);
        $results = $openLibraryService->search($feedBook['title'].' '.$feedBook['author']);

        foreach ($results as $result) {
            if (
                $this->normalizeText($result['title'] ?? '') === $normalizedTitle
                && is_string($result['open_library_key'] ?? null)
                && $result['open_library_key'] !== ''
            ) {
                return $result;
            }
        }

        return null;
    }

    /**
     * @param  array{id: string, title: string, author: string, cover_url: string|null, url: string|null, rank: int}  $feedBook
     */
    private function createAppleBook(array $feedBook): Book
    {
        return DB::transaction(function () use ($feedBook): Book {
            $book = Book::firstOrCreate(
                ['external_id' => $this->appleExternalId($feedBook['id'])],
                [
                    'title' => $feedBook['title'],
                    'cover_url' => $feedBook['cover_url'],
                    'source' => 'apple_books',
                ]
            );

            $this->attachAuthor($book, $feedBook['author']);

            return $book->load('authors');
        });
    }

    private function attachAuthor(Book $book, string $authorName): void
    {
        $normalizedAuthor = $this->normalizeText($authorName);
        $book->loadMissing('authors');

        if ($book->authors->contains(
            fn (Author $author): bool => $this->normalizeText($author->name) === $normalizedAuthor
        )) {
            return;
        }

        $author = Author::firstOrCreate(['name' => $authorName]);
        $book->authors()->syncWithoutDetaching([$author->id]);
        $book->load('authors');
    }

    private function appleExternalId(string $appleId): string
    {
        return 'apple_books:'.$appleId;
    }

    private function normalizeText(string $value): string
    {
        $normalized = mb_strtolower(Str::ascii($value));
        $normalized = preg_replace('/[^a-z0-9]+/', ' ', $normalized);

        return trim(preg_replace('/\s+/', ' ', $normalized ?? '') ?? '');
    }
}
