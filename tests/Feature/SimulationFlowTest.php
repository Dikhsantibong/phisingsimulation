<?php

namespace Tests\Feature;

use App\Enums\BehaviorStatus;
use App\Enums\RespondentStatus;
use App\Enums\SimulationTheme;
use App\Models\Respondent;
use App\Models\SimulationEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SimulationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_clicking_the_link_records_first_access_and_device_metadata(): void
    {
        $respondent = Respondent::factory()->sent()->create();

        $response = $this->post(
            route('simulation.opened', ['respondent' => $respondent->session_token]),
            [],
            ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605 Safari/604'],
        );

        $response->assertNoContent();

        $event = $respondent->simulationEvent()->first();
        $this->assertNotNull($event->first_access_at);
        $this->assertSame('mobile', $event->device_type->value);
        $this->assertSame('iOS', $event->os_name);
        $this->assertSame('Safari', $event->browser_name);
        $this->assertSame(RespondentStatus::Clicked, $respondent->fresh()->status);
    }

    public function test_ip_address_is_stored_hashed_not_raw(): void
    {
        $respondent = Respondent::factory()->sent()->create();

        $this->post(route('simulation.opened', ['respondent' => $respondent->session_token]));

        $event = $respondent->simulationEvent()->first();
        $this->assertNotNull($event->ip_hash);
        $this->assertNotSame('127.0.0.1', $event->ip_hash);
        $this->assertSame(64, strlen($event->ip_hash)); // sha256 hex length
    }

    public function test_submitting_the_fake_form_is_recorded_as_risky(): void
    {
        $respondent = Respondent::factory()->clicked()->create();

        $this->post(route('simulation.behavior', ['respondent' => $respondent->session_token]), [
            'action' => 'submit',
            'keystroke_detected' => false,
        ])->assertRedirect(route('simulation.reveal', ['respondent' => $respondent->session_token]));

        $event = $respondent->simulationEvent()->first();
        $this->assertSame(BehaviorStatus::Berisiko, $event->behavior_status);
        $this->assertTrue($event->keystroke_detected);
        $this->assertNotNull($event->response_at);
        $this->assertSame(RespondentStatus::CompletedBehavior, $respondent->fresh()->status);
    }

    public function test_declining_without_typing_is_recorded_as_alert(): void
    {
        $respondent = Respondent::factory()->clicked()->create();

        $this->post(route('simulation.behavior', ['respondent' => $respondent->session_token]), [
            'action' => 'reject',
            'keystroke_detected' => false,
        ]);

        $this->assertSame(BehaviorStatus::Waspada, $respondent->simulationEvent()->first()->behavior_status);
    }

    public function test_declining_after_typing_is_recorded_as_neutral(): void
    {
        $respondent = Respondent::factory()->clicked()->create();

        $this->post(route('simulation.behavior', ['respondent' => $respondent->session_token]), [
            'action' => 'reject',
            'keystroke_detected' => true,
        ]);

        $this->assertSame(BehaviorStatus::Netral, $respondent->simulationEvent()->first()->behavior_status);
    }

    public function test_behavior_endpoint_rejects_unknown_actions(): void
    {
        $respondent = Respondent::factory()->clicked()->create();

        $this->post(route('simulation.behavior', ['respondent' => $respondent->session_token]), [
            'action' => 'steal-password',
            'keystroke_detected' => true,
        ])->assertSessionHasErrors('action');
    }

    public function test_reveal_page_is_shown_before_the_questionnaire(): void
    {
        config()->set('services.simulation.tally_url', 'https://tally.so/r/abc123');
        $respondent = Respondent::factory()->create();

        $this->get(route('simulation.reveal', ['respondent' => $respondent->session_token]))
            ->assertOk();
    }

    /**
     * Someone who rejected from the email never saw the portal, so the result
     * text must not claim they recognised the site.
     */
    public function test_result_pages_know_when_the_respondent_rejected_from_the_message(): void
    {
        $respondent = Respondent::factory()->sent()->create();

        $this->followingRedirects()
            ->get(route('simulation.access', ['respondent' => $respondent->session_token, 'action' => 'reject']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('phishing/reveal')
                ->where('rejectedFromMessage', true)
                ->where('simulationCompleted', true));

        $respondent->update(['status' => RespondentStatus::Finished]);

        $this->get(route('simulation.completed', ['respondent' => $respondent->session_token]))
            ->assertInertia(fn (Assert $page) => $page->where('rejectedFromMessage', true));
    }

    public function test_rejecting_on_the_portal_is_not_treated_as_rejecting_from_the_message(): void
    {
        $respondent = Respondent::factory()->clicked()->create();

        $this->followingRedirects()
            ->post(route('simulation.behavior', ['respondent' => $respondent->session_token]), [
                'action' => 'reject',
                'keystroke_detected' => false,
            ])
            ->assertInertia(fn (Assert $page) => $page->where('rejectedFromMessage', false));
    }

    /**
     * The thank-you banner must not say the simulation was finished by someone
     * who only filled the questionnaire.
     */
    public function test_the_material_page_knows_when_only_the_questionnaire_was_completed(): void
    {
        $respondent = Respondent::factory()->create(['status' => RespondentStatus::CompletedQuestionnaire]);
        SimulationEvent::factory()->for($respondent)->create();

        $this->get(route('simulation.reveal', ['respondent' => $respondent->session_token, 'completed' => 'true']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('isCompleted', true)
                ->where('simulationCompleted', false));
    }

    /**
     * The education material names the two buttons, which differ per theme.
     */
    #[DataProvider('themeButtonLabels')]
    public function test_reveal_receives_the_button_labels_of_the_respondents_theme(SimulationTheme $theme, string $primaryLabel): void
    {
        $respondent = Respondent::factory()->create(['theme' => $theme]);

        $this->get(route('simulation.reveal', ['respondent' => $respondent->session_token]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('content.cta_primary_label', $primaryLabel)
                ->where('content.cta_secondary_label', 'Tolak Aktivitas Ini'));
    }

    /**
     * @return array<string, array{SimulationTheme, string}>
     */
    public static function themeButtonLabels(): array
    {
        return [
            'e-learning' => [SimulationTheme::Elearning, 'Verifikasi Akun Sekarang'],
            'tka' => [SimulationTheme::Tka, 'Lihat Hasil TKA'],
            'grades' => [SimulationTheme::PengumumanNilaiTugas, 'Lihat Nilai/Tugas'],
        ];
    }

    /**
     * The Tally URL must prefill the "session_token" hidden field (so the
     * webhook/import can match the submission back to this respondent) and
     * the "jenis_tindakan" hidden field (so the researcher can see the
     * final action directly in the Tally dataset too).
     */
    public function test_the_questionnaire_url_prefills_session_token_and_jenis_tindakan(): void
    {
        config()->set('services.simulation.tally_url', 'https://tally.so/r/abc123');

        $respondent = Respondent::factory()->create();
        SimulationEvent::factory()->for($respondent)->create(['last_action' => 'submit']);

        $response = $this->get(route('simulation.reveal', ['respondent' => $respondent->session_token]));

        $response->assertInertia(fn (Assert $page) => $page->where(
            'questionnaireUrl',
            'https://tally.so/r/abc123?session_token='.$respondent->session_token.'&jenis_tindakan=Submit+Form+%28Verifikasi%29',
        ));
    }
}
