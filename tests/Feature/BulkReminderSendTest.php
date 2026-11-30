<?php

namespace Tests\Feature;

use App\Enums\ReminderType;
use App\Models\ReminderLog;
use App\Models\Respondent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BulkReminderSendTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.fonnte.token' => 'fake-token',
            'services.fonnte.endpoint' => 'https://api.fonnte.com/send',
        ]);
    }

    public function test_every_selected_respondent_gets_the_chosen_message(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true])]);
        $reminders = ReminderLog::factory()->count(3)->create();

        $this->sendSelected($reminders->pluck('id')->all(), 'simulation')
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', 'Pesan simulasi terkirim ke 3 responden.');

        Http::assertSentCount(3);
        $reminders->each(function (ReminderLog $reminder) {
            $this->assertNotNull($reminder->fresh()->simulation_resent_at);
            $this->assertNull($reminder->fresh()->questionnaire_sent_at);
        });
    }

    public function test_one_person_in_several_rows_receives_one_message(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true])]);
        $respondent = Respondent::factory()->sent()->create();
        $reminders = collect([ReminderType::KuesionerBelumSelesai, ReminderType::BatasWaktuTerlewat])
            ->map(fn (ReminderType $type) => ReminderLog::factory()->for($respondent)->create(['reminder_type' => $type]));

        $this->sendSelected($reminders->pluck('id')->all(), 'questionnaire')
            ->assertInertiaFlash('toast.message', 'Pesan kuesioner terkirim ke 1 responden.');

        Http::assertSentCount(1);
        $reminders->each(fn (ReminderLog $reminder) => $this->assertNotNull($reminder->fresh()->questionnaire_sent_at));
    }

    public function test_one_failure_does_not_stop_the_others_and_is_named(): void
    {
        Http::fake(fn (Request $request) => Http::response(
            $request['target'] === '628000' ? ['status' => false, 'reason' => 'insufficient quota'] : ['status' => true],
        ));
        $failing = ReminderLog::factory()->for(Respondent::factory()->sent()->create(['name' => 'Budi', 'whatsapp_number' => '628000']))->create();
        $withoutNumber = ReminderLog::factory()->for(Respondent::factory()->sent()->create(['name' => 'Sari', 'whatsapp_number' => null]))->create();
        $working = ReminderLog::factory()->for(Respondent::factory()->sent()->create(['whatsapp_number' => '628111']))->create();

        $response = $this->sendSelected([$failing->id, $withoutNumber->id, $working->id], 'simulation')
            ->assertInertiaFlash('toast.type', 'error');

        $message = $response->baseResponse->getSession()->get('inertia.flash_data')['toast']['message'];
        $this->assertStringContainsString('1 terkirim, 2 gagal', $message);
        $this->assertStringContainsString('Budi: Kuota Fonnte habis', $message);
        $this->assertStringContainsString('Sari: Responden tidak memiliki nomor WhatsApp.', $message);
        $this->assertNotNull($working->fresh()->followed_up_at);
        $this->assertNull($failing->fresh()->followed_up_at);
        $this->assertNull($withoutNumber->fresh()->followed_up_at);
    }

    public function test_each_accepted_message_is_counted_once_per_person(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true])]);
        $respondent = Respondent::factory()->sent()->create();
        $ids = collect([ReminderType::KuesionerBelumSelesai, ReminderType::BatasWaktuTerlewat])
            ->map(fn (ReminderType $type) => ReminderLog::factory()->for($respondent)->create(['reminder_type' => $type])->id)
            ->all();

        $this->sendSelected($ids, 'simulation');
        $this->sendSelected($ids, 'simulation');
        $this->sendSelected([$ids[0]], 'questionnaire');

        $this->assertSame(2, $respondent->fresh()->simulation_resend_count);
        $this->assertSame(1, $respondent->fresh()->questionnaire_send_count);
    }

    public function test_a_failed_message_is_not_counted(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => false, 'reason' => 'insufficient quota'])]);
        $reminder = ReminderLog::factory()->create();

        $this->sendSelected([$reminder->id], 'simulation');

        $this->assertSame(0, $reminder->respondent->fresh()->simulation_resend_count);
    }

    public function test_the_send_history_follows_the_person_to_their_next_reminder(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true])]);
        $this->freezeSecond();
        $respondent = Respondent::factory()->sent()->create();
        $replaced = ReminderLog::factory()->for($respondent)->create(['reminder_type' => ReminderType::KuesionerBelumSelesai]);
        $this->sendSelected([$replaced->id], 'questionnaire');
        $replaced->delete();
        ReminderLog::factory()->for($respondent)->create(['reminder_type' => ReminderType::BatasWaktuTerlewat]);

        $this->get(route('reminders.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('reminders.data', 1)
                ->where('reminders.data.0.questionnaire_send_count', 1)
                ->where('reminders.data.0.last_questionnaire_sent_at', now()->toIso8601String())
                ->where('reminders.data.0.simulation_resend_count', 0)
                ->where('reminders.data.0.last_simulation_resent_at', null));
    }

    public function test_earlier_sends_are_counted_when_the_columns_are_added(): void
    {
        $migration = require database_path('migrations/2026_11_30_221259_add_reminder_send_counts_to_respondents_table.php');
        $migration->down();
        $respondent = Respondent::factory()->sent()->create();
        // One bulk send marks several rows with the same time.
        ReminderLog::factory()->for($respondent)->count(2)->create(['simulation_resent_at' => now()->subDay()]);
        ReminderLog::factory()->for($respondent)->create(['simulation_resent_at' => now()]);

        $migration->up();

        $this->assertSame(2, $respondent->fresh()->simulation_resend_count);
        $this->assertSame(0, $respondent->fresh()->questionnaire_send_count);
    }

    public function test_the_selection_and_message_are_required(): void
    {
        Http::fake();

        $this->actingAs(User::factory()->create())
            ->post(route('reminders.bulk-wa'), [])
            ->assertSessionHasErrors(['ids', 'message']);

        Http::assertNothingSent();
    }

    public function test_guests_cannot_send(): void
    {
        Http::fake();
        $reminder = ReminderLog::factory()->create();

        $this->post(route('reminders.bulk-wa'), ['ids' => [$reminder->id], 'message' => 'simulation'])
            ->assertRedirect(route('login'));

        Http::assertNothingSent();
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function sendSelected(array $ids, string $message)
    {
        return $this->actingAs(User::factory()->create())
            ->post(route('reminders.bulk-wa'), ['ids' => $ids, 'message' => $message])
            ->assertRedirect();
    }
}
