<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_stats', function (Blueprint $table) {
            $table->json('tag_counts_as_driver')->nullable()->after('rating_count_as_driver');
            $table->json('tag_counts_as_passenger')->nullable()->after('rating_count_as_passenger');
        });

        DB::table('rating_tags')->where('tag', 'great_company')->update(['tag' => 'friendly']);
        DB::table('rating_tags')->whereIn('tag', ['comfortable', 'would_ride_again'])->delete();
        DB::table('rating_tags')
            ->whereIn('tag', ['safe_driving', 'clean_car'])
            ->whereIn('rating_id', DB::table('ratings')->where('direction', 'driver_to_passenger')->select('id'))
            ->delete();

        $subjects = [
            'tag_counts_as_driver' => ['passenger_to_driver', ['on_time', 'safe_driving', 'clean_car', 'friendly', 'quiet']],
            'tag_counts_as_passenger' => ['driver_to_passenger', ['on_time', 'ready_at_pickup', 'friendly', 'quiet']],
        ];

        foreach ($subjects as $column => [$direction, $tags]) {
            $rows = DB::table('rating_tags')
                ->join('ratings', 'ratings.id', '=', 'rating_tags.rating_id')
                ->where('ratings.direction', $direction)
                ->where('ratings.kind', 'completed_ride')
                ->whereNotNull('ratings.visible_at')
                ->where('ratings.moderation_status', '!=', 'hidden')
                ->whereNull('ratings.deleted_at')
                ->groupBy('ratings.reviewed_user_id', 'rating_tags.tag')
                ->select('ratings.reviewed_user_id', 'rating_tags.tag', DB::raw('count(*) as total'))
                ->get()
                ->groupBy('reviewed_user_id');

            foreach ($rows as $userId => $counted) {
                $counts = array_fill_keys($tags, 0);

                foreach ($counted as $row) {
                    if (array_key_exists($row->tag, $counts)) {
                        $counts[$row->tag] = (int) $row->total;
                    }
                }

                DB::table('user_stats')->where('user_id', $userId)->update([$column => json_encode($counts)]);
            }
        }
    }

    public function down(): void
    {
        DB::table('rating_tags')->whereIn('tag', ['ready_at_pickup', 'quiet'])->delete();
        DB::table('rating_tags')->where('tag', 'friendly')->update(['tag' => 'great_company']);

        Schema::table('user_stats', function (Blueprint $table) {
            $table->dropColumn(['tag_counts_as_driver', 'tag_counts_as_passenger']);
        });
    }
};
