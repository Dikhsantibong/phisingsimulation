<?php

namespace App\Jobs;

use App\Enums\RespondentStatus;
use App\Mail\SimulationPhishingMail;
use App\Models\Respondent;
use App\Support\DeliveryError;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendSimulationEmail implements ShouldQueue
{
    use Queueable;

    public function __construct(public Respondent $respondent) {}

    /**
     * Send the simulated phishing email and record the send timestamp.
     */
    public function handle(): void
    {
        $respondent = $this->respondent->fresh();

        if ($respondent === null || $respondent->status !== RespondentStatus::Pending) {
            return;
        }

        // Recorded up front so a process killed mid-send still leaves a trace.
        $respondent->update(['send_error' => DeliveryError::UNCONFIRMED]);

        try {
            Mail::to($respondent->email)->send(new SimulationPhishingMail($respondent));
        } catch (Throwable $exception) {
            $respondent->update(['send_error' => DeliveryError::forEmail($exception)]);

            throw $exception;
        }

        $respondent->simulationEvent()->updateOrCreate([], ['sent_at' => now()]);
        $respondent->update(['status' => RespondentStatus::Sent, 'send_error' => null]);
    }
}
