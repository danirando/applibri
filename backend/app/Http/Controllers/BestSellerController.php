<?php

namespace App\Http\Controllers;

use App\Http\Resources\BestSellerResource;
use App\Http\Resources\BookResource;
use App\Models\BestSeller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

class BestSellerController extends Controller
{
    private const APPLE_LIST = 'apple-it-ebooks';

    private const POPULAR_LIST = 'popular';

    /**
     * Display the latest Apple Books Italia ranking.
     */
    public function index(): JsonResponse
    {
        $latestWeekDate = BestSeller::query()
            ->where('list_name', self::APPLE_LIST)
            ->max('week_date');

        if ($latestWeekDate === null) {
            return response()->json([
                'week_date' => null,
                'data' => (object) [],
            ]);
        }

        $latestWeekDate = Carbon::parse($latestWeekDate)->toDateString();
        $bestSellers = BestSeller::with(['book.authors', 'book.genres'])
            ->where('list_name', self::APPLE_LIST)
            ->whereDate('week_date', $latestWeekDate)
            ->orderBy('rank', 'asc')
            ->limit(6)
            ->get();

        return response()->json([
            'week_date' => [self::APPLE_LIST => $latestWeekDate],
            'data' => [
                self::APPLE_LIST => BestSellerResource::collection($bestSellers),
            ],
        ]);
    }

    /**
     * Display the latest Open Library popular books for the home page.
     */
    public function popular(): AnonymousResourceCollection
    {
        $latestWeekDate = BestSeller::query()
            ->where('list_name', self::POPULAR_LIST)
            ->max('week_date');

        if ($latestWeekDate === null) {
            return BookResource::collection(collect())
                ->additional(['week_date' => [self::POPULAR_LIST => null]]);
        }

        $latestWeekDate = Carbon::parse($latestWeekDate)->toDateString();
        $books = BestSeller::with('book.authors')
            ->where('list_name', self::POPULAR_LIST)
            ->whereDate('week_date', $latestWeekDate)
            ->orderBy('rank', 'asc')
            ->limit(6)
            ->get()
            ->map(static fn (BestSeller $bestSeller) => $bestSeller->book)
            ->filter()
            ->values();

        return BookResource::collection($books)
            ->additional(['week_date' => [self::POPULAR_LIST => $latestWeekDate]]);
    }
}
