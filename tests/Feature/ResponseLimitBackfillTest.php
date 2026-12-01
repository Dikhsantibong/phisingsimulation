<?php

namespace Tests\Feature;

use App\Models\Respondent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ResponseLimitBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_respondents_get_their_time_limit_from_the_deadline(): void
    {
        $this->freezeSecond();
        $migration = require database_path('migrations/2026_12_01_031748_add_response_limit_minutes_to_respondents_table.php');
        $migration->down();

        // created_at is written a moment after the deadline was calculated.
        $limited = Respondent::factory()->create([
            'created_at' => now()->addSecond(),
            'expires_at' => now()->addMinutes(5),
        ]);
        $unlimited = Respondent::factory()->create(['expires_at' => null]);

        $migration->up();

        $this->assertSame(5, $limited->fresh()->response_limit_minutes);
        $this->assertNull($unlimited->fresh()->response_limit_minutes);
    }
}
