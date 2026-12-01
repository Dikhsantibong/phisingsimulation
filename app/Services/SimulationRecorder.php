<?php

namespace App\Services;

use App\Enums\BehaviorStatus;
use App\Enums\RespondentStatus;
use App\Models\Respondent;
use App\Models\SimulationEvent;
use Illuminate\Http\Request;

/**
 * Records respondent interactions with the simulated portal.
 *
 * Privacy guarantees enforced here:
 *  - the raw User-Agent is parsed to coarse features and then discarded;
 *  - the IP address is hashed immediately and never stored in the clear;
 *  - only a boolean "did they type" flag is recorded, never typed content.
 */
class SimulationRecorder
{
    public function __construct(private readonly UserAgentParser $userAgents) {}

    /**
     * Record the first click on the simulation link (idempotent on first access).
     */
    public function recordAccess(Respondent $respondent, Request $request): SimulationEvent
    {
        // firstOrCreate (not firstOrNew) so that two near-simultaneous
        // requests for the same respondent (e.g. a chat app's link-preview
        // bot racing the real visitor) can't both insert a row: the unique
        // index on respondent_id makes the loser's insert fail, and
        // firstOrCreate transparently re-fetches the winner's row instead.
        $event = $respondent->simulationEvent()->firstOrCreate([]);

        $ua = $this->userAgents->parse($request->userAgent());

        $event->fill([
            'device_type' => $ua['device_type'],
            'os_name' => $ua['os_name'],
            'browser_name' => $ua['browser_name'],
            'ip_hash' => $this->hashIp($request->ip()),
        ]);

        // Only stamp the first access time once, to preserve timing accuracy.
        if ($event->first_access_at === null) {
            $event->first_access_at = now();
        }

        $event->save();

        if ($respondent->status === RespondentStatus::Sent || $respondent->status === RespondentStatus::Pending) {
            $respondent->update(['status' => RespondentStatus::Clicked]);
        }

        return $event;
    }

    /**
     * Record the final response from the fake portal.
     *
     * @param  'submit'|'reject'|'reject_email'  $action  What the respondent did.
     * @param  bool  $keystrokeDetected  Whether any text input occurred (never the text itself).
     */
    public function recordBehavior(Respondent $respondent, string $action, bool $keystrokeDetected): SimulationEvent
    {
        $behavior = match (true) {
            $action === 'submit' => BehaviorStatus::Berisiko,
            in_array($action, ['reject', 'reject_email']) && $keystrokeDetected => BehaviorStatus::Netral,
            default => BehaviorStatus::Waspada,
        };

        // Submitting the credential form always implies keystrokes occurred.
        $keystrokeDetected = $keystrokeDetected || $action === 'submit';

        // See recordAccess() above for why firstOrCreate (race-safe) is used
        // instead of firstOrNew.
        $event = $respondent->simulationEvent()->firstOrCreate([]);
        $event->fill([
            'behavior_status' => $behavior,
            'last_action' => $action,
            'keystroke_detected' => $keystrokeDetected,
            'response_at' => now(),
        ]);

        if ($event->first_access_at === null) {
            $event->first_access_at = now();
        }

        $event->save();

        $respondent->update(['status' => RespondentStatus::CompletedBehavior]);

        return $event;
    }

    /**
     * Classify a respondent who received the simulation, never opened it, and
     * still filled in the questionnaire as Waspada. Nothing changes when the
     * message was never delivered or the link was opened.
     */
    public function recordQuestionnaireWithoutAccess(Respondent $respondent): void
    {
        $event = $respondent->simulationEvent;

        if ($event === null || $event->sent_at === null || $event->first_access_at !== null) {
            return;
        }

        $event->update(['behavior_status' => BehaviorStatus::Waspada]);
    }

    /**
     * Hash an IP address with the app key as salt so it is never stored raw.
     */
    private function hashIp(?string $ip): ?string
    {
        if (blank($ip)) {
            return null;
        }

        return hash('sha256', $ip.'|'.config('app.key'));
    }
}
