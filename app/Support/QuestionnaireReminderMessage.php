<?php

namespace App\Support;

use App\Models\Respondent;

/**
 * WhatsApp wording for the questionnaire follow-up, in two variants: one for
 * respondents who finished the simulation portal (submit/tolak) and one
 * for those who never did. The latter deliberately never mentions phishing.
 * Neither uses the respondent's name, which not every student has on record.
 */
class QuestionnaireReminderMessage
{
    private const SIMULATION_COMPLETED = <<<'TEXT'
        *Riset Edukasi Phishing*

        Salam sejahtera, siswa SMA Negeri 1 Kendari.

        Saya mahasiswa Jurusan Informatika, Universitas Halu Oleo. Simulasi phishing yang Anda ikuti merupakan bagian dari penelitian Tugas Akhir saya yang dilakukan pada siswa di SMA Negeri 1 Kendari, dengan izin pihak sekolah. Saya memohon maaf atas ketidaknyamanannya.

        Kuesioner Anda belum diselesaikan. Saya memohon kesediaan Anda untuk mengisinya (sekitar 5 menit):

        👉 {link kuesioner}

        Jawaban Anda dijaga kerahasiaannya, dan partisipasi Anda sangat berarti bagi penelitian ini. Terima kasih.

        Salam,
        Peneliti
        TEXT;

    private const SIMULATION_NOT_COMPLETED = <<<'TEXT'
        *Penelitian Keamanan Digital Siswa*

        Salam sejahtera, siswa SMA Negeri 1 Kendari.

        Saya mahasiswa Jurusan Informatika, Universitas Halu Oleo. Saat ini saya sedang melakukan penelitian Tugas Akhir mengenai keamanan digital pada siswa di SMA Negeri 1 Kendari, dengan izin pihak sekolah.

        Saya memohon kesediaan Anda untuk mengisi kuesioner berikut (sekitar 5 menit):

        👉 {link kuesioner}

        Jawaban Anda dijaga kerahasiaannya, dan partisipasi Anda sangat berarti bagi penelitian ini. Terima kasih.

        Salam,
        Peneliti
        TEXT;

    /**
     * Build the message matching the respondent's current progress. A recorded
     * `response_at` is what marks the simulation as finished, so a reminder
     * queued before they finished still gets the right wording.
     */
    public static function for(Respondent $respondent, string $questionnaireUrl): string
    {
        $template = $respondent->simulationEvent?->response_at !== null
            ? self::SIMULATION_COMPLETED
            : self::SIMULATION_NOT_COMPLETED;

        return strtr($template, ['{link kuesioner}' => $questionnaireUrl]);
    }
}
