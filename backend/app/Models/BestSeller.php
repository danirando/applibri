<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BestSeller extends Model
{
    use HasFactory;

    protected $fillable = [
        'book_id',
        'list_name',
        'rank',
        'week_date',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'week_date' => 'date',
            'rank' => 'integer',
        ];
    }

    public static function syncForListDate(int $bookId, string $listName, int $rank, string $weekDate): self
    {
        $bestSeller = static::query()
            ->where('book_id', $bookId)
            ->where('list_name', $listName)
            ->whereDate('week_date', $weekDate)
            ->first();

        if ($bestSeller === null) {
            return static::create([
                'book_id' => $bookId,
                'list_name' => $listName,
                'rank' => $rank,
                'week_date' => $weekDate,
            ]);
        }

        $bestSeller->rank = $rank;
        $bestSeller->week_date = $weekDate;
        $bestSeller->save();

        return $bestSeller;
    }

    /**
     * The book that belongs to the best seller record.
     */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }
}
