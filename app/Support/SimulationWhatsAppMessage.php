<?php

namespace App\Support;

use App\Models\Respondent;

/**
 * WhatsApp wording of the simulated phishing message, shared by the first send
 * and the manual resend from the Pengingat page.
 */
class SimulationWhatsAppMessage
{
    public static function for(Respondent $respondent): string
    {
        $content = SimulationThemeContent::for($respondent->effectiveTheme());
        $accessUrl = route('simulation.access', ['respondent' => $respondent->session_token]);

        return "*{$content['org_name']}*\n\n"
            .'Halo'.($respondent->name ? " {$respondent->name}" : '').",\n\n"
            ."{$content['lead']}\n\n"
            ."{$content['warning_note']}\n\n"
            ."👉 {$accessUrl}";
    }
}
