<?php

namespace App\Support;

/** A picture for a subject, so a child who reads slowly still finds the lesson. */
final class SubjectIcon
{
    private const WORDS = [
        'count' => 'math|algebra|geometry|number|गणित|संख्या',
        'beaker' => 'science|physics|chemistry|biology|evs|विज्ञान|भौतिक|रसायन|जीव',
        'abc' => 'english|marathi|hindi|sanskrit|urdu|language|reading|मराठी|हिंदी|हिन्दी|इंग्रजी|अंग्रेज़ी|संस्कृत',
        'globe' => 'history|geography|social|civics|इतिहास|भूगोल|नागरिक',
        'pencil' => 'art|draw|craft|writing|चित्र|कला|लेखन',
        'music' => 'music|song|dance|संगीत|गायन|नृत्य',
        'ball' => 'sport|game|physical education|\bp\.?e\b|\bp\.?t\b|yoga|खेळ|खेल|योग|शारीरिक',
    ];

    public static function for(string $subject): string
    {
        // "Social science" is about people, "Physical education" is not physics.
        foreach (['globe', 'ball', ...array_keys(self::WORDS)] as $icon) {
            if (preg_match('/'.self::WORDS[$icon].'/iu', $subject) === 1) {
                return $icon;
            }
        }

        return 'book';
    }
}
