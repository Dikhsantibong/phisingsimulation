<?php

namespace Tests\Feature;

use App\Enums\BehaviorStatus;
use App\Enums\RespondentStatus;
use App\Models\Respondent;
use App\Models\SimulationEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FirstResultLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_second_action_keeps_the_first_result_and_tells_the_respondent(): void
    {
        $respondent = Respondent::factory()->sent()->create(['class_group' => 'XII IPA 1']);

        $this->act($respondent, 'submit')
            ->assertRedirect(route('simulation.reveal', ['respondent' => $respondent->session_token]))
            ->assertSessionMissing('alreadyRecorded');

        $this->followingRedirects();
        $this->act($respondent, 'reject', ['kelas' => 'X IPS 9'])
            ->assertInertia(fn (Assert $page) => $page
                ->component('phishing/reveal')
                ->where('alreadyRecorded', true)
                ->where('behavior_status', BehaviorStatus::Berisiko->value));

        $this->assertSame('submit', $respondent->simulationEvent->fresh()->last_action);
        $this->assertSame('XII IPA 1', $respondent->fresh()->class_group);
    }

    /**
     * @return array<string, array{RespondentStatus}>
     */
    public static function questionnaireDoneStatuses(): array
    {
        return [
            'questionnaire only' => [RespondentStatus::CompletedQuestionnaire],
            'simulation and questionnaire' => [RespondentStatus::Finished],
        ];
    }

    #[DataProvider('questionnaireDoneStatuses')]
    public function test_a_stale_portal_tab_changes_nothing_after_the_questionnaire(RespondentStatus $status): void
    {
        $respondent = Respondent::factory()->create(['status' => $status]);
        SimulationEvent::factory()->for($respondent)->create();

        $this->followingRedirects();
        $this->act($respondent, 'submit')
            ->assertInertia(fn (Assert $page) => $page
                ->component('phishing/completed')
                ->where('alreadyRecorded', true)
                ->where('behavior_status', BehaviorStatus::TidakMerespons->value));

        $this->assertSame($status, $respondent->fresh()->status);
        $this->assertNull($respondent->simulationEvent->fresh()->response_at);
    }

    #[DataProvider('questionnaireDoneStatuses')]
    public function test_the_link_opens_the_completed_page_without_a_notice(RespondentStatus $status): void
    {
        $respondent = Respondent::factory()->create(['status' => $status]);

        $this->followingRedirects()
            ->get(route('simulation.access', ['respondent' => $respondent->session_token]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('phishing/completed')
                ->where('alreadyRecorded', false)
                ->where('simulationCompleted', false));
    }

    #[DataProvider('questionnaireDoneStatuses')]
    public function test_rejecting_from_the_message_after_finishing_shows_the_notice(RespondentStatus $status): void
    {
        $respondent = Respondent::factory()->create(['status' => $status]);

        $this->followingRedirects()
            ->get(route('simulation.access', ['respondent' => $respondent->session_token, 'action' => 'reject']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('phishing/completed')
                ->where('alreadyRecorded', true));

        $this->assertNull($respondent->simulationEvent()->first());
    }

    public function test_reopening_the_link_after_the_simulation_shows_the_saved_result(): void
    {
        $respondent = Respondent::factory()->create(['status' => RespondentStatus::CompletedBehavior]);
        SimulationEvent::factory()->for($respondent)->risky()->create();

        $this->followingRedirects()
            ->get(route('simulation.access', ['respondent' => $respondent->session_token, 'action' => 'reject']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('phishing/reveal')
                ->where('alreadyRecorded', true)
                ->where('behavior_status', BehaviorStatus::Berisiko->value));
    }

    /**
     * @param  array<string, string>  $extra
     */
    private function act(Respondent $respondent, string $action, array $extra = [])
    {
        return $this->post(route('simulation.behavior', ['respondent' => $respondent->session_token]), [
            'action' => $action,
            'keystroke_detected' => false,
            ...$extra,
        ]);
    }
}
