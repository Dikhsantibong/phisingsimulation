<?php

namespace Tests\Feature;

use App\Enums\RespondentStatus;
use App\Enums\SendChannel;
use App\Models\Respondent;
use App\Models\SimulationCampaign;
use App\Models\User;
use App\Support\DeliveryError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class SimulationDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_failed_recipient_does_not_stop_the_rest_of_the_batch(): void
    {
        $this->rejectMailTo('gagal@example.com', 'Expected response code "250" but got code "550", with message "550 5.4.5 Daily user sending limit exceeded".');
        $user = User::factory()->withResearchKey('kunci-riset')->create();
        $campaign = SimulationCampaign::factory()->targeted()->create();

        $this->actingAs($user)->post(route('send-simulation.store'), [
            'research_key' => 'kunci-riset',
            'campaign_id' => $campaign->id,
            'respondents' => [
                ['channel' => 'email', 'email' => 'gagal@example.com'],
                ['channel' => 'email', 'email' => 'berhasil@example.com'],
            ],
        ])->assertRedirect(route('respondents.index'))
            ->assertInertiaFlash('toast.type', 'error')
            ->assertInertiaFlash('toast.message', '1 simulasi terkirim, 1 gagal. Lihat penyebab dan solusinya di Data Responden.');

        $failed = Respondent::where('email', 'gagal@example.com')->firstOrFail();
        $this->assertSame(RespondentStatus::Pending, $failed->status);
        $this->assertStringContainsString('Batas kirim harian Gmail', (string) $failed->send_error);

        $delivered = Respondent::where('email', 'berhasil@example.com')->firstOrFail();
        $this->assertSame(RespondentStatus::Sent, $delivered->status);
        $this->assertNull($delivered->send_error);
    }

    public function test_resending_only_reaches_respondents_that_never_got_the_message(): void
    {
        Mail::fake();
        $unsent = $this->unsentRespondent(['send_error' => DeliveryError::UNCONFIRMED]);
        $alreadySent = $this->unsentRespondent(['status' => RespondentStatus::Sent]);

        $this->actingAs(User::factory()->create())
            ->post(route('respondents.retry-send'), ['ids' => [$unsent->id, $alreadySent->id]])
            ->assertRedirect()
            ->assertInertiaFlash('toast.message', '1 simulasi terkirim.');

        Mail::assertSentCount(1);
        $this->assertSame(RespondentStatus::Sent, $unsent->fresh()->status);
        $this->assertNull($unsent->fresh()->send_error);
    }

    public function test_resending_restarts_the_response_time_limit(): void
    {
        Mail::fake();
        $this->freezeSecond();
        $respondent = $this->unsentRespondent([
            'created_at' => now()->subDay(),
            'expires_at' => now()->subDay()->addMinutes(30),
        ]);

        $this->actingAs(User::factory()->create())
            ->post(route('respondents.retry-send'), ['ids' => [$respondent->id]]);

        $this->assertTrue($respondent->fresh()->expires_at->equalTo(now()->addMinutes(30)));
        $this->assertSame(30, $respondent->fresh()->response_limit_minutes);
    }

    public function test_the_response_time_limit_stays_the_same_over_repeated_failed_resends(): void
    {
        $this->rejectMailTo('gagal@example.com', 'Connection could not be established with host');
        $this->freezeSecond();
        $respondent = $this->unsentRespondent([
            'email' => 'gagal@example.com',
            'expires_at' => now()->addMinutes(5),
            'response_limit_minutes' => 5,
        ]);
        $researcher = User::factory()->create();

        foreach ([2, 1] as $hoursLater) {
            $this->travel($hoursLater)->hours();

            $this->actingAs($researcher)
                ->post(route('respondents.retry-send'), ['ids' => [$respondent->id]]);

            $this->assertTrue($respondent->fresh()->expires_at->equalTo(now()->addMinutes(5)));
        }

        $this->assertSame(RespondentStatus::Pending, $respondent->fresh()->status);
        $this->assertSame(5, $respondent->fresh()->response_limit_minutes);
    }

    public function test_resending_without_a_time_limit_adds_none(): void
    {
        Mail::fake();
        $respondent = $this->unsentRespondent();

        $this->actingAs(User::factory()->create())
            ->post(route('respondents.retry-send'), ['ids' => [$respondent->id]]);

        $this->assertNull($respondent->fresh()->expires_at);
        $this->assertNull($respondent->fresh()->response_limit_minutes);
    }

    public function test_guests_cannot_resend(): void
    {
        Mail::fake();
        $respondent = $this->unsentRespondent();

        $this->post(route('respondents.retry-send'), ['ids' => [$respondent->id]])
            ->assertRedirect(route('login'));

        Mail::assertNothingSent();
    }

    public function test_the_respondent_list_shows_why_a_send_failed(): void
    {
        $this->unsentRespondent(['send_error' => 'Kuota Fonnte habis.']);

        $this->actingAs(User::factory()->create())
            ->get(route('respondents.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('unsentCount', 1)
                ->where('respondents.data.0.send_error', 'Kuota Fonnte habis.')
                ->where('respondents.data.0.can_resend', true));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function mailFailures(): array
    {
        return [
            'daily limit' => ['550 5.4.5 Daily user sending limit exceeded', 'Batas kirim harian Gmail'],
            'login rejected' => ['Failed to authenticate on SMTP server', 'Gmail menolak login'],
            'bad address' => ['550 5.1.1 The email account does not exist', 'Alamat email ditolak'],
            'server unreachable' => ['Connection could not be established with host', 'tidak dapat dihubungi'],
            'unknown outcome' => ['Connection to "smtp.gmail.com:587" timed out.', 'Belum ada kepastian'],
        ];
    }

    #[DataProvider('mailFailures')]
    public function test_mail_failures_are_explained(string $transportMessage, string $explanation): void
    {
        $error = DeliveryError::forEmail(new TransportException($transportMessage));

        $this->assertStringContainsString($explanation, $error);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function unsentRespondent(array $attributes = []): Respondent
    {
        return Respondent::factory()->create([
            'status' => RespondentStatus::Pending,
            'send_channel' => SendChannel::Email,
            ...$attributes,
        ]);
    }

    private function rejectMailTo(string $rejectedAddress, string $transportMessage): void
    {
        Mail::shouldReceive('to')->andReturnUsing(function (string $address) use ($rejectedAddress, $transportMessage) {
            $pendingMail = Mockery::mock(PendingMail::class);
            $expectation = $pendingMail->shouldReceive('send')->once();

            if ($address === $rejectedAddress) {
                $expectation->andThrow(new TransportException($transportMessage));
            }

            return $pendingMail;
        });
    }
}
