<?php

namespace App\Http\Controllers\Simulation;

use App\Enums\RespondentStatus;
use App\Http\Controllers\Controller;
use App\Models\Respondent;
use App\Services\SimulationRecorder;
use App\Support\SimulationThemeContent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

class SimulationAccessController extends Controller
{
    /**
     * Handle a request for the simulation link: show the fake portal.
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

        if ($request->query('action') === 'reject') {
            // Distinct from the portal's own reject button ('reject') — this
            // one never even opened the portal.
            $recorder->recordAccess($respondent, $request);
            $recorder->recordBehavior($respondent, 'reject_email', false);

            return redirect()->route('simulation.reveal', ['respondent' => $respondent->session_token]);
        }

        // Serving the page is deliberately not counted as access: see opened().
        return Inertia::render('phishing/portal', [
            'token' => $respondent->session_token,
            'content' => SimulationThemeContent::for($respondent->effectiveTheme()),
        ]);
    }

    /**
     * Record that the portal was actually shown in a browser.
     *
     * Chat apps fetch a link to build its preview as soon as the message is
     * sent. Those fetches do not run the page's scripts, so only this call,
     * made by the portal once it is visible, counts as the respondent opening
     * the link.
     */
    public function opened(Request $request, Respondent $respondent, SimulationRecorder $recorder): HttpResponse
    {
        if (in_array($respondent->status, [RespondentStatus::Pending, RespondentStatus::Sent, RespondentStatus::Clicked], true)) {
            $recorder->recordAccess($respondent, $request);
        }

        return response()->noContent();
    }
}
