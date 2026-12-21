<?php

namespace App\Services;

use App\Support\DeliveryError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin client for the Fonnte WhatsApp gateway, used to message respondents
 * directly: the initial simulation send via WhatsApp, and manual reminder
 * follow-ups.
 */
class FonnteService
{
    public function __construct(
        private readonly ?string $token = null,
        private readonly ?string $endpoint = null,
    ) {}

    /**
     * Send a WhatsApp message. Returns true when the gateway accepted it.
     */
    public function send(string $target, string $message): bool
    {
        return $this->deliver($target, $message) === null;
    }

    /**
     * Send a WhatsApp message. Returns null when the gateway accepted it,
     * otherwise what went wrong and what to do about it.
     */
    public function deliver(string $target, string $message): ?string
    {
        $token = $this->token ?? config('services.fonnte.token');
        $endpoint = $this->endpoint ?? config('services.fonnte.endpoint');

        if (blank($token)) {
            Log::warning('Fonnte token not configured; skipping WhatsApp reminder.', ['target' => $target]);

            return 'FONNTE_TOKEN belum diisi di .env, pesan belum terkirim.';
        }

        try {
            $response = Http::withHeaders(['Authorization' => $token])
                ->asForm()
                ->post($endpoint, [
                    'target' => $target,
                    'message' => $message,
                ]);
        } catch (ConnectionException $exception) {
            report($exception);

            return DeliveryError::UNCONFIRMED;
        }

        if ($response->failed()) {
            Log::error('Fonnte send failed.', ['status' => $response->status(), 'body' => $response->body()]);

            return DeliveryError::UNCONFIRMED." Fonnte membalas HTTP {$response->status()}.";
        }

        // Fonnte always replies with HTTP 200, even when it rejects the
        // message (invalid token, insufficient quota, bad target number,
        // etc.) — the real outcome is only in the JSON body's `status` field
        // (and inconsistently cased `Status` for at least one error case),
        // with a `reason` string on failure. Treating any 2xx as success
        // would silently mark these as sent.
        $accepted = $response->json('status') ?? $response->json('Status');

        if ($accepted !== true) {
            Log::error('Fonnte rejected the message.', [
                'target' => $target,
                'reason' => $response->json('reason'),
                'body' => $response->body(),
            ]);

            return DeliveryError::forFonnteRejection((string) $response->json('reason'));
        }

        return null;
    }
}
