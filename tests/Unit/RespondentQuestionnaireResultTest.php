<?php

namespace Tests\Unit;

use App\Enums\CompletionStatus;
use App\Models\QuestionnaireResult;
use App\Models\Respondent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RespondentQuestionnaireResultTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A respondent can legitimately submit the Tally form more than once
     * (re-submission, or re-imported under a different Tally submission id).
     * Each submission gets its own row, but scoring/export must always use
     * the latest one — not whichever row the database happens to return
     * first.
     */
    public function test_it_resolves_to_the_most_recently_submitted_questionnaire_result(): void
    {
        $respondent = Respondent::factory()->create();

        $first = QuestionnaireResult::factory()->for($respondent)->create([
            'tally_submission_id' => 'first-submission',
            'knowledge_answers' => ['K1' => 'Jawaban pertama'],
            'submitted_at' => now()->subMinutes(10),
        ]);

        $second = QuestionnaireResult::factory()->for($respondent)->create([
            'tally_submission_id' => 'second-submission',
            'knowledge_answers' => ['K1' => 'Jawaban kedua'],
            'submitted_at' => now(),
        ]);

        $resolved = $respondent->fresh()->questionnaireResult;

        $this->assertSame($second->id, $resolved->id);
        $this->assertSame('Jawaban kedua', $resolved->knowledge_answers['K1']);
        $this->assertNotSame($first->id, $resolved->id);
    }

    /**
     * A provisional "belum_selesai" row recorded before the real Tally
     * submission arrived can end up with a submitted_at later than the real
     * "selesai" row's genuine submission time (its submitted_at is stamped
     * at record-time, not at the respondent's actual submission time). The
     * real, completed submission must still win over the stale placeholder.
     */
    public function test_it_prefers_a_completed_submission_over_a_placeholder_with_a_later_submitted_at(): void
    {
        $respondent = Respondent::factory()->create();

        $real = QuestionnaireResult::factory()->for($respondent)->create([
            'tally_submission_id' => 'real-submission',
            'completion_status' => CompletionStatus::Selesai,
            'knowledge_answers' => ['K1' => 'Jawaban asli'],
            'submitted_at' => now()->subMinutes(10),
        ]);

        QuestionnaireResult::factory()->for($respondent)->create([
            'tally_submission_id' => 'import-placeholder',
            'completion_status' => CompletionStatus::BelumSelesai,
            'knowledge_answers' => ['K1' => 'Jawaban placeholder'],
            'submitted_at' => now(),
        ]);

        $resolved = $respondent->fresh()->questionnaireResult;

        $this->assertSame($real->id, $resolved->id);
        $this->assertSame('Jawaban asli', $resolved->knowledge_answers['K1']);
        $this->assertSame(CompletionStatus::Selesai, $resolved->completion_status);
    }
}
