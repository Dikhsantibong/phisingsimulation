<?php

namespace Tests\Feature;

use App\Enums\CompletionStatus;
use App\Models\QuestionnaireResult;
use App\Models\Respondent;
use App\Models\SimulationEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardQuestionnaireCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_questionnaire_completed_counts_unique_respondents_not_raw_rows(): void
    {
        $respondentWithTwoSubmissions = Respondent::factory()->create();
        QuestionnaireResult::factory()->for($respondentWithTwoSubmissions)->create([
            'completion_status' => CompletionStatus::Selesai,
        ]);
        QuestionnaireResult::factory()->for($respondentWithTwoSubmissions)->create([
            'completion_status' => CompletionStatus::Selesai,
        ]);

        $respondentStillUnfinished = Respondent::factory()->create();
        QuestionnaireResult::factory()->for($respondentStillUnfinished)->create([
            'completion_status' => CompletionStatus::BelumSelesai,
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('stats.questionnaireCompleted', 1));
    }

    public function test_behavior_breakdown_counts_non_responders_instead_of_always_zero(): void
    {
        // Default factory state: TidakMerespons with response_at null.
        SimulationEvent::factory()->count(2)->create();
        SimulationEvent::factory()->risky()->create();

        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('behaviorBreakdown', fn ($breakdown) => collect($breakdown)
                    ->firstWhere('key', 'tidak_merespons')['value'] === 2
                )
            );
    }
}
