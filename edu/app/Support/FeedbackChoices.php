<?php

namespace App\Support;

/** The statements a person can tick beside the scores: how they feel, good or bad. */
final class FeedbackChoices
{
    /** Scores from 1 to 5, in words a child can choose between. */
    public const SCALE = [1 => 'Poor', 2 => 'Not good', 3 => 'All right', 4 => 'Good', 5 => 'Very good'];

    public const TEACHER_BY_STUDENT = [
        'i_understand' => 'I understand the lessons',
        'i_can_ask' => 'I can ask when I do not understand',
        'i_feel_safe' => 'I feel safe in this class',
        'i_enjoy' => 'I enjoy learning this subject',
        'respects_me' => 'The teacher speaks to us with respect',
        'too_fast' => 'The lessons go too fast for me',
        'not_explained' => 'Some topics are left without explaining',
        'afraid_to_ask' => 'I am afraid to ask questions',
        'shouts' => 'The teacher shouts or insults students',
        'often_absent' => 'The teacher is often late or absent',
        'pushes_tuition' => 'The teacher pushes us to take private tuition',
    ];

    public const TEACHER_BY_PARENT = [
        'child_understands' => 'My child understands the lessons',
        'child_likes' => 'My child likes this class',
        'tells_us' => 'The teacher tells us how our child is doing',
        'listens' => 'The teacher listens when we ask for help',
        'checks_homework' => 'Homework is checked',
        'child_afraid' => 'My child is afraid of this teacher',
        'treats_unfairly' => 'My child is treated unfairly',
        'often_absent' => 'The teacher is often late or absent',
        'pushes_tuition' => 'The teacher pushes private tuition',
    ];

    public const SCHOOL = [
        'feel_safe' => 'Children are safe here',
        'clean' => 'Classrooms and toilets are clean',
        'answers' => 'The school answers our questions',
        'fees_clear' => 'Fees are clear, with receipts',
        'would_recommend' => 'I would recommend this school',
        'hidden_costs' => 'There are costs nobody told us about',
        'bullying' => 'Bullying is not dealt with',
        'no_answer' => 'Complaints get no answer',
        'forced_buying' => 'We must buy books or uniform from one shop',
    ];

    /** @return array<string, string> */
    public static function forTeacher(string $raterRole): array
    {
        return $raterRole === 'student' ? self::TEACHER_BY_STUDENT : self::TEACHER_BY_PARENT;
    }
}
