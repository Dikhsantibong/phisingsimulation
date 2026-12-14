<?php

namespace App\Models;

use App\Enums\RespondentStatus;
use App\Enums\SendChannel;
use App\Enums\SimulationTheme;
use Database\Factories\RespondentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $campaign_id
 * @property string $session_token
 * @property SimulationTheme|null $theme
 * @property string|null $class_group
 * @property string|null $name
 * @property string|null $email
 * @property string|null $whatsapp_number
 * @property SendChannel|null $send_channel
 * @property RespondentStatus $status
 * @property Carbon|null $expires_at
 * @property int|null $response_limit_minutes
 * @property string|null $send_error
 * @property int $simulation_resend_count
 * @property int $questionnaire_send_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SimulationCampaign|null $campaign
 * @property-read SimulationEvent|null $simulationEvent
 * @property-read QuestionnaireResult|null $questionnaireResult
 * @property-read Collection<int, ReminderLog> $reminderLogs
 */
#[Fillable(['campaign_id', 'session_token', 'theme', 'class_group', 'name', 'email', 'whatsapp_number', 'send_channel', 'status', 'expires_at', 'response_limit_minutes', 'send_error'])]
class Respondent extends Model
{
    /** @use HasFactory<RespondentFactory> */
    use HasFactory, HasUuids;

    /**
     * The columns that should receive a generated UUID.
     *
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['session_token'];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RespondentStatus::class,
            'theme' => SimulationTheme::class,
            'send_channel' => SendChannel::class,
            'expires_at' => 'datetime',
            'response_limit_minutes' => 'integer',
            'simulation_resend_count' => 'integer',
            'questionnaire_send_count' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SimulationCampaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(SimulationCampaign::class, 'campaign_id');
    }

    /**
     * The theme actually shown to this respondent: the one picked for them at
     * creation time, falling back to the campaign's theme (for respondents
     * created before multi-theme support) and finally to the default theme.
     */
    public function effectiveTheme(): SimulationTheme
    {
        $campaignTheme = $this->campaign?->theme;

        return $this->theme ?? $campaignTheme ?? SimulationTheme::Elearning;
    }

    /**
     * How long this respondent was given to respond, or null without a time
     * limit. Rows created without a stored length fall back to the gap between
     * creation and deadline, which only holds while the deadline never moved.
     */
    public function responseLimitMinutes(): ?int
    {
        if ($this->expires_at === null) {
            return null;
        }

        return $this->response_limit_minutes
            ?? max(0, (int) round(($this->created_at?->diffInSeconds($this->expires_at) ?? 0) / 60));
    }

    /**
     * A respondent should only ever have one simulation event — enforced by
     * a unique index on respondent_id — but this still resolves to the most
     * recent row (instead of an arbitrary one) as a safety net for any
     * historical duplicate created before that constraint existed.
     *
     * @return HasOne<SimulationEvent, $this>
     */
    public function simulationEvent(): HasOne
    {
        return $this->hasOne(SimulationEvent::class)->latestOfMany('id');
    }

    /**
     * The respondent's most recent questionnaire submission. A respondent can
     * legitimately have several rows here (e.g. they submitted the Tally form
     * more than once, or a submission was re-imported under a different
     * tally_submission_id) — this always resolves to the latest one instead
     * of an arbitrary row, so scoring/export never silently picks a stale
     * or duplicate submission.
     *
     * completion_status is ordered first (not just submitted_at) because a
     * provisional "belum_selesai" row recorded before the real Tally
     * submission arrived can end up with a submitted_at that is later than
     * the real "selesai" row's genuine submission time — 'selesai' sorts
     * after 'belum_selesai' alphabetically, so this still prefers the real,
     * completed submission over a stale placeholder.
     *
     * @return HasOne<QuestionnaireResult, $this>
     */
    public function questionnaireResult(): HasOne
    {
        return $this->hasOne(QuestionnaireResult::class)->latestOfMany(['completion_status', 'submitted_at', 'id']);
    }

    /**
     * @return HasMany<ReminderLog, $this>
     */
    public function reminderLogs(): HasMany
    {
        return $this->hasMany(ReminderLog::class);
    }

    /**
     * The external Tally questionnaire URL for this respondent, prefilling
     * the hidden "session_token" and "jenis_tindakan" fields. Null when no
     * Tally URL is configured.
     */
    public function questionnaireUrl(): ?string
    {
        $tallyUrl = config('services.simulation.tally_url');

        if (blank($tallyUrl)) {
            return null;
        }

        $query = http_build_query([
            'session_token' => $this->session_token,
            'jenis_tindakan' => $this->simulationEvent?->jenisTindakanLabel() ?? 'Belum Ada Aktivitas',
        ]);

        return rtrim($tallyUrl, '?').'?'.$query;
    }
}
