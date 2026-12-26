<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicateGroups = DB::table('best_sellers')
            ->select('book_id', 'list_name')
            ->selectRaw('DATE(week_date) as normalized_week_date, MIN(id) as keeper_id, MIN(rank) as best_rank')
            ->groupBy('book_id', 'list_name')
            ->groupByRaw('DATE(week_date)')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicateGroups as $group) {
            DB::table('best_sellers')
                ->where('id', $group->keeper_id)
                ->update(['rank' => $group->best_rank]);

            DB::table('best_sellers')
                ->where('book_id', $group->book_id)
                ->where('list_name', $group->list_name)
                ->whereDate('week_date', $group->normalized_week_date)
                ->where('id', '!=', $group->keeper_id)
                ->delete();
        }

        Schema::table('best_sellers', function (Blueprint $table) {
            $table->unique(
                ['book_id', 'list_name', 'week_date'],
                'best_sellers_book_list_date_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('best_sellers', function (Blueprint $table) {
            $table->dropUnique('best_sellers_book_list_date_unique');
        });
    }
};
