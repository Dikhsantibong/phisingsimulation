<?php

namespace Tests\Feature;

use App\Enums\BehaviorStatus;
use App\Enums\ReminderType;
use App\Enums\RespondentStatus;
use App\Mail\SimulationPhishingMail;
use App\Models\Respondent;
use App\Models\SimulationCampaign;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The whole path of an email respondent: sent from the panel, then picked up
 * by the reminder heartbeat that ordinary page visits drive.
 */
class EmailReminderPathTest extends TestCase
{
    use RefreshDatabase;

    private User $researcher;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.simulation.auto_reminders_enabled', true);
        config()->set('services.simulation.reminder_run_interval_minutes', 1);
        config()->set('services.simulation.ignored_after_hours', 12);
        Mail::fake();
        $this->freezeSecond();
        $this->researcher = User::factory()->create(['research_key_hash' => Hash::make('kunci-riset')]);
    }

    public function test_an_unopened_email_is_listed_once_the_time_limit_passes(): void
    {
        $respondent = $this->sendByEmail(timeLimit: 30);

        $this->travel(25)->minutes();
        $this->assertListedReminders([]);

        $this->travel(5)->minutes();
        $this->assertListedReminders([ReminderType::SimulasiDiabaikan]);
        $this->assertSame(BehaviorStatus::TidakMerespons, $respondent->fresh()->simulationEvent->behavior_status);
    }

    public function test_an_unopened_email_without_a_time_limit_is_listed_after_the_default_period(): void
    {
        $this->sendByEmail();

        $this->travel(11)->hours();
        $this->assertListedReminders([]);

        $this->travel(60)->minutes();
        $this->assertListedReminders([ReminderType::SimulasiDiabaikan]);
    }

    public function test_an_opened_link_with_no_further_action_is_listed_once_the_time_limit_passes(): void
    {
        $respondent = $this->sendByEmail(timeLimit: 30);
        $this->openPortal($respondent);

        $this->travel(25)->minutes();
        $this->assertListedReminders([]);

        $this->travel(5)->minutes();
        $this->assertListedReminders([ReminderType::PortalDiabaikan]);
        $this->assertSame(RespondentStatus::Clicked, $respondent->fresh()->status);
        $this->assertSame(BehaviorStatus::TidakMerespons, $respondent->fresh()->simulationEvent->behavior_status);
    }

    public function test_an_opened_link_without_a_time_limit_is_listed_after_the_default_period(): void
    {
        $respondent = $this->sendByEmail();
        $this->travel(2)->hours();
        $this->openPortal($respondent);

        // Counted from when the link was opened, not from when it was sent.
        $this->travel(11)->hours();
        $this->assertListedReminders([]);

        $this->travel(60)->minutes();
        $this->assertListedReminders([ReminderType::PortalDiabaikan]);
    }

    public function test_opening_the_link_late_replaces_the_unopened_reminder(): void
    {
        $respondent = $this->sendByEmail(timeLimit: 30);
        $this->travel(31)->minutes();
        $this->assertListedReminders([ReminderType::SimulasiDiabaikan]);

        $this->openPortal($respondent);

        $this->assertListedReminders([ReminderType::PortalDiabaikan]);
    }

    public function test_sending_stores_the_chosen_time_limit_in_minutes(): void
    {
        $respondent = $this->sendByEmail(timeLimit: 2, timeLimitUnit: 'hours');

        $this->assertSame(120, $respondent->response_limit_minutes);
        $this->assertTrue($respondent->expires_at->equalTo(now()->addHours(2)));
    }

    private function sendByEmail(?int $timeLimit = null, string $timeLimitUnit = 'minutes'): Respondent
    {
        $this->actingAs($this->researcher)->post(route('send-simulation.store'), [
            'research_key' => 'kunci-riset',
            'campaign_id' => SimulationCampaign::factory()->targeted()->create()->id,
            'time_limit_value' => $timeLimit,
            'time_limit_unit' => $timeLimitUnit,
            'respondents' => [['name' => 'Siswa Email', 'channel' => 'email', 'email' => 'siswa@example.test']],
        ])->assertSessionHasNoErrors();

        Mail::assertSent(SimulationPhishingMail::class);
        auth()->logout();

        return Respondent::query()->sole();
    }

    private function openPortal(Respondent $respondent): void
    {
        $this->get(route('simulation.access', ['respondent' => $respondent->session_token]))->assertOk();
        $this->post(route('simulation.opened', ['respondent' => $respondent->session_token]))->assertNoContent();
    }

    /**
     * Visit the reminder page twice, a scan interval later: the scan runs
     * after the first response, so the second one shows its result.
     *
     * @param  array<int, ReminderType>  $expected
     */
    private function assertListedReminders(array $expected): void
    {
        $this->travel(61)->seconds();
        $this->actingAs($this->researcher)->get(route('reminders.index'))->assertOk();

        $this->get(route('reminders.index'))->assertInertia(fn (Assert $page) => $page->where(
            'reminders.data',
            fn ($rows) => collect($rows)->pluck('reminder_type')->all()
                === array_map(fn (ReminderType $type) => $type->value, $expected),
        ));

        auth()->logout();
    }
}
