<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array COMMITMENT = ['trial' => 'one_ride', 'recurring' => 'every_week'];

    private const array ROLE = ['trial' => 'one_ride', 'member' => 'every_week'];

    public function up(): void
    {
        foreach (self::COMMITMENT as $from => $to) {
            DB::table('seat_requests')->where('commitment', $from)->update(['commitment' => $to]);
        }

        foreach (self::ROLE as $from => $to) {
            DB::table('group_members')->where('role', $from)->update(['role' => $to]);
        }
    }

    public function down(): void
    {
        foreach (self::COMMITMENT as $from => $to) {
            DB::table('seat_requests')->where('commitment', $to)->update(['commitment' => $from]);
        }

        foreach (self::ROLE as $from => $to) {
            DB::table('group_members')->where('role', $to)->update(['role' => $from]);
        }
    }
};
