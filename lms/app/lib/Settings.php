<?php
declare(strict_types=1);

namespace Lms;

/** The few settings staff can change without a developer. */
final class Settings
{
    public const KEYS = [
        'program_lead_name' => ['label' => 'Program Lead name (shown in answers)', 'max' => 80, 'url' => false],
        'status_banner' => ['label' => 'Notice shown at the top of every page (leave empty for none)', 'max' => 300, 'url' => false],
        'meeting_link' => ['label' => 'Standing meeting link for catch-ups', 'max' => 500, 'url' => true],
        'trustpilot_url' => ['label' => 'Review link sent to graduates (leave empty to send none)', 'max' => 500, 'url' => true],
    ];

    public static function get(string $k): string
    {
        return (string) (Db::val('SELECT v FROM lms_settings WHERE k = ?', [$k]) ?? '');
    }

    public static function set(string $k, string $v, int $actorId): void
    {
        $def = self::KEYS[$k] ?? throw new DomainError('bad_setting', 'Unknown setting.');
        $v = trim($v);
        if (mb_strlen($v) > $def['max']) {
            throw new DomainError('too_long', $def['label'] . ': keep it under ' . $def['max'] . ' characters.');
        }
        if ($v !== '' && $def['url'] && !preg_match('#^https://[^\s]+$#', $v)) {
            throw new DomainError('bad_url', $def['label'] . ': paste the full link, starting with https://');
        }
        if ($v === self::get($k)) {
            return;
        }
        Db::upsert('lms_settings', ['k' => $k, 'v' => $v, 'updated_by' => $actorId, 'updated_at' => Db::now()], ['k']);
        Audit::log($actorId, 'settings.set', 'setting', $k);
    }
}
