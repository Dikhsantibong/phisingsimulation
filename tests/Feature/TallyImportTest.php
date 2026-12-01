<?php

namespace Tests\Feature;

use App\Enums\BehaviorStatus;
use App\Enums\CompletionStatus;
use App\Enums\RespondentStatus;
use App\Models\QuestionnaireResult;
use App\Models\Respondent;
use App\Models\SimulationEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TallyImportTest extends TestCase
{
    use RefreshDatabase;

    private function csvFile(string $contents, string $name = 'tally.csv'): UploadedFile
    {
        Storage::fake('local');
        $path = sys_get_temp_dir().'/'.$name;
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, 'text/csv', null, true);
    }

    public function test_matching_rows_fill_in_questionnaire_results(): void
    {
        $user = User::factory()->create();
        $respondent = Respondent::factory()->create();

        $csv = "Submission ID,session_token,K1,A1,B1\n"
            ."sub_1,{$respondent->session_token},Upaya penipuan untuk mencuri data pribadi,4,2\n";

        $this->actingAs($user)
            ->post(route('export.import-tally'), ['file' => $this->csvFile($csv)])
            ->assertRedirect();

        $result = $respondent->questionnaireResult()->first();
        $this->assertNotNull($result);
        $this->assertSame('Upaya penipuan untuk mencuri data pribadi', $result->knowledge_answers['K1']);
        $this->assertSame('4', $result->attitude_answers['A1']);
        $this->assertSame('2', $result->behavior_answers['B1']);
        $this->assertSame(RespondentStatus::CompletedQuestionnaire, $respondent->fresh()->status);
    }

    public function test_respondent_with_a_finished_simulation_event_is_marked_finished(): void
    {
        $user = User::factory()->create();
        $respondent = Respondent::factory()->create();
        SimulationEvent::factory()->for($respondent)->create(['response_at' => now()]);

        $csv = "Submission ID,session_token,K1\n"
            ."sub_1,{$respondent->session_token},jawaban\n";

        $this->actingAs($user)->post(route('export.import-tally'), ['file' => $this->csvFile($csv)]);

        $this->assertSame(RespondentStatus::Finished, $respondent->fresh()->status);
    }

    /**
     * A simulation_event row exists the moment a message is sent (sent_at
     * gets stamped immediately) regardless of whether the respondent ever
     * opened the portal — so its mere existence must not be read as "they
     * did the simulation". Only response_at (set when they actually act on
     * the portal) means that.
     */
    public function test_respondent_sent_a_simulation_but_never_acted_on_it_is_marked_questionnaire_only(): void
    {
        $user = User::factory()->create();
        $respondent = Respondent::factory()->create();
        SimulationEvent::factory()->for($respondent)->create(['response_at' => null]);

        $csv = "Submission ID,session_token,K1\n"
            ."sub_1,{$respondent->session_token},jawaban\n";

        $this->actingAs($user)->post(route('export.import-tally'), ['file' => $this->csvFile($csv)]);

        $this->assertSame(RespondentStatus::CompletedQuestionnaire, $respondent->fresh()->status);
    }

    public function test_importing_classifies_a_delivered_but_never_opened_simulation_as_waspada(): void
    {
        $user = User::factory()->create();
        $respondent = Respondent::factory()->sent()->create();
        $event = SimulationEvent::factory()->for($respondent)->create([
            'sent_at' => now()->subDay(),
            'first_access_at' => null,
            'response_at' => null,
            'behavior_status' => BehaviorStatus::TidakMerespons,
            'last_action' => null,
        ]);

        $csv = "Submission ID,session_token,K1\n"
            ."sub_1,{$respondent->session_token},jawaban\n";

        // Importing the same file again must give the same result.
        foreach (range(1, 2) as $ignored) {
            $this->actingAs($user)->post(route('export.import-tally'), ['file' => $this->csvFile($csv)]);

            $this->assertSame(BehaviorStatus::Waspada, $event->fresh()->behavior_status);
        }

        $this->assertSame(RespondentStatus::CompletedQuestionnaire, $respondent->fresh()->status);
    }

    public function test_unknown_session_tokens_are_skipped_and_counted(): void
    {
        $user = User::factory()->create();

        $csv = "Submission ID,session_token,K1\n"
            ."sub_1,00000000-0000-0000-0000-000000000000,jawaban\n";

        $this->actingAs($user)->post(route('export.import-tally'), ['file' => $this->csvFile($csv)])
            ->assertRedirect();

        $this->assertSame(0, QuestionnaireResult::count());
    }

    public function test_missing_session_token_column_is_rejected(): void
    {
        $user = User::factory()->create();

        $csv = "Submission ID,name\nsub_1,Budi\n";

        $this->actingAs($user)->post(route('export.import-tally'), ['file' => $this->csvFile($csv)])
            ->assertRedirect();

        $this->assertSame(0, QuestionnaireResult::count());
    }

    public function test_importing_the_same_submission_twice_does_not_duplicate(): void
    {
        $user = User::factory()->create();
        $respondent = Respondent::factory()->create();

        $csv = "Submission ID,session_token,K1\n"
            ."sub_1,{$respondent->session_token},jawaban\n";

        $this->actingAs($user)->post(route('export.import-tally'), ['file' => $this->csvFile($csv)]);
        $this->actingAs($user)->post(route('export.import-tally'), ['file' => $this->csvFile($csv)]);

        $this->assertSame(1, $respondent->questionnaireResult()->count());
    }

    /**
     * Regression: questionnaireResult() is a hasOne()->latestOfMany()
     * relation, which Laravel cannot reliably create/update through. A
     * submission already recorded (e.g. by the webhook) must still be
     * importable again without crashing on the tally_submission_id unique
     * index, even when the re-import's "Submitted at" differs from before.
     */
    public function test_reimporting_a_submission_already_recorded_elsewhere_updates_it_instead_of_crashing(): void
    {
        $user = User::factory()->create();
        $respondent = Respondent::factory()->create();
        $respondent->questionnaireResult()->create([
            'tally_submission_id' => '6DqyZBJ',
            'completion_status' => CompletionStatus::Selesai,
            'knowledge_answers' => ['K1' => 'jawaban lama'],
            'attitude_answers' => [],
            'behavior_answers' => [],
            'submitted_at' => now()->subHours(3),
        ]);

        $csv = "Submission ID,\"Submitted at\",session_token,K1\n"
            .'6DqyZBJ,'.now()->format('Y-m-d H:i:s').",{$respondent->session_token},jawaban baru\n";

        $this->actingAs($user)
            ->post(route('export.import-tally'), ['file' => $this->csvFile($csv)])
            ->assertRedirect();

        $this->assertSame(1, $respondent->questionnaireResult()->count());
        $this->assertSame('jawaban baru', $respondent->fresh()->questionnaireResult->knowledge_answers['K1']);
    }

    public function test_two_submissions_for_the_same_respondent_resolve_to_the_latest_by_real_submitted_at(): void
    {
        $user = User::factory()->create();
        $respondent = Respondent::factory()->create();

        $csv = "Submission ID,\"Submitted at\",session_token,K1\n"
            ."sub_first,2026-11-11 02:50:16,{$respondent->session_token},Jawaban pertama\n"
            ."sub_second,2026-11-11 02:55:49,{$respondent->session_token},Jawaban kedua\n";

        $this->actingAs($user)->post(route('export.import-tally'), ['file' => $this->csvFile($csv)]);

        $this->assertSame(2, $respondent->questionnaireResult()->getRelated()->where('respondent_id', $respondent->id)->count());

        $resolved = $respondent->fresh()->questionnaireResult;
        $this->assertSame('Jawaban kedua', $resolved->knowledge_answers['K1']);
        $this->assertSame('2026-11-11 02:55:49', $resolved->submitted_at->format('Y-m-d H:i:s'));
    }

    public function test_the_kelas_column_updates_the_respondents_class_group(): void
    {
        $user = User::factory()->create();
        $respondent = Respondent::factory()->create(['class_group' => 'Default']);

        $csv = "Submission ID,session_token,kelas,Kelas,K1\n"
            ."sub_1,{$respondent->session_token},,XII IPA 1,jawaban\n";

        $this->actingAs($user)->post(route('export.import-tally'), ['file' => $this->csvFile($csv)]);

        $this->assertSame('XII IPA 1', $respondent->fresh()->class_group);
    }

    public function test_an_xlsx_export_from_tally_is_imported_the_same_way_as_csv(): void
    {
        $user = User::factory()->create();
        $respondent = Respondent::factory()->create(['session_token' => 'fixture-token-aaa']);

        $file = new UploadedFile(
            base_path('tests/Fixtures/sample-tally-export.xlsx'),
            'sample-tally-export.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true,
        );

        $this->actingAs($user)
            ->post(route('export.import-tally'), ['file' => $file])
            ->assertRedirect();

        $result = $respondent->questionnaireResult()->first();
        $this->assertNotNull($result);
        $this->assertSame('Jawaban Benar Fixture', $result->knowledge_answers['K1']);
        $this->assertSame('4', $result->attitude_answers['A1']);
        $this->assertSame('2', $result->behavior_answers['B1']);
    }

    public function test_import_requires_authentication(): void
    {
        $csv = "Submission ID,session_token,K1\nsub_1,token,jawaban\n";

        $this->post(route('export.import-tally'), ['file' => $this->csvFile($csv)])
            ->assertRedirect(route('login'));
    }
}
