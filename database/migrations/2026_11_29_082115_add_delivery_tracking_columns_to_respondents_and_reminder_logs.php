<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('respondents', function (Blueprint $table) {
            // Why the last send attempt did not complete; null once it did.
            $table->text('send_error')->nullable();
        });

        Schema::table('reminder_logs', function (Blueprint $table) {
            $table->timestamp('simulation_resent_at')->nullable();
            $table->timestamp('questionnaire_sent_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('respondents', function (Blueprint $table) {
            $table->dropColumn('send_error');
        });

        Schema::table('reminder_logs', function (Blueprint $table) {
            $table->dropColumn(['simulation_resent_at', 'questionnaire_sent_at']);
        });
    }
};
