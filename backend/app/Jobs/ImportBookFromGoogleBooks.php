<?php

namespace App\Jobs;

use App\Models\Author;
use App\Models\Book;
use App\Services\GoogleBooksService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ImportBookFromGoogleBooks implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 900;

    /**
     * @param  array<int, string>  $authorNames
     */
    public function __construct(
        public string $googleBooksId,
        public string $title,
        public array $authorNames,
        public ?string $description,
        public ?string $coverUrl,
        public ?string $isbn13,
        public ?string $isbn10,
    ) {}

    public function uniqueId(): string
    {
        return $this->isbn13 ?? $this->isbn10 ?? 'google_books:'.$this->googleBooksId;
    }

    public function handle(GoogleBooksService $googleBooksService): void
    {
        $externalId = 'google_books:'.$this->googleBooksId;

        DB::transaction(function () use ($externalId, $googleBooksService): void {
            $query = Book::query()->where('external_id', $externalId);

            if ($this->isbn13 !== null) {
                $query->orWhere('isbn_13', $this->isbn13);
            }

            if ($this->isbn10 !== null) {
                $query->orWhere('isbn_10', $this->isbn10);
            }

            $book = $query->first()
                ?? $this->findMatchingBookByTitleAndAuthor($googleBooksService)
                ?? new Book;
            $book->fill([
                'title' => $this->title,
                'description' => $this->description ?? $book->description,
                'description_language' => $this->description !== null
                    ? 'it'
                    : $book->description_language,
                'cover_url' => $this->coverUrl ?? $book->cover_url,
                'isbn_13' => $this->isbn13 ?? $book->isbn_13,
                'isbn_10' => $this->isbn10 ?? $book->isbn_10,
                'language' => 'it',
                'external_id' => $book->external_id ?? $externalId,
                'source' => 'google_books',
            ]);
            $book->save();

            $authorIds = [];

            foreach ($this->authorNames as $authorName) {
                $authorName = trim($authorName);

                if ($authorName !== '') {
                    $authorIds[] = Author::firstOrCreate(['name' => $authorName])->id;
                }
            }

            $book->authors()->syncWithoutDetaching($authorIds);
        });
    }

    private function findMatchingBookByTitleAndAuthor(GoogleBooksService $googleBooksService): ?Book
    {
        $tokens = preg_split('/[^a-z0-9]+/', mb_strtolower(Str::ascii($this->title))) ?: [];
        $tokens = array_values(array_unique(array_filter(
            $tokens,
            fn (string $token): bool => strlen($token) >= 4
        )));

        if ($tokens === []) {
            return null;
        }

        $candidates = Book::with('authors')
            ->where(function ($query) use ($tokens): void {
                foreach ($tokens as $token) {
                    $query->orWhere('title', 'like', "%{$token}%");
                }
            })
            ->get();
        $expectedAuthors = array_filter(array_map(
            fn (string $author): string => $this->normalize($author),
            $this->authorNames
        ));
        $bestBook = null;
        $bestScore = 0.0;
        $ambiguous = false;

        foreach ($candidates as $candidate) {
            $candidateAuthors = $candidate->authors
                ->map(fn (Author $author): string => $this->normalize($author->name));

            if ($candidateAuthors->intersect($expectedAuthors)->isEmpty()) {
                continue;
            }

            $score = $googleBooksService->titleSimilarity($this->title, $candidate->title);

            if ($score === null) {
                continue;
            }

            if ($score > $bestScore) {
                $bestBook = $candidate;
                $bestScore = $score;
                $ambiguous = false;
            } elseif (
                $score === $bestScore
                && $bestBook !== null
                && $this->normalize($candidate->title) !== $this->normalize($bestBook->title)
            ) {
                $ambiguous = true;
            }
        }

        return $ambiguous ? null : $bestBook;
    }

    private function normalize(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower(Str::ascii($value))) ?? '';
    }
}
