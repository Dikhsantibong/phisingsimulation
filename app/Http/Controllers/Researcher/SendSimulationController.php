<?php

namespace App\Http\Controllers\Researcher;

use App\Enums\CampaignDistributionMode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Researcher\SendSimulationRequest;
use App\Models\Respondent;
use App\Models\SimulationCampaign;
use App\Services\SimulationDispatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SendSimulationController extends Controller
{
    /**
     * Show the "send simulation" panel.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('send-simulation', [
            'hasResearchKey' => filled($request->user()->research_key_hash),
            'campaigns' => SimulationCampaign::query()
                ->where('distribution_mode', CampaignDistributionMode::Targeted)
                ->where('is_active', true)
                ->get()
                ->map(fn (SimulationCampaign $campaign) => [
                    'id' => $campaign->id,
                    'title' => $campaign->title,
                    'theme_label' => $campaign->themeLabel(),
                ]),
        ]);
    }

    /**
     * Create respondents and queue the simulated phishing emails.
     *
     * Deliberately does NOT check whether a WhatsApp number/email already
     * belongs to an existing respondent from an earlier send — re-testing
     * with the same contact is expected during the study. It only
     * deduplicates rows that repeat within this same submitted batch, so
     * one accidental duplicate line in an imported CSV can't create two
     * respondent records (each with their own session_token) for what is
     * really a single row.
     */
    public function store(SendSimulationRequest $request, SimulationDispatcher $dispatcher): RedirectResponse
    {
        $data = $request->validated();
        $rows = $this->deduplicateWithinBatch($data['respondents']);

        $limitMinutes = null;
        if (! empty($data['time_limit_value'])) {
            $value = (int) $data['time_limit_value'];
            $unit = $data['time_limit_unit'] ?? 'minutes';
            $limitMinutes = $unit === 'hours' ? $value * 60 : $value;
        }

        $expiresAt = $limitMinutes === null ? null : now()->addMinutes($limitMinutes);

        $campaign = SimulationCampaign::findOrFail((int) $data['campaign_id']);

        $respondents = DB::transaction(function () use ($rows, $expiresAt, $limitMinutes, $campaign) {
            /** @var array<int, array{name?: string, class_group?: string, channel: string, email?: string, whatsapp_number?: string}> $rows */
            return collect($rows)->map(fn (array $row) => Respondent::create([
                'campaign_id' => $campaign->id,
                'theme' => $campaign->pickRandomTheme()->value,
                'name' => $row['name'] ?? null,
                'class_group' => $row['class_group'] ?? 'Default',
                'email' => $row['email'] ?? null,
                'whatsapp_number' => $row['whatsapp_number'] ?? null,
                'send_channel' => $row['channel'],
                'expires_at' => $expiresAt,
                'response_limit_minutes' => $limitMinutes,
            ]));
        });

        Inertia::flash('toast', $dispatcher->dispatch($respondents));

        return to_route('respondents.index');
    }

    /**
     * Drop rows that repeat the same WhatsApp number/email within this one
     * submitted batch, keeping the first occurrence — a brand-new
     * respondent (and session_token) is still created per row, just not
     * duplicated for what's really the same contact entered twice.
     *
     * @param  array<int, array{channel: string, email?: string|null, whatsapp_number?: string|null}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function deduplicateWithinBatch(array $rows): array
    {
        $seen = [];
        $unique = [];

        foreach ($rows as $row) {
            $key = ($row['whatsapp_number'] ?? null) ?: ($row['email'] ?? null);

            if ($key !== null) {
                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
            }

            $unique[] = $row;
        }

        return $unique;
    }
}
