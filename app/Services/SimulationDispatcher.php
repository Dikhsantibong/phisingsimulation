<?php

namespace App\Services;

use App\Enums\RespondentStatus;
use App\Enums\SendChannel;
use App\Jobs\SendSimulationEmail;
use App\Jobs\SendSimulationWhatsApp;
use App\Models\Respondent;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Sends the simulation to a batch of respondents and reports the outcome.
 */
class SimulationDispatcher
{
    /**
     * One failed recipient never stops the rest of the batch; the send job
     * itself records why it failed on the respondent.
     *
     * @param  Collection<int, Respondent>  $respondents
     * @return array{type: 'success'|'error', message: string}
     */
    public function dispatch(Collection $respondents): array
    {
        // With the sync queue a whole batch is sent inside this one request.
        set_time_limit(0);
        ignore_user_abort(true);

        foreach ($respondents as $respondent) {
            try {
                match ($respondent->send_channel) {
                    SendChannel::WhatsApp => SendSimulationWhatsApp::dispatch($respondent),
                    default => SendSimulationEmail::dispatch($respondent),
                };
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $outcomes = Respondent::query()
            ->whereKey($respondents->pluck('id'))
            ->get()
            ->countBy(fn (Respondent $respondent) => match (true) {
                $respondent->status !== RespondentStatus::Pending => 'sent',
                $respondent->send_error !== null => 'failed',
                default => 'queued',
            });

        $failed = $outcomes->get('failed', 0);
        $queued = $outcomes->get('queued', 0);

        $message = "{$outcomes->get('sent', 0)} simulasi terkirim";
        $message .= $queued > 0 ? ", {$queued} menunggu antrean" : '';
        $message .= $failed > 0
            ? ", {$failed} gagal. Lihat penyebab dan solusinya di Data Responden."
            : '.';

        return ['type' => $failed > 0 ? 'error' : 'success', 'message' => $message];
    }
}
