<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
            // WhatsApp messages sent from the Pengingat page.
            $table->unsignedInteger('simulation_resend_count')->default(0);
            $table->unsignedInteger('questionnaire_send_count')->default(0);
        });

        // Earlier sends only left their latest time on each reminder row, so
        // the distinct times are the fewest sends that can have happened.
        $columns = [
            'simulation_resent_at' => 'simulation_resend_count',
            'questionnaire_sent_at' => 'questionnaire_send_count',
        ];

        foreach ($columns as $sentAt => $count) {
            DB::table('reminder_logs')
                ->whereNotNull($sentAt)
                ->selectRaw("respondent_id, count(distinct {$sentAt}) as total")
                ->groupBy('respondent_id')
                ->orderBy('respondent_id')
                ->each(fn (object $row) => DB::table('respondents')
                    ->where('id', $row->respondent_id)
                    ->update([$count => $row->total]));
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('respondents', function (Blueprint $table) {
            $table->dropColumn(['simulation_resend_count', 'questionnaire_send_count']);
        });
    }
};
