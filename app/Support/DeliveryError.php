<?php

namespace App\Support;

use Illuminate\Support\Str;
use Throwable;

/**
 * Turns a failed email/WhatsApp delivery into a message that tells the
 * researcher what went wrong, whether it is safe to resend, and what to fix.
 */
class DeliveryError
{
    public const UNCONFIRMED = 'Belum ada kepastian pesan terkirim. Cek folder Terkirim Gmail atau riwayat Fonnte, lalu kirim ulang hanya jika pesannya tidak ada.';

    public static function forEmail(Throwable $exception): string
    {
        $detail = Str::lower($exception->getMessage());

        return match (true) {
            Str::contains($detail, ['5.4.5', 'sending limit', 'sending quota']) => 'Batas kirim harian Gmail tercapai, email belum terkirim. Tunggu 24 jam, lalu kirim ulang.',
            Str::contains($detail, ['failed to authenticate', 'code "535"']) => 'Gmail menolak login pengirim, email belum terkirim. Perbaiki MAIL_USERNAME dan MAIL_PASSWORD (App Password) di .env, lalu kirim ulang.',
            Str::contains($detail, ['5.1.1', '5.1.3', 'does not comply with addr-spec', 'recipient address rejected']) => 'Alamat email ditolak, email belum terkirim. Hapus responden ini, lalu kirim lagi dengan alamat yang benar.',
            Str::contains($detail, 'connection could not be established') => 'Server email tidak dapat dihubungi, email belum terkirim. Periksa internet, MAIL_HOST, dan MAIL_PORT, lalu kirim ulang.',
            default => self::UNCONFIRMED.' Rincian ada di storage/logs/laravel.log.',
        };
    }

    /**
     * @param  string  $reason  The `reason` text Fonnte returns when it rejects a message.
     */
    public static function forFonnteRejection(string $reason): string
    {
        $detail = Str::lower($reason);

        return match (true) {
            Str::contains($detail, 'token') => 'Token Fonnte ditolak, pesan belum terkirim. Perbaiki FONNTE_TOKEN di .env, lalu kirim ulang.',
            Str::contains($detail, 'quota') => 'Kuota Fonnte habis, pesan belum terkirim. Isi ulang kuota, lalu kirim ulang.',
            Str::contains($detail, 'disconnect') => 'Perangkat WhatsApp di Fonnte terputus, pesan belum terkirim. Sambungkan ulang di dashboard Fonnte, lalu kirim ulang.',
            Str::contains($detail, ['target', 'number']) => 'Nomor WhatsApp ditolak, pesan belum terkirim. Periksa nomor responden.',
            default => 'Fonnte menolak pesan ('.($reason !== '' ? $reason : 'tanpa alasan').'), pesan belum terkirim. Periksa dashboard Fonnte, lalu kirim ulang.',
        };
    }
}
