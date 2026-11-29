<?php

namespace App\Http\Controllers\Simulation;

use App\Enums\RespondentStatus;
use App\Http\Controllers\Controller;
use App\Models\Respondent;
use App\Services\SimulationRecorder;
use App\Support\SimulationThemeContent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class PortalBehaviorController extends Controller
{
    /**
     * Record the respondent's final action on the fake portal.
     *
     * The request intentionally only carries a coarse action and a boolean
     * keystroke flag — never the email/password values typed into the form.
     *
     * The first recorded result is final: a later post (back button, second
     * tab, stale portal tab) changes nothing and only tells the respondent
     * that their result is already saved.
     */
    public function store(Request $request, Respondent $respondent, SimulationRecorder $recorder): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:submit,reject'],
            'keystroke_detected' => ['required', 'boolean'],
            'kelas' => ['nullable', 'string', 'max:255'],
        ]);

        if ($respondent->status === RespondentStatus::CompletedQuestionnaire || $respondent->status === RespondentStatus::Finished) {
            return to_route('simulation.completed', ['respondent' => $respondent->session_token])
                ->with('alreadyRecorded', true);
        }

        if ($respondent->status === RespondentStatus::CompletedBehavior) {
            return to_route('simulation.reveal', ['respondent' => $respondent->session_token])
                ->with('alreadyRecorded', true);
        }

        if (! empty($validated['kelas'])) {
            $respondent->update(['class_group' => $validated['kelas']]);
        }

        $recorder->recordBehavior($respondent, $validated['action'], (bool) $validated['keystroke_detected']);

        return to_route('simulation.reveal', ['respondent' => $respondent->session_token]);
    }

    /**
     * Redirect directly to the external questionnaire.
     */
    public function questionnaire(Respondent $respondent): SymfonyResponse
    {
        if ($respondent->status === RespondentStatus::CompletedQuestionnaire || $respondent->status === RespondentStatus::Finished) {
            return to_route('simulation.completed', ['respondent' => $respondent->session_token]);
        }

        $questionnaireUrl = $respondent->questionnaireUrl();

        if ($questionnaireUrl !== null) {
            return Inertia::location($questionnaireUrl);
        }

        // Fallback if no Tally URL is configured
        return to_route('simulation.reveal', ['respondent' => $respondent->session_token]);
    }

    /**
     * Show the debrief / reveal page (mandatory before the questionnaire).
     */
    public function reveal(Request $request, Respondent $respondent): Response|RedirectResponse
    {
        $isCompleted = $request->query('completed') === 'true';

        // Jika mereka memuat ulang link tanpa parameter completed=true,
        // dan status sudah selesai secara keseluruhan, lempar ke halaman completed.
        if (! $isCompleted && in_array($respondent->status, [RespondentStatus::CompletedQuestionnaire, RespondentStatus::Finished])) {
            return to_route('simulation.completed', ['respondent' => $respondent->session_token]);
        }

        return Inertia::render('phishing/reveal', [
            'token' => $respondent->session_token,
            'behavior_status' => $respondent->simulationEvent?->behavior_status?->value,
            'keystroke_detected' => (bool) $respondent->simulationEvent?->keystroke_detected,
            'questionnaireUrl' => $respondent->questionnaireUrl(),
            'isCompleted' => $isCompleted,
            'simulationCompleted' => $respondent->simulationEvent?->response_at !== null,
            'rejectedFromMessage' => $respondent->simulationEvent?->last_action === 'reject_email',
            'alreadyRecorded' => (bool) $request->session()->get('alreadyRecorded'),
            'content' => SimulationThemeContent::for($respondent->effectiveTheme()),
        ]);
    }

    /**
     * Show the completion screen for respondents who have finished both simulation and questionnaire.
     */
    public function completed(Request $request, Respondent $respondent): Response|RedirectResponse
    {
        if (! in_array($respondent->status, [RespondentStatus::CompletedQuestionnaire, RespondentStatus::Finished])) {
            return to_route('simulation.access', ['respondent' => $respondent->session_token]);
        }

        return Inertia::render('phishing/completed', [
            'token' => $respondent->session_token,
            'behavior_status' => $respondent->simulationEvent?->behavior_status?->value,
            'simulationCompleted' => $respondent->simulationEvent?->response_at !== null,
            'rejectedFromMessage' => $respondent->simulationEvent?->last_action === 'reject_email',
            'alreadyRecorded' => (bool) $request->session()->get('alreadyRecorded'),
        ]);
    }
}
