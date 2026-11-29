<?php

namespace App\Support;

use App\Models\Respondent;

/**
 * WhatsApp wording for the questionnaire follow-up, in two variants: one for
 * respondents who finished the simulation portal (submit/tolak) and one
 * for those who never did. The latter deliberately never mentions phishing.
 */
class QuestionnaireReminderMessage
{
    private const SIMULATION_COMPLETED = <<<'TEXT'
        *Riset Edukasi Phishing*

        Yth. {nama},

        *Latar belakang*
        Terima kasih telah mengikuti simulasi phishing. Simulasi tersebut merupakan bagian dari penelitian Tugas Akhir mahasiswa Jurusan Informatika, Universitas Halu Oleo, dengan izin SMA Negeri 1 Kendari. Kami memohon maaf atas ketidaknyamanannya.

        *Tindak lanjut*
        Kuesioner Anda belum diselesaikan. Kami mengharapkan kesediaan Anda untuk mengisinya (sekitar 5 menit) melalui tautan berikut:

        👉 {link kuesioner}

        *Penutup*
        Partisipasi Anda sangat berarti bagi keperluan penelitian ini, dan jawaban Anda dijaga kerahasiaannya. Terima kasih.
        TEXT;

    private const SIMULATION_NOT_COMPLETED = <<<'TEXT'
        *Penelitian Keamanan Digital Siswa*

        Yth. {nama},

        *Tujuan*
        Sehubungan dengan penelitian Tugas Akhir mahasiswa Jurusan Informatika, Universitas Halu Oleo, dengan izin SMA Negeri 1 Kendari, kami mengharapkan kesediaan Anda untuk mengisi kuesioner mengenai keamanan digital siswa.

        *Pengisian*
        Kuesioner memerlukan waktu sekitar 5 menit melalui tautan berikut:

        👉 {link kuesioner}

        *Penutup*
        Partisipasi Anda sangat berarti bagi keperluan penelitian ini, dan jawaban Anda dijaga kerahasiaannya. Terima kasih.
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

        return strtr($template, [
            '{nama}' => $respondent->name ?: 'Responden',
            '{link kuesioner}' => $questionnaireUrl,
        ]);
    }
}
