<?php
declare(strict_types=1);

namespace Lms;

final class Audit
{
    /** @param array<string,mixed> $detail */
    public static function log(?int $actorId, string $action, string $entity, string|int $entityId, array $detail = []): void
    {
        Db::insert('lms_audit_log', [
            'actor_id' => $actorId,
            'action' => $action,
            'entity' => $entity,
            'entity_id' => (string) $entityId,
            'detail_json' => $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'created_at' => Db::now(),
        ]);
    }
}
