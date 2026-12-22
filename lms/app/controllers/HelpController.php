<?php
declare(strict_types=1);

namespace Lms;

final class HelpController
{
    private static function uid(): int
    {
        return (int) Auth::user()['id'];
    }

    // ------------------------------------------------------------------ the person asking

    public static function askForm(Request $r): Response
    {
        $about = $r->str('about');
        $faq = $about !== '' ? Faq::find($about) : null;
        return Response::html(View::page('help/ask', [
            'topic' => $faq !== null && isset(HelpDesk::TOPICS[$faq['bucket']]) ? $faq['bucket'] : $r->str('topic', 'other'),
            'faq' => $faq, 'placement' => $r->str('from'),
            'mine' => Db::all('SELECT id, topic, status, created_at FROM lms_help_requests WHERE user_id = ? ORDER BY id DESC LIMIT 10', [self::uid()]),
        ], 'Ask for help', 'help'));
    }

    public static function ask(Request $r): Response
    {
        $id = HelpDesk::ask(self::uid(), $r->str('topic'), $r->str('body'), $r->str('placement'));
        Flash::add('ok', 'Sent. You will get a reply here and by email within two working days.');
        return Response::redirect('/help/requests/' . $id);
    }

    /** The assistant window (public/assets/assistant.js). */
    public static function assistant(Request $r): Response
    {
        return Response::json(['ok' => true] + Assistant::answer($r->str('question'), Auth::user(), Auth::seat(self::uid())));
    }

    public static function show(Request $r, array $p): Response
    {
        $h = Db::one('SELECT id FROM lms_help_requests WHERE id = ? AND user_id = ?', [(int) $p[0], self::uid()]);
        if ($h === null) {
            return Response::notFound();
        }
        $h = HelpDesk::get((int) $p[0]);
        return Response::html(View::page('help/thread', ['h' => $h, 'replies' => HelpDesk::replies((int) $h['id']), 'staff' => false, 'replyBy' => HelpDesk::replyBy((string) $h['created_at'])], 'Your question', 'help'));
    }

    public static function reply(Request $r, array $p): Response
    {
        HelpDesk::reply((int) $p[0], self::uid(), $r->str('body'), false);
        Flash::add('ok', 'Sent.');
        return Response::redirect('/help/requests/' . (int) $p[0]);
    }

    public static function close(Request $r, array $p): Response
    {
        HelpDesk::close((int) $p[0], self::uid(), false);
        Flash::add('ok', 'Closed. Ask again any time.');
        return Response::redirect('/help/requests/' . (int) $p[0]);
    }

    // ------------------------------------------------------------------ staff

    public static function queue(Request $r): Response
    {
        return Response::html(View::page('help/queue', ['rows' => HelpDesk::queue()], 'Help inbox', 'helpdesk'));
    }

    public static function staffShow(Request $r, array $p): Response
    {
        $h = HelpDesk::get((int) $p[0]);
        $replies = HelpDesk::replies((int) $h['id']);
        $lastStaff = '';
        foreach ($replies as $x) {
            if ($x['kind'] === 'staff') {
                $lastStaff = (string) $x['body'];
            }
        }
        return Response::html(View::page('help/thread', ['h' => $h, 'replies' => $replies, 'staff' => true, 'replyBy' => HelpDesk::replyBy((string) $h['created_at']), 'lastStaff' => $lastStaff], 'Question', 'helpdesk'));
    }

    public static function staffReply(Request $r, array $p): Response
    {
        HelpDesk::reply((int) $p[0], self::uid(), $r->str('body'), true);
        Flash::add('ok', 'Reply sent.');
        return Response::redirect('/lead/help/' . (int) $p[0]);
    }

    public static function staffClose(Request $r, array $p): Response
    {
        HelpDesk::close((int) $p[0], self::uid(), true);
        return Response::redirect('/lead/help');
    }

    /** Turns an answered question into a FAQ entry. The staff member writes it without personal details. */
    public static function promote(Request $r, array $p): Response
    {
        $h = HelpDesk::get((int) $p[0]);
        $slug = HelpDesk::saveFaq(null, $r->input(), self::uid());
        Db::exec('UPDATE lms_help_requests SET faq_entry_id = (SELECT id FROM lms_faq_entries WHERE slug = ?) WHERE id = ?', [$slug, $h['id']]);
        Flash::add('ok', 'Added to the Help centre.');
        return Response::redirect('/lead/faq/' . $slug);
    }

    public static function faqList(Request $r): Response
    {
        $rows = Db::all(
            "SELECT f.slug, f.bucket, f.question, f.placements, f.is_published, f.edited_by,
                    (SELECT COUNT(*) FROM lms_faq_events e WHERE e.faq_entry_id = f.id AND e.event = 'helpful') AS yes,
                    (SELECT COUNT(*) FROM lms_faq_events e WHERE e.faq_entry_id = f.id AND e.event = 'not_helpful') AS no
             FROM lms_faq_entries f ORDER BY f.bucket, f.id"
        );
        return Response::html(View::page('help/faq_list', ['rows' => $rows], 'Help centre entries', 'helpdesk'));
    }

    public static function faqEdit(Request $r, array $p): Response
    {
        $e = Db::one('SELECT * FROM lms_faq_entries WHERE slug = ?', [$p[0]]);
        if ($e === null && $p[0] !== 'new') {
            return Response::notFound();
        }
        return Response::html(View::page('help/faq_edit', ['e' => $e], $e['question'] ?? 'New entry', 'helpdesk'));
    }

    public static function faqSave(Request $r, array $p): Response
    {
        $slug = HelpDesk::saveFaq($p[0] === 'new' ? null : $p[0], $r->input(), self::uid());
        Flash::add('ok', 'Saved.');
        return Response::redirect('/lead/faq/' . $slug);
    }
}
