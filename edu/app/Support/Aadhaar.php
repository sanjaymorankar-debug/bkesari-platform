<?php

namespace App\Support;

/**
 * Education never stores an Aadhaar number (SCHOOL_ERP_PLAN.md, rule 5).
 * This finds one typed or pasted by mistake: twelve digits, in fours or
 * together, whose last digit is the right Verhoeff check digit. A number
 * after a plus sign is a phone number: one in ten of those with +91 would
 * pass the check digit by chance.
 */
final class Aadhaar
{
    private const D = ['0123456789', '1234067895', '2340178956', '3401289567', '4012395678', '5987604321', '6598710432', '7659821043', '8765932104', '9876543210'];

    private const P = ['0123456789', '1576283094', '5803796142', '8916043527', '9453126870', '4286573901', '2793806415', '7046913258'];

    public static function appearsIn(string $text): bool
    {
        preg_match_all('/(?<![\d+])[2-9]\d{3}[ -]?\d{4}[ -]?\d{4}(?!\d)/', $text, $matches);

        foreach ($matches[0] as $match) {
            $check = 0;

            foreach (str_split(strrev(preg_replace('/\D/', '', $match))) as $i => $digit) {
                $check = (int) self::D[$check][(int) self::P[$i % 8][(int) $digit]];
            }

            if ($check === 0) {
                return true;
            }
        }

        return false;
    }
}
