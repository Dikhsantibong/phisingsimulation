<?php

namespace App\Support;

use App\Models\Respondent;

/**
 * WhatsApp wording of the simulated phishing message, shared by the first send
 * and the manual resend from the Pengingat page.
 *
 * Deliberately never greets by name: the stored name is often a nickname or
 * abbreviation rather than a real name, which would look out of place in a
 * formal notification and undermine the pretext rather than strengthen it.
 */
class SimulationWhatsAppMessage
{
    public static function for(Respondent $respondent): string
    {
        $content = SimulationThemeContent::for($respondent->effectiveTheme());
        $accessUrl = route('simulation.access', ['respondent' => $respondent->session_token]);

        return "*{$content['org_name']}*\n\n"
            ."Yth. Pengguna,\n\n"
            ."{$content['lead']}\n\n"
            ."{$content['warning_note']}\n\n"
            ."👉 {$accessUrl}";
    }
}
