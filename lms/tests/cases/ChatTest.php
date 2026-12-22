<?php
declare(strict_types=1);

use Lms\Chat;
use Lms\Db;
use Lms\DomainError;
use Lms\ReleaseWeeks;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Chat: channels, posting rules, moderation, unread, polling');

$v = Fixtures::database();
$cohort = Fixtures::cohort($v, ['medicine', 'software'], '2027-02-08', 'Chat Cohort');
$cohort2 = Fixtures::cohort($v, ['medicine'], '2027-04-05', 'Other Cohort');
$lena = Fixtures::learner($cohort, 'medicine', 'lena@example.org', 'lena');
$omar = Fixtures::learner($cohort, 'medicine', 'omar@example.org', 'omar');
$dev = Fixtures::learner($cohort, 'software', 'dev@example.org', 'dev');
$zed = Fixtures::learner($cohort2, 'medicine', 'zed@example.org', 'zed');
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Lena Tesfaye Bekele', $lena['user']]);
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Omar Hassan', $omar['user']]);
$staff = Fixtures::user('chat-staff', 'staff2@example.org', 'staff');
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Rediet M', $staff]);
Db::insert('lms_staff_roles', ['user_id' => $staff, 'role' => 'program_lead', 'granted_at' => Db::now()]);
$L = $lena['user'];
$O = $omar['user'];
$D = $dev['user'];
$ch = static fn(int $cohortId, string $kind, ?string $title = null): int => (int) Db::val(
    'SELECT id FROM lms_channels WHERE cohort_id = ? AND kind = ?' . ($title ? ' AND title = ?' : ''), $title ? [$cohortId, $kind, $title] : [$cohortId, $kind]);
$reason = static function (callable $fn): string {
    try {
        $fn();
        return 'no error';
    } catch (DomainError $e) {
        return $e->reason;
    }
};

// ---- channels
T::eq(4 + 2, (int) Db::val('SELECT COUNT(*) FROM lms_channels WHERE cohort_id = ?', [$cohort]), 'a two-track cohort gets 4 standard channels and one per track');
T::eq(4, (int) Db::val('SELECT COUNT(*) FROM lms_channels WHERE cohort_id = ?', [$cohort2]), 'a one-track cohort gets no track channels');
Chat::ensureChannels($cohort);
T::eq(6, (int) Db::val('SELECT COUNT(*) FROM lms_channels WHERE cohort_id = ?', [$cohort]), 'creating channels again changes nothing');
$general = $ch($cohort, 'general');
$ann = $ch($cohort, 'announcements');
$help = $ch($cohort, 'help');
$staffCh = $ch($cohort, 'staff');
$medCh = $ch($cohort, 'track', 'medicine');
$softCh = $ch($cohort, 'track', 'software');
$titles = static fn(int $u): array => array_column(Chat::channelsFor($u), 'title');
T::eq(['announcements', 'general', 'help', 'medicine'], $titles($L), 'a Medicine learner sees the shared channels and her own track, not #staff or other tracks');
T::ok(in_array('software', $titles($D), true) && !in_array('medicine', $titles($D), true), 'a Software learner sees only the Software channel');
T::ok(in_array('staff', $titles($staff), true) && in_array('software', $titles($staff), true), 'staff see everything including #staff');
T::ok(!Chat::canView($L, Chat::channel($staffCh)), 'a learner cannot open #staff directly');
T::ok(!Chat::canView($L, Chat::channel($softCh)), 'or another track channel');
T::ok(!Chat::canView($zed['user'], Chat::channel($general)), 'a learner of another cohort cannot read this cohort');
T::ok(!Chat::canView(Fixtures::user('stranger', 's@example.org'), Chat::channel($general)), 'a signed-in stranger without a seat cannot read chat');

// ---- posting rules
$m1 = Chat::post($L, $general, "  Hello everyone!\r\n\r\n\r\n\r\nGlad to be here  ");
T::eq("Hello everyone!\n\nGlad to be here", Db::val('SELECT body FROM lms_messages WHERE id = ?', [$m1]), 'messages are trimmed and runs of blank lines collapsed');
T::eq('staff_only', $reason(fn() => Chat::post($L, $ann, 'can I post?')), 'learners cannot post in #announcements');
T::eq('no_access', $reason(fn() => Chat::post($L, $staffCh, 'hi')), 'or in #staff');
T::eq('no_access', $reason(fn() => Chat::post($L, $softCh, 'hi')), 'or in another track\'s channel');
T::eq('empty', $reason(fn() => Chat::post($L, $general, " \n\t ")), 'blank messages are refused');
T::eq('too_long', $reason(fn() => Chat::post($L, $general, str_repeat('ا', Chat::MAX_LEN + 1))), 'over-long messages are refused (counted in characters, so Amharic and Arabic are not penalised)');
T::ok(Chat::post($L, $general, str_repeat('ሰ', Chat::MAX_LEN)) > 0, 'a message of exactly the limit is accepted');
$sid = Chat::post($staff, $ann, 'Week 2 is open. Catch-up on Saturday.');
T::ok($sid > 0, 'staff can post announcements');
T::eq(3, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE kind = 'announcement'"), 'every learner in the cohort is notified of an announcement (not the other cohort)');
T::eq(3, (int) Db::val("SELECT COUNT(*) FROM lms_email_outbox WHERE dedupe_key LIKE 'chat-ann-$sid-%'"), 'and each gets one email');

// rate limit: Omar sends 10 then is slowed down
for ($i = 0; $i < Chat::RATE_MAX; $i++) {
    Chat::post($O, $general, "msg $i");
}
T::eq('slow_down', $reason(fn() => Chat::post($O, $general, 'one too many')), 'more than 10 messages a minute are slowed down');
T::ok(Chat::post($D, $softCh, 'someone else is unaffected') > 0, 'and the limit is per person');

// replies
$rep = Chat::post($D, $softCh, 'a reply', $m1);
T::eq(null, Db::val('SELECT reply_to_id FROM lms_messages WHERE id = ?', [$rep]), 'a reply to a message in a different channel is posted as a normal message');
$r2 = Chat::post($staff, $general, 'Welcome!', $m1);
T::eq($m1, (int) Db::val('SELECT reply_to_id FROM lms_messages WHERE id = ?', [$r2]), 'a reply inside the channel keeps its link');

// ---- display names and rendering
$shape = Chat::recent($general, $L);
$first = array_values(array_filter($shape, fn($m) => $m['id'] === $m1))[0];
T::eq('Lena B.', $first['name'], 'learners are shown as first name and last initial');
T::eq('Rediet M', array_values(array_filter($shape, fn($m) => $m['id'] === $r2))[0]['name'], 'the team is shown with full names');
T::ok(array_values(array_filter($shape, fn($m) => $m['id'] === $r2))[0]['is_staff'], 'and flagged as staff');
T::eq('Hello everyone!<br><br>Glad to be here', $first['html'], 'line breaks are kept');
T::eq('&lt;b&gt;x&lt;/b&gt; &lt;script&gt;alert(1)&lt;/script&gt;', Chat::render('<b>x</b> <script>alert(1)</script>'), 'markup is escaped');
T::eq('<a href="https://khanacademy.org/x?a=1&amp;b=2" target="_blank" rel="noopener noreferrer nofollow">https://khanacademy.org/x?a=1&amp;b=2</a>.', Chat::render('https://khanacademy.org/x?a=1&b=2.'), 'links are clickable, trailing punctuation stays outside, and & is escaped');
T::ok(!str_contains(Chat::render('javascript:alert(1) and [x](javascript:alert(1))'), '<a'), 'javascript: links are never made clickable');
T::eq('Mail me: a@b.org <span class="mention">@Omar</span>', Chat::render('Mail me: a@b.org @Omar'), 'mentions are highlighted but e-mail addresses are not');

// ---- mentions
Db::exec('DELETE FROM lms_rate_limits');
$men = Chat::post($L, $general, 'Thanks @Omar and @Rediet, also @Nobody');
T::eq(2, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE kind = 'mention'"), 'mentioned people are notified in the app');
T::eq(0, (int) Db::val("SELECT COUNT(*) FROM lms_email_outbox WHERE dedupe_key LIKE 'chat-mention-%'"), 'mentions do not send email');
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Omar Second', $D]);
T::eq([], array_filter(Chat::mentioned($general, '@Omar'), fn($u) => $u === $O || $u === $D), 'a first name shared by two people is not guessed');
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Test dev', $D]);

// ---- edit and delete
Db::exec('DELETE FROM lms_rate_limits');
$e1 = Chat::post($L, $general, 'Teh answer is 4');
Chat::edit($L, $e1, 'The answer is 4');
T::eq('The answer is 4', Db::val('SELECT body FROM lms_messages WHERE id = ?', [$e1]), 'authors can edit their message');
T::ok(Db::val('SELECT edited_at FROM lms_messages WHERE id = ?', [$e1]) !== null, 'and it is marked edited');
T::eq('not_yours', $reason(fn() => Chat::edit($O, $e1, 'hijack')), 'nobody else can edit it');
T::eq('not_yours', $reason(fn() => Chat::edit($staff, $e1, 'hijack')), 'not even staff (they delete, they do not rewrite)');
Db::exec("UPDATE lms_messages SET created_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s', time() - 16 * 60), $e1]);
T::eq('too_late', $reason(fn() => Chat::edit($L, $e1, 'late edit')), 'editing closes after 15 minutes');
T::eq('not_yours', $reason(fn() => Chat::remove($L, $e1)), 'and so does the author\'s own delete');
T::eq('reason_needed', $reason(fn() => Chat::remove($staff, $e1)), 'staff must give a reason to remove someone else\'s message');
Chat::remove($staff, $e1, 'Shares a test answer');
T::ok(Db::val('SELECT deleted_at FROM lms_messages WHERE id = ?', [$e1]) !== null, 'staff can remove it');
T::eq('Shares a test answer', json_decode((string) Db::val("SELECT detail_json FROM lms_audit_log WHERE action = 'chat.delete'"), true)['reason'], 'and the reason is in the audit log');
$gone = array_values(array_filter(Chat::recent($general, $O), fn($m) => $m['id'] === $e1))[0];
T::ok($gone['deleted'] && $gone['html'] === '', 'removed messages show no text to anyone');
$own = Chat::post($L, $general, 'oops wrong chat');
Chat::remove($L, $own);
T::ok(Db::val('SELECT deleted_at FROM lms_messages WHERE id = ?', [$own]) !== null, 'authors can delete their own recent message');

// ---- pin, answered
T::eq('staff_only', $reason(fn() => Chat::pin($L, $sid, true)), 'learners cannot pin');
Chat::pin($staff, $sid, true);
T::eq(1, count(Chat::pinnedAnnouncements($cohort, $L)), 'a pinned announcement is available for the dashboard');
Chat::pin($staff, $sid, false);
T::eq(0, count(Chat::pinnedAnnouncements($cohort, $L)), 'and can be unpinned');
$q = Chat::post($O, $help, 'How do I join the Khan class?');
T::eq('not_help', $reason(fn() => Chat::markAnswered($staff, $m1)), 'only #help questions can be marked answered');
Chat::markAnswered($staff, $q);
T::ok(array_values(array_filter(Chat::recent($help, $O), fn($m) => $m['id'] === $q))[0]['answered'], 'staff mark a question answered');

// ---- reports and mutes
$bad = Chat::post($O, $general, 'rude message');
T::eq('cannot_report', $reason(fn() => Chat::report($O, $bad)), 'you cannot report your own message');
T::eq('cannot_report', $reason(fn() => Chat::report($zed['user'], $bad)), 'or one you cannot see');
Chat::report($L, $bad, 'rude');
Chat::report($L, $bad, 'rude again');
Chat::report($D, $bad, '');
T::eq(1, count(Chat::openReports()), 'the report queue holds one message');
T::eq(2, (int) Chat::openReports()[0]['reports'], 'with two distinct reporters (a repeat report from the same person is not counted twice)');
Chat::mute($staff, $O, $cohort, 24);
T::ok(Chat::mutedUntil($O, $cohort) !== null, 'the learner is muted');
T::eq('muted', $reason(fn() => Chat::post($O, $general, 'still here')), 'a muted learner cannot post in group channels');
T::eq('muted', $reason(fn() => Chat::post($O, $help, 'still here')), 'including #help');
$dm = Chat::directFor($O, $cohort);
T::ok(Chat::post($O, $dm, 'I am sorry, can we talk?') > 0, 'but can still message the team privately');
T::eq(null, Chat::mutedUntil($L, $cohort), 'other learners are not affected');
T::eq('bad_mute', $reason(fn() => Chat::mute($staff, $L, $cohort, 5)), 'mute lengths are limited to 24 hours or 7 days');
T::eq('staff_only', $reason(fn() => Chat::mute($L, $O, $cohort, 24)), 'learners cannot mute');
Chat::remove($staff, $bad, 'Rude to another learner');
T::eq(0, count(Chat::openReports()), 'removing a reported message closes its report');
Chat::unmute($staff, $O, $cohort);
T::eq(null, Chat::mutedUntil($O, $cohort), 'staff can lift a mute');

// ---- direct messages
T::eq($dm, Chat::directFor($O, $cohort), 'a learner always gets the same direct channel');
T::ok(Chat::canView($O, Chat::channel($dm)) && Chat::canView($staff, Chat::channel($dm)), 'the learner and staff can read it');
T::ok(!Chat::canView($L, Chat::channel($dm)), 'another learner cannot');
T::eq('no_access', $reason(fn() => Chat::post($L, $dm, 'snooping')), 'or write into it');
T::eq('no_access', $reason(fn() => Chat::directFor($zed['user'], $cohort)), 'a learner cannot open a direct channel in a cohort she is not in');
T::eq(1, count(array_filter(Chat::channelsFor($O), fn($c) => $c['kind'] === 'direct')), 'the learner lists only her own direct channel');
T::eq(0, count(array_filter(Chat::channelsFor($staff), fn($c) => $c['kind'] === 'direct')), 'staff see direct channels in the inbox, not the channel list');
$inbox = Chat::inbox($staff);
T::ok(count($inbox) === 1 && $inbox[0]['waiting'] === true && $inbox[0]['unread'] === 1, 'the staff inbox shows a learner message waiting for a reply');
Chat::post($staff, $dm, 'Of course. Let\'s talk tomorrow.');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE kind = 'dm' AND user_id = ?", [$O]), 'a staff reply notifies the learner');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_email_outbox WHERE dedupe_key LIKE 'chat-dm-%'"), 'by email');
T::eq(false, Chat::inbox($staff)[0]['waiting'], 'and the conversation no longer waits for a reply');

// ---- unread and read markers
Db::exec('DELETE FROM lms_rate_limits');
$before = Chat::unreadTotal($D);
Chat::post($staff, $general, 'Reminder: Khan scores update on Fridays');
Chat::post($L, $general, 'Thanks!');
T::eq($before + 2, Chat::unreadTotal($D), 'unread counts grow with other people\'s messages');
$last = (int) Db::val('SELECT MAX(id) FROM lms_messages WHERE channel_id = ?', [$general]);
Chat::markRead($D, $general, $last);
$gen = array_values(array_filter(Chat::channelsFor($D), fn($c) => (int) $c['id'] === $general))[0];
T::eq(0, $gen['unread'], 'reading a channel clears its unread count');
Chat::markRead($D, $general, 1);
T::eq($last, (int) Db::val('SELECT last_read_message_id FROM lms_channel_members WHERE channel_id = ? AND user_id = ?', [$general, $D]), 'the read marker never moves backwards');
Chat::post($D, $general, 'my own message');
$gen = array_values(array_filter(Chat::channelsFor($D), fn($c) => (int) $c['id'] === $general))[0];
T::eq(0, $gen['unread'], 'your own messages are never unread');

// ---- polling
$base = (int) Db::val('SELECT MAX(id) FROM lms_messages WHERE channel_id = ?', [$general]);
$since = Db::now();
$p = Chat::poll($general, $D, $base, $since);
T::eq([], $p['messages'], 'nothing new, nothing returned');
Db::exec('DELETE FROM lms_rate_limits');
$newId = Chat::post($L, $general, 'a brand new message');
$p = Chat::poll($general, $D, $base, $since);
T::eq([$newId], array_column($p['messages'], 'id'), 'a poll returns only messages after the last id');
$old = Chat::post($L, $general, 'will change');
$hourAgo = gmdate('Y-m-d H:i:s', time() - 3600);
Db::exec('UPDATE lms_messages SET edited_at = ? WHERE edited_at IS NOT NULL', [$hourAgo]);
Db::exec('UPDATE lms_messages SET deleted_at = ? WHERE deleted_at IS NOT NULL', [$hourAgo]);
$since2 = Db::now();
Chat::edit($L, $old, 'has changed');
$p = Chat::poll($general, $D, $old, $since2);
T::eq([$old], array_column($p['changed'], 'id'), 'an edit made after the last poll is returned as a change');
T::eq('has changed', $p['changed'][0]['html'], 'with the new text');
Chat::remove($L, $old);
T::ok(Chat::poll($general, $D, $old, $since2)['changed'][0]['deleted'], 'a removal is returned as a change too');
T::eq([], Chat::poll($general, $D, $old, 'not a date')['changed'], 'a malformed "since" is ignored');

// ---- the end of a cohort
Db::exec("UPDATE lms_cohorts SET status = 'graduation' WHERE id = ?", [$cohort]);
Db::exec("UPDATE lms_cohorts SET status = 'closed' WHERE id = ?", [$cohort]);
Db::exec('DELETE FROM lms_rate_limits');
T::eq('read_only', $reason(fn() => Chat::post($L, $general, 'anyone there?')), 'when the cohort closes the chat becomes read-only');
T::eq('read_only', $reason(fn() => Chat::post($staff, $general, 'closing note')), 'for staff too');
T::ok(count(Chat::recent($general, $L)) > 0, 'but everyone can still read it');
