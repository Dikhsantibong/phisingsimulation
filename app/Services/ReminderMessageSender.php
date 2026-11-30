<?php

namespace App\Services;

use App\Models\Respondent;
use App\Support\QuestionnaireReminderMessage;
use App\Support\SimulationWhatsAppMessage;

/**
 * Sends the WhatsApp message the researcher picks on the Pengingat page,
 * one reminder at a time or many at once.
 */
class ReminderMessageSender
{
    public const SIMULATION = 'simulation';

    public const QUESTIONNAIRE = 'questionnaire';

    public const LABELS = [
        self::SIMULATION => 'simulasi',
        self::QUESTIONNAIRE => 'kuesioner',
    ];

    public function __construct(private readonly FonnteService $fonnte) {}

    /**
     * Returns null when the gateway accepted the message, otherwise what went
     * wrong. Only accepted messages are counted on the respondent. The
     * questionnaire wording follows whether the simulation was finished.
     *
     * @param  self::SIMULATION|self::QUESTIONNAIRE  $kind
     */
    public function send(Respondent $respondent, string $kind): ?string
    {
        if (blank($respondent->whatsapp_number)) {
            return 'Responden tidak memiliki nomor WhatsApp.';
        }

        $message = $kind === self::SIMULATION
            ? SimulationWhatsAppMessage::for($respondent)
            : QuestionnaireReminderMessage::for(
                $respondent,
                $respondent->questionnaireUrl()
                    ?? route('simulation.reveal', ['respondent' => $respondent->session_token]),
            );

        $error = $this->fonnte->deliver($respondent->whatsapp_number, $message);

        if ($error === null) {
            $respondent->increment($kind === self::SIMULATION ? 'simulation_resend_count' : 'questionnaire_send_count');
        }

        return $error;
    }
}
