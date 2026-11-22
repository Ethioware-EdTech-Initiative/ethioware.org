<?php
declare(strict_types=1);

namespace Lms;

/** /staff: people and roles, curriculum approval, certificate artwork, settings, audit, numbers. */
final class AdminController
{
    public const ROLES = ['program_lead' => 'Program Lead', 'education_lead' => 'Education Lead', 'operations' => 'Operations', 'admin' => 'Admin'];
    private const FONTS = ['PlayfairDisplay-Bold', 'PlayfairDisplay-Regular', 'PlayfairDisplay-Italic', 'Script', 'Poppins-Bold', 'Poppins-Regular'];

    private static function uid(): int
    {
        return (int) Auth::user()['id'];
    }

    public static function home(Request $r): Response
    {
        return Response::html(View::page('staff/home', [
            'mail' => Outbox::health(), 'mailMode' => Mailer::mode(),
            'lastRun' => Db::val('SELECT MAX(started_at) FROM lms_job_runs'),
            'errors' => Db::all("SELECT job, started_at, result FROM lms_job_runs WHERE result LIKE 'ERROR%' ORDER BY started_at DESC LIMIT 5"),
        ], 'Administration', 'staff'));
    }

    public static function users(Request $r): Response
    {
        $users = Db::all("SELECT id, email, full_name, last_seen_at FROM lms_users WHERE kind = 'staff' AND deleted_at IS NULL ORDER BY email");
        foreach ($users as &$u) {
            $u['roles'] = array_column(Db::all('SELECT role FROM lms_staff_roles WHERE user_id = ?', [$u['id']]), 'role');
        }
        unset($u);
        return Response::html(View::page('staff/users', ['users' => $users], 'Staff and roles', 'staff'));
    }

    public static function saveRoles(Request $r, array $p): Response
    {
        $id = (int) $p[0];
        if (Db::val("SELECT 1 FROM lms_users WHERE id = ? AND kind = 'staff'", [$id]) === null) {
            return Response::notFound();
        }
        $want = array_values(array_intersect(array_keys(self::ROLES), (array) ($r->input()['roles'] ?? [])));
        Db::tx(static function () use ($id, $want): void {
            if (!in_array('admin', $want, true) && Db::val("SELECT 1 FROM lms_staff_roles WHERE user_id = ? AND role = 'admin'", [$id]) !== null
                && (int) Db::val("SELECT COUNT(*) FROM lms_staff_roles WHERE role = 'admin'") <= 1) {
                throw new DomainError('last_admin', 'This is the only admin. Give someone else the admin role first.');
            }
            Db::exec('DELETE FROM lms_staff_roles WHERE user_id = ?', [$id]);
            foreach ($want as $role) {
                Db::insert('lms_staff_roles', ['user_id' => $id, 'role' => $role, 'granted_by' => self::uid(), 'granted_at' => Db::now()]);
            }
            Audit::log(self::uid(), 'staff.set_roles', 'user', $id, ['roles' => $want]);
        });
        Flash::add('ok', 'Roles saved.');
        return Response::redirect('/staff/users');
    }

    public static function curriculum(Request $r): Response
    {
        $versions = Db::all('SELECT * FROM lms_curriculum_versions ORDER BY id DESC');
        foreach ($versions as &$v) {
            $v['hours'] = Db::all(
                "SELECT t.title, i.week_no, SUM(i.est_minutes) AS minutes, SUM(CASE WHEN i.est_source = 'estimate' THEN 1 ELSE 0 END) AS estimated, SUM(i.mapping_assumed) AS assumed
                 FROM lms_curriculum_items i JOIN lms_tracks t ON t.id = i.track_id WHERE i.version_id = ? AND i.tier = 'core' GROUP BY t.title, t.sort_order, i.week_no ORDER BY t.sort_order, i.week_no",
                [$v['id']]
            );
        }
        unset($v);
        return Response::html(View::page('staff/curriculum', ['versions' => $versions], 'Curriculum', 'staff'));
    }

    public static function approveCurriculum(Request $r, array $p): Response
    {
        $n = Db::exec('UPDATE lms_curriculum_versions SET approved_at = ?, approved_by = ? WHERE id = ? AND approved_at IS NULL', [Db::now(), self::uid(), (int) $p[0]]);
        if ($n > 0) {
            Audit::log(self::uid(), 'curriculum.approve', 'curriculum_version', (int) $p[0]);
            Flash::add('ok', 'Curriculum approved. Cohorts using it can now open.');
        }
        return Response::redirect('/staff/curriculum');
    }

    /** @return string[] image file names the certificate layouts ask for */
    private static function artworkNames(): array
    {
        $names = ['paper-texture.png', 'corner-bands.png', 'ethioware-logo.png', 'ornament-divider.png', 'seal-with-signature.png'];
        foreach (Db::all('SELECT layout_json FROM lms_certificate_templates') as $t) {
            $j = json_decode((string) $t['layout_json'], true) ?: [];
            $L = $j['layout'] ?? [];
            $names = array_merge($names, [$L['canvas']['background'] ?? '', $L['canvas']['overlay'] ?? '', $L['logo']['file'] ?? '', $L['divider_top']['file'] ?? '', $L['seal']['file'] ?? '', $j['logo_strip'] ?? '']);
        }
        return array_values(array_unique(array_filter($names, static fn($n) => is_string($n) && preg_match('/^[A-Za-z0-9._-]+\.(png|jpe?g|webp)$/', $n))));
    }

    public static function certificates(Request $r): Response
    {
        $dir = CertRender::assetsDir();
        $art = [];
        foreach (self::artworkNames() as $n) {
            $art[$n] = is_file("$dir/$n");
        }
        $fonts = [];
        foreach (self::FONTS as $f) {
            $fonts[$f] = is_file("$dir/fonts/$f.ttf") || is_file("$dir/fonts/$f.otf");
        }
        return Response::html(View::page('staff/certificates', [
            'art' => $art, 'fonts' => $fonts,
            'templates' => Db::all('SELECT c.id, c.version, c.body_en, c.body_fr, c.is_active, c.approved_at, t.title FROM lms_certificate_templates c JOIN lms_tracks t ON t.id = c.track_id ORDER BY t.sort_order, c.id'),
        ], 'Certificate templates', 'staff'));
    }

    public static function uploadAsset(Request $r): Response
    {
        $slot = $r->str('slot');
        $data = $r->upload('file', 8_000_000) ?? throw new DomainError('no_file', 'Choose a file.');
        $dir = CertRender::assetsDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (str_starts_with($slot, 'font:')) {
            $key = substr($slot, 5);
            $magic = substr($data, 0, 4);
            $ext = $magic === "OTTO" ? 'otf' : ($magic === "\x00\x01\x00\x00" || $magic === 'true' ? 'ttf' : '');
            if (!in_array($key, self::FONTS, true) || $ext === '') {
                throw new DomainError('bad_font', 'Upload a TrueType (.ttf) or OpenType (.otf) font file.');
            }
            @mkdir("$dir/fonts", 0700, true);
            @unlink("$dir/fonts/$key." . ($ext === 'ttf' ? 'otf' : 'ttf'));
            $path = "$dir/fonts/$key.$ext";
        } else {
            if (!in_array($slot, self::artworkNames(), true)) {
                throw new DomainError('bad_slot', 'Unknown artwork file.');
            }
            $info = @getimagesizefromstring($data);
            $want = ['png' => IMAGETYPE_PNG, 'jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'webp' => IMAGETYPE_WEBP][pathinfo($slot, PATHINFO_EXTENSION)];
            if ($info === false || $info[2] !== $want || $info[0] > 6000 || $info[1] > 6000) {
                throw new DomainError('bad_image', "$slot must be a " . strtoupper(pathinfo($slot, PATHINFO_EXTENSION)) . ' image no larger than 6000 pixels on a side.');
            }
            $path = "$dir/$slot";
        }
        if (file_put_contents($path, $data, LOCK_EX) === false) {
            throw new DomainError('storage_failed', 'The file could not be saved on the server.');
        }
        // Drafts drawn with placeholders are drawn again with the new artwork.
        Db::exec("UPDATE lms_certificates SET generated_at = NULL WHERE status IN ('draft','approved') AND source = 'lms'");
        Audit::log(self::uid(), 'certificate.asset', 'certificate', mb_substr($slot, 0, 40));
        Flash::add('ok', 'Uploaded. Draft certificates will be drawn again.');
        return Response::redirect('/staff/certificates/templates');
    }

    public static function approveTemplate(Request $r, array $p): Response
    {
        $t = Db::one('SELECT id, track_id FROM lms_certificate_templates WHERE id = ?', [(int) $p[0]]);
        if ($t === null) {
            return Response::notFound();
        }
        Db::tx(static function () use ($t): void {
            Db::exec('UPDATE lms_certificate_templates SET is_active = 0 WHERE track_id = ?', [$t['track_id']]);
            Db::exec('UPDATE lms_certificate_templates SET is_active = 1, approved_at = COALESCE(approved_at, ?), approved_by = COALESCE(approved_by, ?) WHERE id = ?', [Db::now(), self::uid(), $t['id']]);
            Audit::log(self::uid(), 'certificate.template_approve', 'certificate_template', (int) $t['id']);
        });
        Flash::add('ok', 'Template approved and in use.');
        return Response::redirect('/staff/certificates/templates');
    }

    public static function legacyImport(Request $r): Response
    {
        $csv = $r->upload('file', 500_000) ?? throw new DomainError('no_file', 'Choose the CSV file.');
        $res = LegacyCertificates::import($csv, self::uid());
        Flash::add('ok', "{$res['added']} certificate(s) loaded." . ($res['skipped'] ? ' Skipped: ' . implode('; ', array_slice($res['skipped'], 0, 8)) : ''));
        return Response::redirect('/staff/certificates/templates');
    }

    public static function settings(Request $r): Response
    {
        $values = [];
        foreach (array_keys(Settings::KEYS) as $k) {
            $values[$k] = Settings::get($k);
        }
        return Response::html(View::page('staff/settings', ['values' => $values], 'Settings', 'staff'));
    }

    public static function saveSettings(Request $r): Response
    {
        foreach (array_keys(Settings::KEYS) as $k) {
            Settings::set($k, $r->str($k), self::uid());
        }
        Flash::add('ok', 'Settings saved.');
        return Response::redirect('/staff/settings');
    }

    public static function audit(Request $r): Response
    {
        $before = $r->int('before');
        $rows = Db::all(
            "SELECT a.*, COALESCE(NULLIF(u.full_name, ''), u.email) AS actor FROM lms_audit_log a LEFT JOIN lms_users u ON u.id = a.actor_id"
            . ($before > 0 ? ' WHERE a.id < ' . $before : '') . ' ORDER BY a.id DESC LIMIT 100'
        );
        return Response::html(View::page('staff/audit', ['rows' => $rows], 'Audit log', 'staff'));
    }

    public static function analytics(Request $r): Response
    {
        $cohorts = Db::all(
            "SELECT c.id, c.name, c.status,
              (SELECT COUNT(*) FROM lms_enrollments e WHERE e.cohort_id = c.id AND e.status IN ('invited','active','completed','not_completed')) AS seats,
              (SELECT COUNT(*) FROM lms_enrollments e WHERE e.cohort_id = c.id AND e.onboarding_done_at IS NOT NULL) AS onboarded,
              (SELECT COUNT(*) FROM lms_enrollments e WHERE e.cohort_id = c.id AND e.status = 'completed') AS completed,
              (SELECT COUNT(*) FROM lms_enrollments e WHERE e.cohort_id = c.id AND e.status = 'withdrawn') AS withdrawn,
              (SELECT COUNT(*) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id JOIN lms_enrollments e ON e.id = p.enrollment_id WHERE e.cohort_id = c.id AND i.tier = 'core' AND i.kind <> 'capstone') AS items,
              (SELECT COUNT(*) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id JOIN lms_enrollments e ON e.id = p.enrollment_id WHERE e.cohort_id = c.id AND i.tier = 'core' AND i.kind <> 'capstone' AND p.status = 'completed') AS done,
              (SELECT COUNT(*) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id JOIN lms_enrollments e ON e.id = p.enrollment_id WHERE e.cohort_id = c.id AND i.kind = 'quiz') AS quizzes,
              (SELECT COUNT(*) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id JOIN lms_enrollments e ON e.id = p.enrollment_id WHERE e.cohort_id = c.id AND i.kind = 'quiz' AND p.status = 'completed') AS quizzes_done,
              (SELECT COUNT(*) FROM lms_extension_requests x JOIN lms_enrollments e ON e.id = x.enrollment_id WHERE e.cohort_id = c.id AND x.status = 'approved') AS extensions
             FROM lms_cohorts c ORDER BY c.starts_on DESC LIMIT 20"
        );
        return Response::html(View::page('staff/analytics', [
            'cohorts' => $cohorts,
            'verifications' => (int) Db::val('SELECT COALESCE(SUM(verify_count), 0) FROM lms_certificates'),
            'helpCount' => (int) Db::val('SELECT COUNT(*) FROM lms_help_requests'),
            'faqYes' => (int) Db::val("SELECT COUNT(*) FROM lms_faq_events WHERE event = 'helpful'"),
            'faqNo' => (int) Db::val("SELECT COUNT(*) FROM lms_faq_events WHERE event = 'not_helpful'"),
        ], 'Numbers', 'staff'));
    }
}
