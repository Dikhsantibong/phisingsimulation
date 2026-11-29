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

class SimulationAccessController extends Controller
{
    /**
     * Handle a click on the simulation link: record access and show the fake portal.
     */
    public function show(Request $request, Respondent $respondent, SimulationRecorder $recorder): RedirectResponse|Response
    {
        if ($respondent->status === RespondentStatus::CompletedQuestionnaire || $respondent->status === RespondentStatus::Finished) {
            $toCompletedPage = redirect()->route('simulation.completed', ['respondent' => $respondent->session_token]);

            // Just opening the link is not a redo; choosing "reject" from the
            // message is, so only then is the "already saved" notice shown.
            return $request->query('action') === 'reject'
                ? $toCompletedPage->with('alreadyRecorded', true)
                : $toCompletedPage;
        } elseif ($respondent->status === RespondentStatus::CompletedBehavior) {
            return redirect()->route('simulation.reveal', ['respondent' => $respondent->session_token])
                ->with('alreadyRecorded', true);
        }

        $recorder->recordAccess($respondent, $request);

        if ($request->query('action') === 'reject') {
            // Distinct from the portal's own reject button ('reject') — this
            // one never even opened the portal.
            $recorder->recordBehavior($respondent, 'reject_email', false);

            return redirect()->route('simulation.reveal', ['respondent' => $respondent->session_token]);
        }

        return Inertia::render('phishing/portal', [
            'token' => $respondent->session_token,
            'content' => SimulationThemeContent::for($respondent->effectiveTheme()),
        ]);
    }
}
