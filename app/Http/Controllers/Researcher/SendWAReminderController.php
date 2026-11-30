<?php

namespace App\Http\Controllers\Researcher;

use App\Http\Controllers\Controller;
use App\Models\ReminderLog;
use App\Services\ReminderMessageSender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class SendWAReminderController extends Controller
{
    /**
     * Send the respondent the message the researcher picked: the simulation
     * again, or the questionnaire. Neither depends on the reminder's type or
     * the respondent's status, and both can be sent repeatedly.
     */
    public function __invoke(Request $request, ReminderLog $reminder, ReminderMessageSender $sender): RedirectResponse
    {
        $validated = $request->validate([
            'message' => ['required', Rule::in(array_keys(ReminderMessageSender::LABELS))],
        ]);

        $label = ReminderMessageSender::LABELS[$validated['message']];
        $error = $sender->send($reminder->respondent, $validated['message']);

        if ($error !== null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => "Pesan {$label}: {$error}"]);

            return back();
        }

        $reminder->markFollowedUp($validated['message']);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Pesan {$label} berhasil dikirim ke WhatsApp responden."]);

        return back();
    }
}
