<?php

namespace App\Http\Controllers\Researcher;

use App\Http\Controllers\Controller;
use App\Models\ReminderLog;
use App\Services\FonnteService;
use App\Support\QuestionnaireReminderMessage;
use App\Support\SimulationWhatsAppMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SendWAReminderController extends Controller
{
    /**
     * Send the respondent the message the researcher picked: the simulation
     * again, or the questionnaire. Neither depends on the reminder's type or
     * the respondent's status, and both can be sent repeatedly. The
     * questionnaire wording follows whether the simulation was finished.
     */
    public function __invoke(Request $request, ReminderLog $reminder, FonnteService $fonnte): RedirectResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'in:simulation,questionnaire'],
        ]);

        $respondent = $reminder->respondent;

        if (blank($respondent->whatsapp_number)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Gagal: Responden tidak memiliki nomor WhatsApp.']);

            return back();
        }

        $isSimulation = $validated['message'] === 'simulation';
        $label = $isSimulation ? 'simulasi' : 'kuesioner';

        $message = $isSimulation
            ? SimulationWhatsAppMessage::for($respondent)
            : QuestionnaireReminderMessage::for(
                $respondent,
                $respondent->questionnaireUrl()
                    ?? route('simulation.reveal', ['respondent' => $respondent->session_token]),
            );

        $error = $fonnte->deliver($respondent->whatsapp_number, $message);

        if ($error !== null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => "Pesan {$label}: {$error}"]);

            return back();
        }

        // Mark the reminder as fulfilled via WA
        $reminder->update([
            'followed_up_at' => now(),
            'sent_at' => now(),
            $isSimulation ? 'simulation_resent_at' : 'questionnaire_sent_at' => now(),
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Pesan {$label} berhasil dikirim ke WhatsApp responden."]);

        return back();
    }
}
