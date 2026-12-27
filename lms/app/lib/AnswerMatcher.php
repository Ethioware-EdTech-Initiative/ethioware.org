<?php
declare(strict_types=1);

namespace Lms;

/**
 * Matches a learner's question to a reviewed answer, without a language model.
 *
 * This file exists twice: chatbot/api/AnswerMatcher.php (website) and lms/app/lib/AnswerMatcher.php (LMS), because the
 * two deploy to separate folders. They must stay identical apart from the namespace line; ci/answer-matcher-drift.py
 * fails the build when they differ.
 *
 * Tuned to stay silent rather than guess. Words the reviewed answers never use count strongly against a match, so
 * "How do I apply to MIT?" does not get the answer to "How do I apply?".
 */
final class AnswerMatcher
{
    /** At or above this score the reviewed answer is shown. */
    public const CONFIDENT = 0.66;
    /** At or above this score the question is offered as a suggestion ("Did you mean ...?"). */
    public const SUGGEST = 0.34;
    /** The best answer must beat the runner-up by this much, otherwise the question is ambiguous. */
    private const MARGIN = 0.04;

    private const STOP = [
        'a', 'an', 'the', 'is', 'are', 'am', 'was', 'be', 'been', 'do', 'does', 'did', 'i', 'im', 'me', 'my', 'we', 'our',
        'you', 'your', 'it', 'its', 'this', 'that', 'there', 'to', 'of', 'in', 'on', 'at', 'for', 'and', 'or', 'with',
        'by', 'from', 'as', 'if', 'so', 'can', 'could', 'would', 'should', 'will', 'shall', 'may', 'have', 'has', 'had',
        'please', 'hi', 'hello', 'hey', 'thanks', 'thank', 'just', 'about', 'any', 'some', 'tell', 'know', 'want', 'like',
        'need', 'what', 'whats', 'which', 'how', 'give', 'ethioware', 'll', 've', 're', 's', 't', 'get', 'also', 'us',
    ];

    /** Different words for one idea. Applied after stemming, so keys and values are stems. */
    private const SAME = [
        'cost' => 'price', 'fee' => 'price', 'pric' => 'price', 'tuition' => 'price', 'charg' => 'price', 'expens' => 'price',
        'enrol' => 'apply', 'enroll' => 'apply', 'register' => 'apply', 'registr' => 'apply', 'application' => 'apply',
        'applic' => 'apply', 'appli' => 'apply', 'signup' => 'apply', 'join' => 'apply', 'admission' => 'apply', 'enrolment' => 'apply',
        'enrollment' => 'apply', 'cours' => 'program', 'programme' => 'program', 'programm' => 'program', 'track' => 'program',
        'train' => 'program', 'pretrain' => 'program', 'class' => 'program', 'cohort' => 'program',
        'login' => 'signin', 'logon' => 'signin', 'log' => 'signin', 'sign' => 'signin',
        'due' => 'deadline', 'late' => 'behind', 'extend' => 'extension', 'extra' => 'extension',
        'certif' => 'certificate', 'mark' => 'score', 'grade' => 'score', 'result' => 'score', 'rank' => 'score', 'stand' => 'score',
        'video' => 'record', 'duration' => 'long', 'length' => 'long', 'begin' => 'start', 'reference' => 'recommendation',
        'refer' => 'recommendation', 'recommend' => 'recommendation', 'coding' => 'software', 'cod' => 'software',
        'med' => 'medicine', 'medical' => 'medicine', 'doctor' => 'medicine', 'engineer' => 'engineering', 'lawyer' => 'law', 'legal' => 'law',
        'intern' => 'internship', 'authentic' => 'verify', 'valid' => 'verify', 'mum' => 'parent', 'mother' => 'parent', 'father' => 'parent',
        'mandatory' => 'must', 'requir' => 'must', 'compulsory' => 'must', 'obligatory' => 'must',
        'phone' => 'contact', 'email' => 'contact', 'reach' => 'contact', 'forgot' => 'forget',
    ];

    /** @var array<string,array<int,array<string,true>>> answer id => list of phrasings, each a set of stems */
    private array $index = [];
    /** @var array<string,float> stem => how much it distinguishes one answer from another */
    private array $weight = [];
    private float $unknown = 1.0;
    /** @var array<string,string> a phrasing in plain lower-case words => answer id */
    private array $exact = [];

    /**
     * @param array<string,array<int,string>> $phrasings answer id => ways of asking for it
     * @param array<int,string> $exactOnly ids that need the whole phrase, such as greetings
     */
    public function __construct(array $phrasings, array $exactOnly = [])
    {
        $seen = [];
        foreach ($phrasings as $id => $list) {
            $id = (string) $id;
            foreach ($list as $phrase) {
                $this->exact[self::plain($phrase)] ??= $id;
                $stems = self::stems($phrase);
                if ($stems === [] || in_array($id, $exactOnly, true)) {
                    continue;
                }
                $this->index[$id][] = $stems;
                foreach ($stems as $stem => $_) {
                    $seen[$stem][$id] = true;
                }
            }
        }
        $total = max(1, count($this->index));
        foreach ($seen as $stem => $ids) {
            $this->weight[(string) $stem] = 0.4 + log(1 + $total / count($ids));
        }
        $this->unknown = 0.4 + log(1 + $total);
    }

    /** @return array<string,float> answer id => score from 0 to 1, best first */
    public function scores(string $question): array
    {
        $asked = $this->known(self::stems($question));
        if ($asked === []) {
            return [];
        }
        $askedWeight = $this->sum($asked);
        $out = [];
        foreach ($this->index as $id => $phrasings) {
            $best = 0.0;
            foreach ($phrasings as $phrase) {
                $common = $this->sum(array_intersect_key($asked, $phrase));
                $best = max($best, 2 * $common / ($askedWeight + $this->sum($phrase)));
            }
            if ($best > 0) {
                $out[(string) $id] = round($best, 4);
            }
        }
        arsort($out);
        return $out;
    }

    /** The id of the reviewed answer to show, or null when no answer is a clear match. */
    public function best(string $question): ?string
    {
        $exact = $this->exact[self::plain($question)] ?? null;
        if ($exact !== null) {
            return $exact;
        }
        $scores = $this->scores($question);
        $id = array_key_first($scores);
        if ($id === null || $scores[$id] < self::CONFIDENT) {
            return null;
        }
        $next = array_values($scores)[1] ?? 0.0;
        return $scores[$id] - $next >= self::MARGIN ? (string) $id : null;
    }

    /** Ids worth offering when nothing matched clearly. @return array<int,string> */
    public function suggestions(string $question, int $max = 3): array
    {
        $near = array_filter($this->scores($question), static fn(float $s): bool => $s >= self::SUGGEST);
        return array_map('strval', array_slice(array_keys($near), 0, $max));
    }

    /**
     * Removes what looks like personal data before text goes to an outside service. It cannot recognise everything a
     * person might type, which is why the chat window also asks people not to share personal details.
     *
     * @param array<int,string> $known values already on file (a name, an organisation) to remove wherever they appear
     */
    public static function redact(string $text, array $known = []): string
    {
        foreach ($known as $value) {
            if (mb_strlen(trim($value)) >= 2) {
                $text = (string) preg_replace('/(?<![\p{L}\p{N}])' . preg_quote(trim($value), '/') . '(?![\p{L}\p{N}])/iu', '[removed]', $text);
            }
        }
        $rules = [
            '/[\p{L}\p{N}._%+-]+\s?@\s?[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+/u' => '[email removed]',
            '~\bhttps?://\S+~iu' => '[link removed]',
            '/(?<![\p{L}\p{N}])@[A-Za-z0-9_.]{3,}/u' => '[handle removed]',
            '/\b[A-Z]{1,4}\d{6,}\b/iu' => '[code removed]',
            '/(?<!\p{N})\+?\d(?:[\s().-]*\d){6,}(?!\p{N})/u' => '[number removed]',
            '/\b(password|passcode|pin|otp|code)(\s*(?:is|was|:|=)\s*)\S+/iu' => '$1$2[removed]',
            '/\b(my (?:full )?name is|my name\'s|i am called|call me|this is)\s+\p{L}[\p{L}\'’-]*(?:\s+\p{Lu}[\p{L}\'’-]*){0,3}/iu' => '$1 [name removed]',
        ];
        foreach ($rules as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }
        return $text;
    }

    /** True when a generated reply states an amount of money or promises that something is free. */
    public static function statesPrice(string $reply): bool
    {
        return preg_match('/[$€£]\s*\d|\b(?:usd|etb|birr|dollars?|euros?)\s*\d|\d[\d,.]*\s*(?:\$|€|£|(?:usd|etb|birr|dollars?|euros?)\b)/iu', $reply) === 1
            || preg_match('/\bfree of charge\b|\bat no cost\b|\bno (?:application |tuition )?fees?\b|\b(?:is|are|it\'s|completely|totally|entirely) free\b(?! to\b)/iu', $reply) === 1;
    }

    /** True when the writer states an age below 18 (their own or their child's). */
    public static function statesMinor(string $message): bool
    {
        $patterns = [
            '/\b(?:i am|i\'m|i’m|im|age(?:d)?(?: is)?|he is|she is|he\'s|she\'s)\s*:?\s*(\d{1,2})\b(?!\s*(?:%|th\b|weeks?|days?|months?|hours?|minutes?|units?|points?|modules?|quiz|assignments?|percent))/iu',
            '/\b(\d{1,2})[\s-]*(?:years?|yrs?|yo)\b[\s-]*(?:old)?/iu',
        ];
        foreach ($patterns as $i => $pattern) {
            if (preg_match_all($pattern, $message, $m, PREG_SET_ORDER)) {
                foreach ($m as $hit) {
                    // "10 years of experience" is not an age; "16 years old" and "16 yo" are.
                    if ($i === 1 && !preg_match('/old|yo/i', $hit[0])) continue;
                    if ((int) $hit[1] >= 8 && (int) $hit[1] < 18) return true;
                }
            }
        }
        return false;
    }

    private static function plain(string $text): string
    {
        $text = mb_strtolower(str_replace(['’', "'"], '', $text));
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));
    }

    /** @return array<string,true> */
    private static function stems(string $text): array
    {
        $text = mb_strtolower(str_replace(['’', "'"], '', $text));
        $text = (string) preg_replace(['/\bsign(?:ing)?[\s-]+in\b/u', '/\blog(?:ging)?[\s-]+in\b/u', '/\bsign(?:ing)?[\s-]+up\b/u', '/\bpre[\s-]+/u'], ['signin', 'signin', 'signup', 'pre'], $text);
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (in_array($word, self::STOP, true)) {
                continue;
            }
            $stem = self::stem($word);
            $out[self::SAME[$word] ?? self::SAME[$stem] ?? $stem] = true;
        }
        return $out;
    }

    private static function stem(string $word): string
    {
        foreach (['ing' => 4, 'ies' => 3, 'ed' => 4, 'es' => 4, 's' => 3] as $end => $keep) {
            if (str_ends_with($word, $end) && !str_ends_with($word, 'ss') && mb_strlen($word) - strlen($end) >= $keep) {
                $word = mb_substr($word, 0, -strlen($end)) . ($end === 'ies' ? 'y' : '');
                break;
            }
        }
        return mb_strlen($word) > 4 && str_ends_with($word, 'e') ? mb_substr($word, 0, -1) : $word;
    }

    /** Reads small typing mistakes as the word they are closest to. @param array<string,true> $stems @return array<string,true> */
    private function known(array $stems): array
    {
        $out = [];
        foreach ($stems as $stem => $_) {
            $stem = (string) $stem;
            if (!isset($this->weight[$stem]) && strlen($stem) >= 4) {
                foreach ($this->weight as $word => $_w) {
                    $word = (string) $word;
                    if ($word[0] === $stem[0] && abs(strlen($word) - strlen($stem)) <= 1 && strlen($word) >= 5 && levenshtein($stem, $word) <= 1) {
                        $stem = $word;
                        break;
                    }
                }
            }
            $out[$stem] = true;
        }
        return $out;
    }

    /** @param array<string,true> $stems */
    private function sum(array $stems): float
    {
        $sum = 0.0;
        foreach ($stems as $stem => $_) {
            $sum += $this->weight[$stem] ?? $this->unknown;
        }
        return $sum;
    }
}
