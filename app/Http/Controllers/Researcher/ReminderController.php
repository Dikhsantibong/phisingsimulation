<?php

namespace App\Http\Controllers\Researcher;

use App\Enums\ReminderType;
use App\Enums\RespondentStatus;
use App\Http\Controllers\Controller;
use App\Models\ReminderLog;
use App\Services\ReminderMessageSender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ReminderController extends Controller
{
    /**
     * Show the reminder schedule / queue table.
     */
    public function index(): Response
    {
        $reminders = ReminderLog::query()
            ->whereHas('respondent', function ($query) {
                $query->whereNotIn('status', [
                    RespondentStatus::Finished,
                    RespondentStatus::CompletedQuestionnaire,
                ]);
            })
            // "Belum Akses Simulasi" and "Sempat Akses Portal" reminders are
            // each a snapshot of a moment that has since passed if the
            // respondent went on to actually open the link / act on the
            // portal — stale once overtaken by events, so they must not
            // keep showing (and notifying the researcher about) a state
            // that is no longer true.
            ->where(function ($query) {
                $query->whereNotIn('reminder_type', [ReminderType::SimulasiDiabaikan, ReminderType::PortalDiabaikan])
                    ->orWhere(function ($q) {
                        $q->where('reminder_type', ReminderType::SimulasiDiabaikan)
                            ->whereHas('respondent.simulationEvent', function ($sq) {
                                $sq->whereNull('first_access_at');
                            });
                    })
                    ->orWhere(function ($q) {
                        $q->where('reminder_type', ReminderType::PortalDiabaikan)
                            ->whereHas('respondent.simulationEvent', function ($sq) {
                                $sq->whereNull('response_at');
                            });
                    });
            })
            // Send history belongs to the person, not the row: it has to
            // survive a row being replaced by the next reminder type.
            ->with(['respondent' => fn ($query) => $query
                ->withMax(['reminderLogs as last_simulation_resent_at' => fn ($logs) => $logs->withTrashed()], 'simulation_resent_at')
                ->withMax(['reminderLogs as last_questionnaire_sent_at' => fn ($logs) => $logs->withTrashed()], 'questionnaire_sent_at')
                ->withCasts(['last_simulation_resent_at' => 'datetime', 'last_questionnaire_sent_at' => 'datetime']),
            ])
            ->latest('scheduled_at')
            ->paginate(20)
            ->through(fn (ReminderLog $reminder) => [
                'id' => $reminder->id,
                'token' => $reminder->respondent->session_token,
                'respondent' => $reminder->respondent->name ?? $reminder->respondent->email,
                'class_group' => $reminder->respondent->class_group,
                'reminder_type' => $reminder->reminder_type->value,
                'reminder_type_label' => $reminder->reminder_type->label(),
                'phone_number' => $reminder->respondent->whatsapp_number ?? '-',
                'scheduled_at' => $reminder->scheduled_at->toIso8601String(),
                'sent_at' => $reminder->sent_at?->toIso8601String(),
                'followed_up_at' => $reminder->followed_up_at?->toIso8601String(),
                'simulation_resend_count' => $reminder->respondent->simulation_resend_count,
                'questionnaire_send_count' => $reminder->respondent->questionnaire_send_count,
                'last_simulation_resent_at' => $reminder->respondent->getAttribute('last_simulation_resent_at')?->toIso8601String(),
                'last_questionnaire_sent_at' => $reminder->respondent->getAttribute('last_questionnaire_sent_at')?->toIso8601String(),
            ]);

        return Inertia::render('reminders/index', [
            'reminders' => $reminders,
        ]);
    }

    /**
     * Send the same kind of message to every selected reminder. A respondent
     * selected through several rows receives it once, and one failure does
     * not stop the others.
     */
    public function bulkSend(Request $request, ReminderMessageSender $sender): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'message' => ['required', Rule::in(array_keys(ReminderMessageSender::LABELS))],
        ]);

        // Every message is sent inside this one request.
        set_time_limit(0);
        ignore_user_abort(true);

        $remindersPerRespondent = ReminderLog::query()
            ->with('respondent')
            ->whereIn('id', $validated['ids'])
            ->get()
            ->groupBy('respondent_id');

        $sent = 0;
        $failures = [];

        foreach ($remindersPerRespondent as $reminders) {
            $respondent = $reminders->firstOrFail()->respondent;
            $error = $sender->send($respondent, $validated['message']);

            if ($error !== null) {
                $failures[] = ($respondent->name ?? $respondent->email ?? $respondent->whatsapp_number ?? 'Responden').": {$error}";

                continue;
            }

            $reminders->each->markFollowedUp($validated['message']);
            $sent++;
        }

        $label = ReminderMessageSender::LABELS[$validated['message']];
        $message = "Pesan {$label} terkirim ke {$sent} responden.";

        if ($failures !== []) {
            $shown = implode(' | ', array_slice($failures, 0, 3));
            $hidden = count($failures) - 3;
            $message = "Pesan {$label}: {$sent} terkirim, ".count($failures)." gagal. {$shown}"
                .($hidden > 0 ? " | dan {$hidden} lainnya." : '');
        }

        Inertia::flash('toast', ['type' => $failures === [] ? 'success' : 'error', 'message' => $message]);

        return back();
    }

    /**
     * Delete a reminder entry (just the log row — the respondent and their
     * data are untouched). If the condition that triggered it is still
     * true, the next scheduler scan may queue it again.
     */
    public function destroy(ReminderLog $reminder): RedirectResponse
    {
        $reminder->delete();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Reminder berhasil dihapus.',
        ]);

        return back();
    }

    /**
     * Delete several reminder entries at once.
     */
    public function bulkDestroy(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $deleted = ReminderLog::whereIn('id', $validated['ids'])->delete();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "{$deleted} reminder berhasil dihapus.",
        ]);

        return back();
    }
}
