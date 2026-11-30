<?php

namespace Tests\Feature;

use App\Enums\BehaviorStatus;
use App\Enums\ReminderType;
use App\Enums\RespondentStatus;
use App\Models\ReminderLog;
use App\Models\Respondent;
use App\Models\SimulationEvent;
use App\Models\User;
use App\Services\ReminderScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Chat apps fetch a link to preview it, without anyone opening it. Only the
 * portal's own call, made by its scripts in a browser, counts as access.
 */
class PortalOpenedTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function previewUserAgents(): array
    {
        return [
            'whatsapp preview' => ['WhatsApp/2.23.20.0 A'],
            'facebook crawler' => ['facebookexternalhit/1.1'],
            'fetch posing as a browser' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36'],
        ];
    }

    #[DataProvider('previewUserAgents')]
    public function test_fetching_the_link_does_not_count_as_access(string $userAgent): void
    {
        $respondent = $this->sentRespondent();

        $this->get(route('simulation.access', ['respondent' => $respondent->session_token]), ['User-Agent' => $userAgent])
            ->assertInertia(fn (Assert $page) => $page->component('phishing/portal'));

        $this->assertSame(RespondentStatus::Sent, $respondent->fresh()->status);
        $this->assertNull($respondent->simulationEvent->fresh()->first_access_at);
    }

    public function test_the_never_accessed_reminder_stays_after_the_link_is_only_fetched(): void
    {
        config(['services.simulation.ignored_after_hours' => 1]);
        $respondent = $this->sentRespondent();
        $reminder = ReminderLog::factory()->for($respondent)->create([
            'reminder_type' => ReminderType::SimulasiDiabaikan,
        ]);

        $this->get(route('simulation.access', ['respondent' => $respondent->session_token]));
        app(ReminderScheduler::class)->run();

        $this->actingAs(User::factory()->create())
            ->get(route('reminders.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('reminders.data', 1)
                ->where('reminders.data.0.id', $reminder->id));
        $this->assertSame(0, $respondent->reminderLogs()->where('reminder_type', ReminderType::PortalDiabaikan)->count());
    }

    public function test_the_portal_reporting_itself_open_records_the_access_once(): void
    {
        $respondent = $this->sentRespondent();
        $this->freezeSecond();

        $this->open($respondent)->assertNoContent();
        $firstAccess = $respondent->simulationEvent->fresh()->first_access_at;

        $this->travel(5)->minutes();
        $this->open($respondent)->assertNoContent();

        $this->assertSame(RespondentStatus::Clicked, $respondent->fresh()->status);
        $this->assertTrue($firstAccess->equalTo($respondent->simulationEvent->fresh()->first_access_at));
    }

    public function test_an_open_report_after_the_simulation_changes_nothing(): void
    {
        $respondent = Respondent::factory()->create(['status' => RespondentStatus::CompletedBehavior]);
        $event = SimulationEvent::factory()->for($respondent)->risky()->create();

        $this->open($respondent)->assertNoContent();

        $this->assertSame(RespondentStatus::CompletedBehavior, $respondent->fresh()->status);
        $this->assertSame(BehaviorStatus::Berisiko, $event->fresh()->behavior_status);
        $this->assertTrue($event->first_access_at->equalTo($event->fresh()->first_access_at));
    }

    private function sentRespondent(): Respondent
    {
        $respondent = Respondent::factory()->sent()->create();
        $respondent->simulationEvent()->create(['sent_at' => now()->subHours(2)]);

        return $respondent;
    }

    private function open(Respondent $respondent)
    {
        return $this->post(route('simulation.opened', ['respondent' => $respondent->session_token]));
    }
}
