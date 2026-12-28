<?php

namespace App\Support;

/** What a student or parent is asked about a teacher or a school, in plain words. */
final class RatingForm
{
    public const SCALE = [1 => 'Never', 2 => 'Rarely', 3 => 'Sometimes', 4 => 'Often', 5 => 'Always'];

    public const SCHOOL_SCALE = [1 => 'Very poor', 2 => 'Poor', 3 => 'All right', 4 => 'Good', 5 => 'Very good'];

    public const FEELINGS = ['happy' => 'Happy', 'okay' => 'Okay', 'bored' => 'Bored', 'worried' => 'Worried', 'scared' => 'Scared'];

    /** teacher_rating_components.key => the question; an unknown key shows its own label. */
    public const TEACHER = [
        'subject_knowledge' => 'Knows the subject well',
        'explanation' => 'Explains so that I understand',
        'communication' => 'Speaks clearly and listens',
        'engagement' => 'Makes the lesson interesting',
        'fairness' => 'Treats everyone the same',
        'classroom_management' => 'Keeps the class calm, so we can learn',
        'individual_attention' => 'Gives time to each student',
        'practical_learning' => 'Uses examples and activities',
        'feedback' => 'Tells me what to do better',
        'homework' => 'Gives useful homework and checks it',
        'student_support' => 'Helps when I am stuck',
        'punctuality' => 'Comes on time and teaches the full period',
    ];

    public const TEACHER_BOXES = [
        'can_learn' => 'I can learn this subject',
        'can_ask' => 'I can ask questions without fear',
        'encourages' => 'The teacher encourages me',
        'too_fast' => 'The teacher goes too fast',
        'not_finished' => 'Chapters are left half done',
        'favourites' => 'The teacher has favourites',
        'phone' => 'The teacher is often on the phone',
        'tuition' => 'We are pushed to take paid tuition',
        'insults' => 'The teacher insults or shames students',
        'hurts' => 'The teacher hits or hurts students',
    ];

    public const SCHOOL_BOXES = [
        'safe' => 'My child is safe there',
        'told' => 'We are told what we need to know',
        'answered' => 'Our questions are answered',
        'toilets' => 'Toilets are not clean',
        'water' => 'Drinking water is not good',
        'crowded' => 'Classes are too full',
        'extra_money' => 'We are asked for money outside the fees',
        'one_shop' => 'We must buy from one shop',
        'pressure' => 'We are pressed not to complain',
    ];

    /** Answers that mean somebody may need help now. */
    public const SERIOUS = ['insults', 'hurts'];

    /** Fewer people than this and an answer could be guessed. */
    public const SHOW_FROM = 5;

    /** @param list<string> $ticked */
    public static function isSerious(?string $feeling, array $ticked): bool
    {
        return $feeling === 'scared' || array_intersect($ticked, self::SERIOUS) !== [];
    }
}
