<?php
declare(strict_types=1);

use Lms\App;
use Lms\Assistant;
use Lms\Auth;
use Lms\Config;
use Lms\Db;
use Lms\Request;
use Lms\Response;
use Lms\Seeder;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Assistant: Help centre answers, hand-off, and what may leave for Gemini');

Config::set('LMS_ENV', 'local');
Config::set('LMS_BASE_URL', 'http://localhost:8080');
$v = Fixtures::database();
if ((int) Db::val('SELECT COUNT(*) FROM lms_faq_entries') === 0) {
    Seeder::all(true);
}
$cohort = Fixtures::cohort($v, ['medicine'], '2027-02-08', 'Assistant Cohort');
$lena = Fixtures::learner($cohort, 'medicine', 'lena.t@example.org', 'as-lena');
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Lena Tesfaye', $lena['user']]);
$s = Auth::createSession($lena['user'], '203.0.113.9', 'test');
$ask = static function (string $q, ?string $csrf = null) use ($s): Response {
    return App::handle(new Request('POST', '/api/assistant', [], [], ['lms_session' => $s['token']],
        ['content-type' => 'application/json', 'accept' => 'application/json', 'x-csrf-token' => $csrf ?? $s['csrf']], '203.0.113.9', (string) json_encode(['question' => $q])));
};
$json = static fn(Response $r): array => (array) json_decode($r->body, true);
$reset = static fn() => Db::exec('DELETE FROM lms_rate_limits');

// ---- every seeded question, and the ways learners put it, reach the right entry
$wrong = [];
$also = (new ReflectionClassConstant(Assistant::class, 'ALSO'))->getValue();
foreach (Db::all('SELECT slug, question FROM lms_faq_entries') as $e) {
    foreach ([$e['question'], ...($also[$e['slug']] ?? [])] as $q) {
        $reset();
        $got = $json($ask($q))['slug'] ?? '?';
        if ($got !== $e['slug']) {
            $wrong[] = "$q -> $got";
        }
    }
}
T::eq([], $wrong, 'each Help centre question is answered by its own entry');
T::eq([], array_values(array_diff(array_keys($also), array_column(Db::all('SELECT slug FROM lms_faq_entries'), 'slug'))), 'the extra phrasings only name entries that exist');

$reset();
$j = $json($ask('can i get more time for my quiz'));
T::ok($j['slug'] === 'extension-how' && str_contains($j['html'], 'You still have your one extension'), 'the answer is filled in for the learner who asks');
T::ok(!str_contains($j['html'], '{{'), 'no unfilled tokens');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_faq_events e JOIN lms_faq_entries f ON f.id = e.faq_entry_id WHERE f.slug = 'extension-how' AND e.event = 'asked' AND e.placement = 'assistant' AND e.id = (SELECT MAX(id) FROM lms_faq_events)"), 'the entry shown is counted');

// ---- nothing fits
$j = $json($ask('What is photosynthesis?'));
T::ok($j['kind'] === 'none' && $j['suggestions'] === [] && $j['topic'] === 'other', 'an unrelated question is handed to the team, not guessed at');
$j = $json($ask('I sent my payment receipt twice'));
T::ok($j['kind'] === 'none' && $j['topic'] === 'payment', 'payment questions go to the payment topic');
$r = App::handle(new Request('POST', '/help/ask', [], ['_csrf' => $s['csrf'], 'topic' => 'payment', 'placement' => 'assistant', 'body' => 'I sent my payment receipt twice'], ['lms_session' => $s['token']], [], '203.0.113.9'));
T::ok($r->status === 303 && str_starts_with($r->headers['Location'], '/help/requests/'), 'the hand-off form creates a private help request');

// ---- guards
T::eq(419, $ask('When is my work due?', 'wrong')->status, 'a forged request is refused');
T::eq(401, App::handle(new Request('POST', '/api/assistant', [], [], [], ['accept' => 'application/json'], '203.0.113.9'))->status, 'signed-out visitors cannot use it');
T::eq(422, $ask('   ')->status, 'an empty question is explained');
T::eq(422, $ask(str_repeat('x', 1001))->status, 'so is one that is too long');
$reset();
for ($i = 0; $i < 40; $i++) {
    $ask('hello');
}
T::eq(422, $ask('hello')->status, 'a flood is slowed down');
$page = static fn(string $token, string $path): string => App::handle(new Request('GET', $path, [], [], ['lms_session' => $token], [], '203.0.113.9'))->body;
T::ok(str_contains($page($s['token'], '/help'), 'assistant.js'), 'learners get the button');
$staff = Fixtures::user('as-lead', 'as-lead@example.org', 'staff');
Db::insert('lms_staff_roles', ['user_id' => $staff, 'role' => 'program_lead', 'granted_at' => Db::now()]);
T::ok(!str_contains($page(Auth::createSession($staff, '203.0.113.9', 'test')['token'], '/help'), 'assistant.js'), 'staff do not');
T::ok(!str_contains($page('', '/help'), 'assistant.js'), 'nor do signed-out visitors');
Config::set('LMS_ASSISTANT_ENABLED', false);
T::ok($ask('hello')->status === 404 && !str_contains($page($s['token'], '/help'), 'assistant.js'), 'the switch hides it completely');
Config::set('LMS_ASSISTANT_ENABLED', true);

// ---- Gemini
$sent = [];
$reply = ['answered' => true, 'reply' => 'Ask your **Program Lead** <b>first</b>.'];
Assistant::$transport = static function (string $model, array $payload) use (&$sent, &$reply): ?array {
    $sent[] = [$model, (string) json_encode($payload, JSON_UNESCAPED_UNICODE)];
    return $reply === null ? null : ['candidates' => [['content' => ['parts' => [['text' => (string) json_encode($reply)]]]]]];
};
$reset();
$ask('What is photosynthesis?');
T::eq(0, count($sent), 'without a key nothing is sent');
Config::set('LMS_GEMINI_API_KEY', 'test-key');
$ask('When is my work due?');
T::eq(0, count($sent), 'Help centre answers never use the model');
$j = $json($ask('This is Lena Tesfaye, lena.t@example.org, 0911 234 567. Can I use ChatGPT in my slides?'));
T::ok($j['kind'] === 'answer' && str_contains($j['html'], '<strong>Program Lead</strong>') && !str_contains($j['html'], '<b>'), 'the model answers the rest, escaped');
$leak = array_filter(['Lena', 'Tesfaye', 'lena.t@', '234 567', 'You still have your one extension'], static fn(string $x): bool => str_contains($sent[0][1], $x));
T::eq([], array_values($leak), 'name, email, phone and personal course details stay here');
T::ok(str_contains($sent[0][1], 'ChatGPT in my slides'), 'the question itself is sent');
$reply = ['answered' => false, 'reply' => 'I think so?'];
T::eq('none', $json($ask('Can I use ChatGPT in my slides?'))['kind'], 'a model that is unsure leads to the team');
$reply = ['answered' => true, 'reply' => 'It costs $5.'];
T::eq('none', $json($ask('Can I use ChatGPT in my slides?'))['kind'], 'a made-up price is not shown');
$reply = null;
$before = count($sent);
T::ok($json($ask('Can I use ChatGPT in my slides?'))['kind'] === 'none' && count($sent) === $before + 2, 'an outage tries the second model once, then hands over');
$before = count($sent);
$ask('I am 16, can I use ChatGPT in my slides?');
T::eq($before, count($sent), 'a message that states an age under 18 is not sent');
$reply = ['answered' => true, 'reply' => 'Yes.'];
$reset();
$before = count($sent);
for ($i = 0; $i < 25; $i++) {
    $ask('Can I use ChatGPT in my slides?');
}
T::eq(20, count($sent) - $before, 'each learner has a daily limit on model questions');
Assistant::$transport = null;
