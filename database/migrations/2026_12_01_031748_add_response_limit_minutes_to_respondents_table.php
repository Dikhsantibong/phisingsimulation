<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('respondents', function (Blueprint $table) {
            // The "Batas Waktu Respon" chosen when sending; expires_at moves
            // on every resend, so the length cannot be derived from it later.
            $table->unsignedInteger('response_limit_minutes')->nullable()->after('expires_at');
        });

        DB::table('respondents')
            ->whereNotNull('expires_at')
            ->whereNotNull('created_at')
            ->select(['id', 'created_at', 'expires_at'])
            ->lazyById()
            ->each(function (object $row): void {
                $seconds = Carbon::parse($row->created_at)->diffInSeconds(Carbon::parse($row->expires_at));

                DB::table('respondents')
                    ->where('id', $row->id)
                    ->update(['response_limit_minutes' => max(0, (int) round($seconds / 60))]);
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('respondents', function (Blueprint $table) {
            $table->dropColumn('response_limit_minutes');
        });
    }
};
