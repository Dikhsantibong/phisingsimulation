<?php

namespace App\Jobs;

use App\Enums\RespondentStatus;
use App\Models\Respondent;
use App\Services\FonnteService;
use App\Support\DeliveryError;
use App\Support\SimulationWhatsAppMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

class SendSimulationWhatsApp implements ShouldQueue
{
    use Queueable;

    public function __construct(public Respondent $respondent) {}

    /**
     * Send the simulated phishing WhatsApp message and record the send timestamp.
     */
    public function handle(FonnteService $fonnte): void
    {
        $respondent = $this->respondent->fresh();

        if ($respondent === null || $respondent->status !== RespondentStatus::Pending) {
            return;
        }

        // Recorded up front so a process killed mid-send still leaves a trace.
        $respondent->update(['send_error' => DeliveryError::UNCONFIRMED]);

        $error = $fonnte->deliver((string) $respondent->whatsapp_number, SimulationWhatsAppMessage::for($respondent));

        if ($error !== null) {
            $respondent->update(['send_error' => $error]);

            throw new RuntimeException("Failed to send simulation WhatsApp message to respondent {$respondent->id}.");
        }

        $respondent->simulationEvent()->updateOrCreate([], ['sent_at' => now()]);
        $respondent->update(['status' => RespondentStatus::Sent, 'send_error' => null]);
    }
}
