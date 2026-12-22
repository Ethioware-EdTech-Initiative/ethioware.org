<?php
/**
 * Decides how to answer a message before any language model is involved. No database and no network, so every rule
 * here is covered by ci/chatbot-content-test.php.
 *
 * Order matters: partnership gate, stated age, reviewed answer, price question, then nothing (the caller may try
 * Gemini, and otherwise offers suggestions or a contact form).
 */

require_once __DIR__ . '/AnswerMatcher.php';
require_once __DIR__ . '/prompt.php';

/** Answer ids about an existing learner's course, recorded as 'support' on the dashboard. */
const CHATBOT_SUPPORT_ANSWERS = ['signin', 'khan-signin', 'deadline', 'extension', 'behind', 'score', 'letter', 'capstone',
    'graduation', 'recordings', 'lms-down', 'certificate', 'verify', 'community', 'refund'];
const CHATBOT_GENERAL_ANSWERS = ['hello', 'thanks', 'about', 'contact', 'parent', 'privacy', 'bot', 'language', 'internship', 'mentor'];

const CHATBOT_AGE_REPLY = "Ethioware's programs are for learners aged 18 or older, so you can't join yet. You are welcome to follow our public updates at https://t.me/ethioware and apply when you turn 18. If you have a question, please ask a parent to write to parents@ethioware.org.";

/** @return array<string,array<string,mixed>> */
function chatbot_answers(): array {
    static $answers = null;
    return $answers ??= require __DIR__ . '/answers.php';
}

function chatbot_matcher(bool $gatePassed): AnswerMatcher {
    static $built = [];
    if (!isset($built[(int) $gatePassed])) {
        $phrasings = [];
        foreach (chatbot_answers() as $id => $entry) {
            if (!empty($entry['gated']) && !$gatePassed) continue;
            $phrasings[$id] = array_merge([$entry['q']], $entry['also'] ?? []);
        }
        $built[(int) $gatePassed] = new AnswerMatcher($phrasings, ['hello', 'thanks']);
    }
    return $built[(int) $gatePassed];
}

/** Which gated topic a message is about, or null. */
function chatbot_gate_intent(string $message): ?string {
    if (!chatbot_gate_keyword_hit($message)) return null;
    if (preg_match('/\b(?:sponsor\w*|donat\w*|fundrais\w*)/i', $message)) return 'donation';
    if (preg_match('/\bpartner\w*/i', $message)) return 'partnership';
    return 'investment';
}

/** A question about money, in whatever words. "How much time" is not one. */
function chatbot_price_question(string $message): bool {
    return preg_match('/\b(?:pric(?:e|es|ing)|costs?|fees?|tuition|discounts?|afford|cheap(?:er)?|expensive|birr|etb|usd|dollars?)\b'
        . '|\bhow much\b(?!\s+(?:time|work|effort|experience|homework|of|longer))'
        . '|\b(?:is|are|it|for|completely|totally)\s+free\b(?!\s+(?:time|to))|\bfree of charge\b/i', $message) === 1;
}

function chatbot_states_minor(string $message): bool {
    return AnswerMatcher::statesMinor($message);
}

function chatbot_answer_intent(string $id): string {
    if (in_array($id, ['partnership', 'donation', 'investment'], true)) return $id;
    if ($id === 'price' || $id === 'aid') return 'pricing';
    if (in_array($id, CHATBOT_SUPPORT_ANSWERS, true)) return 'support';
    return in_array($id, CHATBOT_GENERAL_ANSWERS, true) ? 'general' : 'enrollment';
}

/** The reviewed answer with this id, in the shape chat.php sends. */
function chatbot_reviewed(string $id): array {
    $all = chatbot_answers();
    $entry = $all[$id];
    return [
        'kind' => 'answer', 'id' => $id, 'reply' => $entry['a'], 'action' => $entry['action'] ?? 'none',
        'program' => $entry['program'] ?? '', 'intent' => chatbot_answer_intent($id),
        'chips' => array_map(static fn(string $next): string => $all[$next]['q'], $entry['chips'] ?? []),
    ];
}

/**
 * @return array{kind:string,id:string,reply:string,action:string,program:string,intent:string,chips:array<int,string>}
 *   kind: 'answer' (show it), 'gate' (ask for contact details first), 'none' (no reviewed answer fits; chips may
 *   hold close questions, and id may name a gated answer to use if the model is unavailable).
 */
function chatbot_decide(string $message, bool $gatePassed): array {
    $none = ['kind' => 'none', 'id' => '', 'reply' => '', 'action' => 'none', 'program' => '', 'intent' => 'general', 'chips' => []];

    if (preg_match('/\p{Ethiopic}/u', $message)) return chatbot_reviewed('language');

    $gated = chatbot_gate_intent($message);
    if ($gated !== null && !$gatePassed) {
        return ['kind' => 'gate', 'intent' => $gated,
            'reply' => "Thank you for your interest. Our partnerships team handles this directly. Share your name and email below and they will follow up with you."] + $none;
    }
    if (chatbot_states_minor($message)) {
        return ['kind' => 'answer', 'id' => 'eligibility', 'reply' => CHATBOT_AGE_REPLY, 'intent' => 'enrollment'] + $none;
    }

    $matcher = chatbot_matcher($gatePassed);
    $id = $matcher->best($message);
    if ($id !== null) return chatbot_reviewed($id);
    if (chatbot_price_question($message)) return chatbot_reviewed('price');
    if ($gated !== null) return ['id' => $gated, 'intent' => $gated] + $none;

    $answers = chatbot_answers();
    return ['chips' => array_map(static fn(string $near): string => $answers[$near]['q'], $matcher->suggestions($message))] + $none;
}

/** True when any of the visitor's messages states an age below 18. Those conversations never go to the model. */
function chatbot_any_minor(array $texts): bool {
    foreach ($texts as $text) {
        if (chatbot_states_minor($text)) return true;
    }
    return false;
}

/**
 * Turns the model's output into a decision, or null when it had no answer. The model is never trusted with prices or
 * with opening the gate: both are checked here.
 */
function chatbot_check_ai_reply(array $data, bool $gatePassed): ?array {
    $reply = is_string($data['reply'] ?? null) ? trim($data['reply']) : '';
    $action = in_array($data['action'] ?? '', ['refer_apply', 'request_gate', 'handoff'], true) ? $data['action'] : 'none';
    if ($reply === '' || $action === 'handoff') return null;

    $intent = in_array($data['intent'] ?? '', CHATBOT_INTENTS, true) ? $data['intent'] : 'general';
    $program = in_array($data['program'] ?? '', CHATBOT_PROGRAMS, true) ? $data['program'] : '';
    $out = ['kind' => 'answer', 'id' => '', 'reply' => mb_substr($reply, 0, 2000), 'action' => 'none', 'program' => $program, 'intent' => $intent, 'chips' => []];

    if (AnswerMatcher::statesPrice($reply)) {
        return ['reply' => chatbot_reviewed('price')['reply'], 'intent' => 'pricing'] + $out;
    }
    if ($action === 'request_gate') {
        return $gatePassed ? $out : ['kind' => 'gate', 'intent' => in_array($intent, CHATBOT_GATED_INTENTS, true) ? $intent : 'partnership'] + $out;
    }
    if ($action === 'refer_apply' && $program !== 'Research Scholars Program') $out['action'] = 'refer_apply';
    return $out;
}
