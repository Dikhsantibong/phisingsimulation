<?php

namespace Tests\Feature;

use App\Enums\RespondentStatus;
use App\Models\Respondent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The completion page is a single page with two titles, chosen by
 * `simulationCompleted`: true is "Rangkaian Riset Selesai", false is
 * "Pengisian Kuesioner Selesai". These tests drive the real requests that lead
 * there, through both ways a questionnaire answer reaches the system.
 */
class CompletionPageTitleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, bool, string}>
     */
    public static function journeys(): array
    {
        $journeys = [
            'never opened the link' => ['none', false],
            'opened the portal without pressing anything' => ['opened', false],
            'submitted the portal form' => ['submit', true],
            'rejected on the portal' => ['reject', true],
            'rejected from the email' => ['reject_email', true],
        ];

        $cases = [];

        foreach ($journeys as $name => [$action, $simulationCompleted]) {
            foreach (['webhook', 'csv'] as $source) {
                $cases["{$name}, via {$source}"] = [$action, $simulationCompleted, $source];
            }
        }

        return $cases;
    }

    #[DataProvider('journeys')]
    public function test_the_title_follows_whether_the_simulation_was_done(string $action, bool $simulationCompleted, string $source): void
    {
        $respondent = Respondent::factory()->sent()->create();
        $respondent->simulationEvent()->create(['sent_at' => now()]);
        $token = ['respondent' => $respondent->session_token];

        $this->act($respondent, $action);

        $this->get(route('simulation.completed', $token))
            ->assertRedirect(route('simulation.access', $token));

        $this->submitQuestionnaire($respondent, $source);

        $this->assertSame(
            $simulationCompleted ? RespondentStatus::Finished : RespondentStatus::CompletedQuestionnaire,
            $respondent->fresh()->status,
        );
        $this->assertTitleCondition($respondent, $simulationCompleted);

        // Trying the simulation afterwards must not change which title shows.
        $this->post(route('simulation.behavior', $token), ['action' => 'submit', 'keystroke_detected' => true]);
        $this->get(route('simulation.access', [...$token, 'action' => 'reject']));

        $this->assertTitleCondition($respondent, $simulationCompleted);
    }

    private function act(Respondent $respondent, string $action): void
    {
        $token = ['respondent' => $respondent->session_token];

        match ($action) {
            'none' => null,
            'opened' => $this->post(route('simulation.opened', $token)),
            'reject_email' => $this->get(route('simulation.access', [...$token, 'action' => 'reject'])),
            default => $this->post(route('simulation.behavior', $token), ['action' => $action, 'keystroke_detected' => false]),
        };
    }

    private function submitQuestionnaire(Respondent $respondent, string $source): void
    {
        if ($source === 'webhook') {
            $this->postJson(route('webhooks.tally'), [
                'data' => [
                    'submissionId' => 'sub-1',
                    'fields' => [
                        ['key' => 'session_token', 'label' => 'session_token', 'value' => $respondent->session_token],
                        ['key' => 'K1', 'label' => 'K1', 'value' => 'jawaban'],
                    ],
                ],
            ])->assertOk();

            return;
        }

        $file = UploadedFile::fake()->createWithContent(
            'tally.csv',
            "Submission ID,session_token,K1\nsub-1,{$respondent->session_token},jawaban\n",
        );

        $this->actingAs(User::factory()->create())
            ->post(route('export.import-tally'), ['file' => $file])
            ->assertRedirect();
    }

    private function assertTitleCondition(Respondent $respondent, bool $simulationCompleted): void
    {
        $this->followingRedirects()
            ->get(route('simulation.access', ['respondent' => $respondent->session_token]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('phishing/completed')
                ->where('simulationCompleted', $simulationCompleted));

        $this->followRedirects = false;
    }
}
