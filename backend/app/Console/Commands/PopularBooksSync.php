<?php

namespace App\Console\Commands;

use App\Jobs\ImportBookFromOpenLibrary;
use App\Models\BestSeller;
use App\Models\Book;
use App\Services\GoogleBooksService;
use App\Services\OpenLibraryService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

class PopularBooksSync extends Command
{
    protected $signature = 'books:sync-popular';

    protected $description = 'Sync popular books from Open Library';

    public function handle(
        OpenLibraryService $openLibraryService,
        GoogleBooksService $googleBooksService
    ): int {
        $popularBooks = $openLibraryService->getTrendingBooks(period: 'weekly', limit: 6);
        $processed = 0;
        $bestSellersUpdated = 0;
        $weekDate = today()->toDateString();

        foreach ($popularBooks as $index => $popularBook) {
            $book = Book::where('external_id', $popularBook['open_library_key'] ?? null)->first();

            if (! $book && ! empty($popularBook['open_library_key'])) {
                $book = (new ImportBookFromOpenLibrary(
                    openLibraryKey: $popularBook['open_library_key'],
                    title: $popularBook['title'],
                    authorNames: $popularBook['author_names'],
                    coverId: $popularBook['cover_id'],
                ))->importAndReturnBook($openLibraryService, $googleBooksService);
            } elseif ($book && ($book->language !== 'it' || $book->description_language !== 'it')) {
                $book = (new ImportBookFromOpenLibrary(
                    openLibraryKey: $popularBook['open_library_key'],
                    title: $popularBook['title'],
                    authorNames: $popularBook['author_names'],
                    coverId: $popularBook['cover_id'],
                    isbn: $book->isbn_13 ?? $book->isbn_10,
                ))->importAndReturnBook($openLibraryService, $googleBooksService) ?? $book;
            }

            if ($book) {
                BestSeller::syncForListDate($book->id, 'popular', $index + 1, $weekDate);
                $bestSellersUpdated++;
            }

            $processed++;
        }

        $this->info("Processati {$processed} libri; {$bestSellersUpdated} best-seller aggiunti/aggiornati.");

        return SymfonyCommand::SUCCESS;
    }
}
