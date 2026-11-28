<?php

use App\Domains\Shared\Enums\Weekday;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waitlist_entries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('seat_request_id')->constrained('seat_requests')->cascadeOnDelete();
            $table->foreignUlid('commute_offer_id')->constrained('commute_offers')->cascadeOnDelete();
            $table->string('weekday', 3);
            $table->dateTime('joined_at');

            $table->unique(['seat_request_id', 'weekday']);
            $table->index(['commute_offer_id', 'weekday', 'joined_at']);
        });

        DB::table('seat_requests')
            ->leftJoin('scheduled_trips', 'scheduled_trips.id', '=', 'seat_requests.scheduled_trip_id')
            ->where('seat_requests.status', 'waitlisted')
            ->orderBy('seat_requests.id')
            ->select([
                'seat_requests.id', 'seat_requests.commute_offer_id', 'seat_requests.requested_days_mask',
                'seat_requests.displaced_at', 'seat_requests.paused_at', 'seat_requests.responded_at',
                'seat_requests.created_at', 'scheduled_trips.trip_date',
            ])
            ->chunk(500, function ($requests): void {
                $rows = [];

                foreach ($requests as $request) {
                    $days = $request->trip_date !== null
                        ? [Weekday::of(CarbonImmutable::parse($request->trip_date))]
                        : Weekday::inMask($request->requested_days_mask ?? 127);

                    foreach ($days as $day) {
                        $rows[] = [
                            'id' => (string) Str::ulid(),
                            'seat_request_id' => $request->id,
                            'commute_offer_id' => $request->commute_offer_id,
                            'weekday' => $day->value,
                            'joined_at' => $request->displaced_at ?? $request->paused_at ?? $request->responded_at ?? $request->created_at,
                        ];
                    }
                }

                DB::table('waitlist_entries')->insertOrIgnore($rows);
            });

        Schema::table('seat_requests', function (Blueprint $table) {
            $table->dropColumn('waitlist_position');
        });
    }

    public function down(): void
    {
        Schema::table('seat_requests', function (Blueprint $table) {
            $table->smallInteger('waitlist_position')->nullable()->after('status');
        });

        Schema::dropIfExists('waitlist_entries');
    }
};
