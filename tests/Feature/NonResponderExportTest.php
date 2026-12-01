<?php

namespace Tests\Feature;

use App\Enums\RespondentStatus;
use App\Models\Respondent;
use App\Models\User;
use App\Support\KnowledgeAnswerKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What gets stored and exported for a respondent who never pressed anything
 * on the portal, from the real access, webhook and export requests.
 */
class NonResponderExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_non_responder_stays_tidak_merespons_after_the_questionnaire(): void
    {
        $respondent = $this->respondentWhoOpenedThePortalOnly();

        $this->submitQuestionnaire($respondent);

        $this->assertSame(RespondentStatus::CompletedQuestionnaire, $respondent->fresh()->status);

        foreach (['export.download', 'export.download-scored'] as $export) {
            $row = $this->exportedRow($export, $respondent);

            $this->assertSame('completed_questionnaire', $row['status']);
            $this->assertSame('tidak_merespons', $row['behavior_status']);
            $this->assertSame('Tidak Merespons', $row['jenis_tindakan']);
            $this->assertSame('0', $row['mengetik_form']);
            $this->assertSame('', $row['response_at']);
        }
    }

    public function test_a_non_responder_is_scored_the_same_as_waspada(): void
    {
        $nonResponder = $this->respondentWhoOpenedThePortalOnly();
        $alert = $this->respondentWhoOpenedThePortalOnly();
        $this->post(route('simulation.behavior', ['respondent' => $alert->session_token]), [
            'action' => 'reject',
            'keystroke_detected' => false,
        ]);
        $this->submitQuestionnaire($nonResponder);
        $this->submitQuestionnaire($alert);

        $nonResponderRow = $this->exportedRow('export.download-scored', $nonResponder);
        $alertRow = $this->exportedRow('export.download-scored', $alert);

        $this->assertSame('waspada', $alertRow['behavior_status']);
        $this->assertSame('100', $nonResponderRow['simulasi_score']);
        $this->assertSame($alertRow['simulasi_score'], $nonResponderRow['simulasi_score']);
        $this->assertSame($alertRow['tingkat_kesadaran_score'], $nonResponderRow['tingkat_kesadaran_score']);
        $this->assertSame('Tinggi', $nonResponderRow['tingkat_kesadaran']);
    }

    public function test_a_delivered_but_never_opened_simulation_becomes_waspada_after_the_questionnaire(): void
    {
        $respondent = Respondent::factory()->sent()->create();
        $respondent->simulationEvent()->create(['sent_at' => now()]);

        $this->submitQuestionnaire($respondent);

        foreach (['export.download', 'export.download-scored'] as $export) {
            $row = $this->exportedRow($export, $respondent);

            $this->assertSame('completed_questionnaire', $row['status']);
            $this->assertSame('waspada', $row['behavior_status']);
            $this->assertSame('Tidak Akses Simulasi, Isi Kuesioner', $row['jenis_tindakan']);
            $this->assertSame('', $row['first_access_at']);
            $this->assertSame('', $row['response_at']);
        }

        $this->assertSame('100', $this->exportedRow('export.download-scored', $respondent)['simulasi_score']);
    }

    public function test_a_delivered_but_never_opened_simulation_without_a_questionnaire_stays_tidak_merespons(): void
    {
        $respondent = Respondent::factory()->sent()->create();
        $respondent->simulationEvent()->create(['sent_at' => now()]);

        $this->assertSame('tidak_merespons', $this->exportedRow('export.download', $respondent)['behavior_status']);
    }

    public function test_a_questionnaire_without_a_delivered_simulation_keeps_the_behaviour_empty(): void
    {
        $respondent = Respondent::factory()->create();

        $this->submitQuestionnaire($respondent);

        $row = $this->exportedRow('export.download-scored', $respondent);

        $this->assertSame('', $row['behavior_status']);
        $this->assertSame('Belum Ada Aktivitas', $row['jenis_tindakan']);
        $this->assertSame('100', $row['simulasi_score']);
        $this->assertNull($respondent->fresh()->simulationEvent);
    }

    public function test_a_non_responder_without_a_questionnaire_is_exported_without_a_label(): void
    {
        $respondent = $this->respondentWhoOpenedThePortalOnly();

        $row = $this->exportedRow('export.download-scored', $respondent);

        $this->assertSame('clicked', $row['status']);
        $this->assertSame('tidak_merespons', $row['behavior_status']);
        $this->assertSame('100', $row['simulasi_score']);
        $this->assertSame('', $row['total_knowledge']);
        $this->assertSame('', $row['tingkat_kesadaran_score']);
        $this->assertSame('', $row['tingkat_kesadaran']);
    }

    private function respondentWhoOpenedThePortalOnly(): Respondent
    {
        $respondent = Respondent::factory()->sent()->create();
        $respondent->simulationEvent()->create(['sent_at' => now()]);

        $this->get(route('simulation.access', ['respondent' => $respondent->session_token]))->assertOk();
        $this->post(route('simulation.opened', ['respondent' => $respondent->session_token]))->assertNoContent();

        return $respondent;
    }

    private function submitQuestionnaire(Respondent $respondent): void
    {
        $fields = [['key' => 'session_token', 'label' => 'session_token', 'value' => $respondent->session_token]];

        foreach (KnowledgeAnswerKey::all() as $key => $answer) {
            $fields[] = ['key' => $key, 'label' => $key, 'value' => $answer];
        }

        foreach (['A', 'B'] as $prefix) {
            foreach (range(1, 8) as $number) {
                $fields[] = ['key' => $prefix.$number, 'label' => $prefix.$number, 'value' => 4];
            }
        }

        $this->postJson(route('webhooks.tally'), [
            'data' => ['submissionId' => 'sub-'.$respondent->id, 'fields' => $fields],
        ])->assertOk();
    }

    /**
     * @return array<string, string>
     */
    private function exportedRow(string $routeName, Respondent $respondent): array
    {
        $csv = $this->actingAs(User::factory()->create())->get(route($routeName))->streamedContent();
        $lines = array_map(
            fn (string $line) => str_getcsv($line, escape: '\\'),
            explode("\n", trim(str_replace("\xEF\xBB\xBF", '', $csv))),
        );
        $header = array_shift($lines);

        foreach ($lines as $line) {
            $row = array_combine($header, $line);

            if ($row['session_token'] === $respondent->session_token) {
                return $row;
            }
        }

        $this->fail("Respondent {$respondent->session_token} is missing from the export.");
    }
}
