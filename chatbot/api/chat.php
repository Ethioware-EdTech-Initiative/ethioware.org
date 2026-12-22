<?php
/**
 * Chatbot endpoint.
 *
 * GET  -> { success, enabled, ai }: whether the widget should appear, and whether to mention Google's AI.
 * POST -> one message or form. Reviewed answers (answers.php) come first. Gemini is asked only when none fits, a key
 *         is configured and the daily limit allows it. If there is still no answer, the visitor gets close questions
 *         or a contact form.
 *
 * Reply (always JSON):
 *   { success, reply, action, referral_url?, chips?, gate: {passed} }
 *   action: none | refer_apply | request_gate | suggest | handoff | capped
 */

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/decide.php';
require_once __DIR__ . '/gemini.php';

/** Visitor messages per conversation. */
const CHATBOT_SESSION_MESSAGE_CAP = 40;
/** Requests per network address per 15 minutes. Many learners share one mobile-network address. */
const CHATBOT_REQUESTS_PER_WINDOW = 120;

ew_request(['GET', 'POST']);
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    ew_json(['success' => true, 'enabled' => chatbot_enabled(), 'ai' => chatbot_enabled() && chatbot_ai_enabled()]);
}
if (!chatbot_enabled()) {
    ew_fail(503, 'disabled', 'The chat assistant is not available right now. Please email info@ethioware.org.');
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 16384) ew_fail(413, 'too_large', 'Please shorten your message.');
$input = ew_body();

$sessionId = $input['session_id'] ?? null;
if (!chatbot_is_valid_uuid($sessionId)) ew_fail(400, 'session', 'Please reload the page and try again.');
$type = $input['type'] ?? 'message';
if (!in_array($type, ['message', 'gate_submit', 'contact_submit'], true)) ew_fail(400, 'type', 'Please reload the page and try again.');

$page = chatbot_clean($input['page'] ?? null);
if ($page !== null) $page = mb_substr($page, 0, 255);
$requestId = chatbot_is_valid_uuid($input['request_id'] ?? null) ? strtolower($input['request_id']) : null;

// Check the input completely before anything is written.
$message = '';
$contact = [];
if ($type === 'message') {
    $message = mb_substr((string) chatbot_clean($input['message'] ?? null), 0, 2000);
    if ($message === '') ew_fail(400, 'message', 'Please type a message.');
} else {
    $contact = [
        'name' => mb_substr((string) chatbot_clean($input['name'] ?? null), 0, 150),
        'email' => (string) chatbot_clean($input['email'] ?? null),
        'phone' => mb_substr((string) chatbot_clean($input['phone'] ?? null), 0, 40) ?: null,
        'organization' => mb_substr((string) chatbot_clean($input['organization'] ?? null), 0, 150) ?: null,
    ];
    if ($contact['name'] === '' || strlen($contact['email']) > 190 || !filter_var($contact['email'], FILTER_VALIDATE_EMAIL)) {
        ew_fail(422, 'contact', 'Please provide your name and a valid email address.');
    }
}

$ip = chatbot_client_ip();
$conn = chatbot_db();
$conn->set_charset('utf8mb4');
ew_rate_limit($conn, 'chatbot', CHATBOT_REQUESTS_PER_WINDOW);

// One request at a time per conversation, so parallel requests cannot overwrite each other's transcript. The lock
// belongs to the connection, so it is released even if this script dies.
if (!chatbot_lock($conn, $sessionId)) {
    ew_fail(409, 'busy', 'I am still answering your last message. Please wait a moment.');
}

$lead = chatbot_ensure_lead($conn, $sessionId, $page);
$conversation = chatbot_get_conversation($conn, $sessionId, $ip);
$context = ['session_id' => $sessionId, 'ip_address' => $ip, 'page' => $page];

/** Saves the reply to the transcript and sends it. */
$respond = static function (string $reply, string $action = 'none', array $chips = []) use ($conn, $sessionId, &$conversation): void {
    chatbot_append_message($conn, $sessionId, $conversation, 'model', $reply, ['action' => $action, 'chips' => $chips]);
    ew_json(chatbot_reply_body(chatbot_get_lead($conn, $sessionId) ?? [], $reply, $action, $chips));
};

// ---------------------------------------------------------------------
// Contact forms
// ---------------------------------------------------------------------
if ($type !== 'message') {
    $isGate = $type === 'gate_submit';
    $question = chatbot_last_user_text($conversation['messages']);
    $isNew = ($lead['email'] ?? null) !== $contact['email'] || ($isGate && ($lead['gate_state'] ?? 'none') !== 'passed');

    $updates = array_filter($contact, static fn(?string $v): bool => $v !== null);
    if ($isGate) {
        $updates['gate_state'] = 'passed';
        if (!in_array($lead['status'] ?? '', ['apply_started', 'apply_completed'], true)) $updates['status'] = 'gated_captured';
    }
    chatbot_update_lead($conn, $sessionId, $updates);
    if ($isGate) chatbot_log_event($conn, 'gate_passed', $context);

    if ($isNew) {
        $sent = chatbot_send_mail(
            chatbot_setting('CHATBOT_LEAD_EMAIL', 'admin@ethioware.org'),
            $isGate ? 'Chatbot: partnership enquiry' : 'Chatbot: question for the team',
            "Name: {$contact['name']}\nEmail: {$contact['email']}\nPhone: " . ($contact['phone'] ?? '-')
                . "\nOrganization: " . ($contact['organization'] ?? '-') . "\nTopic: " . ($lead['intent'] ?? 'general')
                . "\nPage: " . ($page ?? '-') . "\n\nLast question:\n" . ($question ?? '-')
                . "\n\nThe full conversation is on the chatbot dashboard.",
            $contact['email']
        );
        // The lead is already saved, so a mail failure must not look like a failed form.
        if (!$sent) error_log('chatbot: lead notification not accepted for delivery, lead id ' . (int) ($lead['id'] ?? 0));
    }

    if (!$isGate) $respond('Thank you. The team has your question and will reply by email.');
    $topic = $question !== null ? chatbot_gate_intent($question) : null;
    $respond(chatbot_reviewed($topic ?? 'partnership')['reply']);
}

// ---------------------------------------------------------------------
// A message
// ---------------------------------------------------------------------

// A retry after a lost connection returns the reply already given instead of answering twice.
$alreadySaved = false;
if ($requestId !== null) {
    foreach ($conversation['messages'] as $i => $m) {
        if (($m['rid'] ?? null) !== $requestId) continue;
        $next = $conversation['messages'][$i + 1] ?? null;
        if (($next['role'] ?? '') === 'model') {
            ew_json(chatbot_reply_body($lead, (string) $next['text'], (string) ($next['action'] ?? 'none'), (array) ($next['chips'] ?? [])));
        }
        $alreadySaved = $i === count($conversation['messages']) - 1;
    }
}

$userTexts = chatbot_user_texts($conversation['messages']);
if (!$alreadySaved && count($userTexts) >= CHATBOT_SESSION_MESSAGE_CAP) {
    // Deliberately not stored: a capped conversation must stop growing.
    ew_json(chatbot_reply_body($lead, 'This conversation has reached its limit. Please email info@ethioware.org and the team will help you directly.', 'capped'));
}

$history = $conversation['messages'];
if ($alreadySaved) {
    array_pop($history);
} else {
    chatbot_append_message($conn, $sessionId, $conversation, 'user', $message, $requestId !== null ? ['rid' => $requestId] : []);
}

$gatePassed = ($lead['gate_state'] ?? 'none') === 'passed';
if (!$gatePassed && !empty($lead['name']) && !empty($lead['email']) && chatbot_gate_keyword_hit($message)) {
    // The gate asks for a name and email, and both are already on file.
    $gatePassed = true;
    chatbot_update_lead($conn, $sessionId, ['gate_state' => 'passed']);
    chatbot_log_event($conn, 'gate_passed', $context + ['detail' => 'contact already on file']);
}

$decision = chatbot_decide($message, $gatePassed);
$source = $decision['kind'] === 'none' ? 'unanswered' : 'answer:' . ($decision['id'] ?: $decision['kind']);

if ($decision['kind'] === 'none' && chatbot_ai_enabled() && !chatbot_any_minor([...$userTexts, $message])) {
    $known = array_filter([$lead['name'] ?? null, $lead['organization'] ?? null, ...explode(' ', (string) ($lead['name'] ?? ''))]);
    $clean = static fn(string $text): string => AnswerMatcher::redact($text, $known);
    $data = chatbot_call_gemini(
        chatbot_build_system_prompt($gatePassed),
        array_map(static fn(array $m): array => ['role' => $m['role'] ?? 'user', 'text' => $clean((string) ($m['text'] ?? ''))], array_slice($history, -8)),
        $clean($message),
        static fn(): bool => chatbot_ai_budget($conn, $ip)
    );
    if ($data === null) {
        chatbot_log_event($conn, 'quota_fallback', $context);
    } else {
        $ai = chatbot_check_ai_reply($data, $gatePassed);
        if ($ai !== null) {
            $decision = $ai;
            $source = 'ai';
        }
    }
}

if ($decision['kind'] === 'none') {
    if ($decision['id'] !== '') {                       // a gated topic whose exact question we could not match
        $decision = chatbot_reviewed($decision['id']);
    } elseif ($decision['chips']) {
        $decision = ['reply' => "I'm not sure I understood. Is it one of these? If not, you can ask the team.", 'action' => 'suggest'] + $decision;
    } else {
        $decision = ['reply' => "I don't have an answer for that. Leave your name and email and the team will reply, or write to info@ethioware.org.", 'action' => 'handoff'] + $decision;
    }
}

chatbot_log_event($conn, 'message', $context + ['detail' => $source]);

$updates = [];
if ($decision['intent'] !== 'general') $updates['intent'] = $decision['intent'];
if ($decision['program'] !== '' && $decision['program'] !== 'Unsure') $updates['program_interest'] = $decision['program'];
$action = $decision['action'];

if ($decision['kind'] === 'gate') {
    $action = 'request_gate';
    if (($lead['gate_state'] ?? 'none') === 'none') {
        $updates['gate_state'] = 'locked';
        chatbot_log_event($conn, 'gate_shown', $context + ['detail' => $decision['intent']]);
    }
} elseif ($action === 'refer_apply' && empty($lead['referral_token'])) {
    $updates += ['referral_token' => chatbot_uuid4(), 'source' => 'chatbot_apply'];
    if (($lead['status'] ?? 'chat_only') === 'chat_only') $updates['status'] = 'referred';
    chatbot_log_event($conn, 'referred', $context + ['referral_token' => $updates['referral_token'], 'detail' => $decision['program']]);
}
chatbot_update_lead($conn, $sessionId, $updates);

$respond($decision['reply'], $action, $decision['chips']);
