<?php
declare(strict_types=1);

namespace Lms;

/** Small user uploads (chat attachments, capstone slides): type sniffed from the bytes, random ids, outside the docroot. */
final class Uploads
{
    public const CHAT_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
    public const CHAT_MAX = 5_000_000;

    /** @param array<string,string> $allowed mime => extension @return string file id */
    public static function store(int $userId, string $purpose, string $originalName, string $bytes, array $allowed): string
    {
        if ($bytes === '') {
            throw new DomainError('empty_file', 'That file is empty.');
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!isset($allowed[$mime])) {
            throw new DomainError('bad_type', 'That kind of file is not accepted. Use ' . implode(', ', array_unique(array_values($allowed))) . '.');
        }
        $id = bin2hex(random_bytes(16));
        $name = trim((string) preg_replace('/[^\p{L}\p{N} ._-]+/u', '_', basename(str_replace('\\', '/', $originalName))), ' .');
        $name = $name === '' ? 'file.' . $allowed[$mime] : mb_substr($name, -140);
        Storage::put('files', $id, $bytes);
        Db::insert('lms_files', [
            'id' => $id, 'owner_user_id' => $userId, 'purpose' => $purpose, 'filename' => $name, 'mime' => $mime,
            'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'created_at' => Db::now(),
        ]);
        return $id;
    }

    /** Serves a stored file. The caller must already have checked that this person may see it. */
    public static function response(string $id): Response
    {
        $f = preg_match('/^[a-f0-9]{32}$/', $id) ? Db::one('SELECT * FROM lms_files WHERE id = ? AND removed_at IS NULL', [$id]) : null;
        $data = $f === null ? null : Storage::get('files', $id);
        if ($data === null) {
            return Response::notFound();
        }
        $inline = str_starts_with((string) $f['mime'], 'image/');
        $name = (string) preg_replace('/[^A-Za-z0-9._ -]/', '_', (string) $f['filename']);
        return new Response(200, $data, [
            'Content-Type' => (string) $f['mime'],
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"',
            'Content-Length' => (string) strlen($data),
        ]);
    }

    public static function remove(string $id): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $id)) {
            Db::exec('UPDATE lms_files SET removed_at = ? WHERE id = ?', [Db::now(), $id]);
            @unlink(Storage::path('files', $id));
        }
    }
}
