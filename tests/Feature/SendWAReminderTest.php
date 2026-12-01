<?php

namespace Tests\Feature;

use App\Enums\ReminderType;
use App\Enums\RespondentStatus;
use App\Models\ReminderLog;
use App\Models\Respondent;
use App\Models\SimulationEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SendWAReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.fonnte.token' => 'fake-token',
            'services.fonnte.endpoint' => 'https://api.fonnte.com/send',
            'services.simulation.tally_url' => 'https://tally.so/r/test-form',
        ]);
    }

    /**
     * @return array<string, array{ReminderType}>
     */
    public static function completedSimulationReminderTypes(): array
    {
        return [
            'questionnaire not started' => [ReminderType::KuesionerBelumSelesai],
            'deadline passed' => [ReminderType::BatasWaktuTerlewat],
        ];
    }

    #[DataProvider('completedSimulationReminderTypes')]
    public function test_a_respondent_who_finished_the_simulation_gets_the_completed_message(ReminderType $type): void
    {
        $this->fakeFonnte();
        $respondent = Respondent::factory()->create([
            'name' => 'Budi',
            'status' => RespondentStatus::CompletedBehavior,
        ]);
        SimulationEvent::factory()->for($respondent)->alert()->create();
        $reminder = ReminderLog::factory()->for($respondent)->create(['reminder_type' => $type]);

        $this->sendReminder($reminder);

        $url = $respondent->fresh()->questionnaireUrl();

        $this->assertMessageSent(<<<TEXT
            *Riset Edukasi Phishing*

            Salam sejahtera, siswa SMA Negeri 1 Kendari.

            Saya mahasiswa Jurusan Informatika, Universitas Halu Oleo. Simulasi phishing yang Anda ikuti merupakan bagian dari penelitian Tugas Akhir saya yang dilakukan pada siswa di SMA Negeri 1 Kendari, dengan izin pihak sekolah. Saya memohon maaf atas ketidaknyamanannya.

            Kuesioner Anda belum diselesaikan. Saya memohon kesediaan Anda untuk mengisinya (sekitar 5 menit):

            👉 {$url}

            Jawaban Anda dijaga kerahasiaannya, dan partisipasi Anda sangat berarti bagi penelitian ini. Terima kasih.

            Salam,
            Peneliti
            TEXT);
        $this->assertNotNull($reminder->fresh()->followed_up_at);
        $this->assertNotNull($reminder->fresh()->questionnaire_sent_at);
    }

    /**
     * @return array<string, array{ReminderType, bool}>
     */
    public static function unfinishedSimulationReminders(): array
    {
        return [
            'never accessed' => [ReminderType::SimulasiDiabaikan, false],
            'portal abandoned' => [ReminderType::PortalDiabaikan, true],
        ];
    }

    #[DataProvider('unfinishedSimulationReminders')]
    public function test_a_respondent_who_did_not_finish_the_simulation_gets_the_unfinished_message(ReminderType $type, bool $openedPortal): void
    {
        $this->fakeFonnte();
        $expiresAt = now()->subHour()->startOfSecond();
        $respondent = Respondent::factory()->create([
            'name' => 'Sari',
            'status' => $openedPortal ? RespondentStatus::Clicked : RespondentStatus::Sent,
            'expires_at' => $expiresAt,
        ]);
        SimulationEvent::factory()->for($respondent)->create([
            'first_access_at' => $openedPortal ? now()->subHours(2) : null,
        ]);
        $reminder = ReminderLog::factory()->for($respondent)->create(['reminder_type' => $type]);

        $this->sendReminder($reminder);

        $url = $respondent->fresh()->questionnaireUrl();

        $this->assertMessageSent(<<<TEXT
            *Penelitian Keamanan Digital Siswa*

            Salam sejahtera, siswa SMA Negeri 1 Kendari.

            Saya mahasiswa Jurusan Informatika, Universitas Halu Oleo. Saat ini saya sedang melakukan penelitian Tugas Akhir mengenai keamanan digital pada siswa di SMA Negeri 1 Kendari, dengan izin pihak sekolah.

            Saya memohon kesediaan Anda untuk mengisi kuesioner berikut (sekitar 5 menit):

            👉 {$url}

            Jawaban Anda dijaga kerahasiaannya, dan partisipasi Anda sangat berarti bagi penelitian ini. Terima kasih.

            Salam,
            Peneliti
            TEXT);
        $this->assertTrue($respondent->fresh()->expires_at->equalTo($expiresAt));
    }

    public function test_a_stale_unfinished_reminder_uses_the_completed_message_once_the_simulation_is_done(): void
    {
        $this->fakeFonnte();
        $respondent = Respondent::factory()->create(['status' => RespondentStatus::CompletedBehavior]);
        SimulationEvent::factory()->for($respondent)->risky()->create();
        $reminder = ReminderLog::factory()->for($respondent)->create([
            'reminder_type' => ReminderType::PortalDiabaikan,
        ]);

        $this->sendReminder($reminder);

        Http::assertSent(fn (Request $request) => str_starts_with($request['message'], '*Riset Edukasi Phishing*'));
    }

    public function test_the_greeting_never_uses_the_respondents_name(): void
    {
        $this->fakeFonnte();
        $respondent = Respondent::factory()->sent()->create(['name' => 'Budi']);
        $reminder = ReminderLog::factory()->for($respondent)->create([
            'reminder_type' => ReminderType::SimulasiDiabaikan,
        ]);

        $this->sendReminder($reminder);

        Http::assertSent(fn (Request $request) => str_contains($request['message'], 'Salam sejahtera, siswa SMA Negeri 1 Kendari.')
            && ! str_contains($request['message'], 'Budi'));
    }

    public function test_nothing_is_sent_to_a_respondent_without_a_whatsapp_number(): void
    {
        Http::fake();
        $respondent = Respondent::factory()->sent()->create(['whatsapp_number' => null]);
        $reminder = ReminderLog::factory()->for($respondent)->create();

        $this->sendReminder($reminder);

        Http::assertNothingSent();
        $this->assertNull($reminder->fresh()->followed_up_at);
    }

    #[DataProvider('everyReminderType')]
    public function test_the_simulation_can_be_resent_repeatedly_from_any_reminder(ReminderType $type): void
    {
        $this->fakeFonnte();
        $respondent = Respondent::factory()->sent()->create(['expires_at' => now()->subHour()->startOfSecond()]);
        $reminder = ReminderLog::factory()->for($respondent)->create(['reminder_type' => $type]);

        $this->sendReminder($reminder, 'simulation');
        $this->sendReminder($reminder, 'simulation');

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => str_contains(
            $request['message'],
            route('simulation.access', ['respondent' => $respondent->session_token]),
        ));
        $this->assertNotNull($reminder->fresh()->simulation_resent_at);
        $this->assertNull($reminder->fresh()->questionnaire_sent_at);
        $this->assertTrue($respondent->fresh()->expires_at->equalTo($respondent->expires_at));
    }

    /**
     * @return array<string, array{ReminderType}>
     */
    public static function everyReminderType(): array
    {
        return collect(ReminderType::cases())
            ->mapWithKeys(fn (ReminderType $type) => [$type->value => [$type]])
            ->all();
    }

    public function test_the_message_to_send_must_be_chosen(): void
    {
        Http::fake();
        $reminder = ReminderLog::factory()->create();

        $this->actingAs(User::factory()->create())
            ->post(route('reminders.wa', $reminder))
            ->assertSessionHasErrors('message');

        Http::assertNothingSent();
    }

    public function test_a_rejected_message_leaves_the_reminder_unfulfilled(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => false])]);
        $reminder = ReminderLog::factory()->create();

        $this->sendReminder($reminder);

        $this->assertNull($reminder->fresh()->followed_up_at);
    }

    private function fakeFonnte(): void
    {
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true])]);
    }

    private function sendReminder(ReminderLog $reminder, string $message = 'questionnaire'): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('reminders.wa', $reminder), ['message' => $message])
            ->assertRedirect();
    }

    private function assertMessageSent(string $message): void
    {
        Http::assertSent(fn (Request $request) => $request['message'] === $message);
    }
}
