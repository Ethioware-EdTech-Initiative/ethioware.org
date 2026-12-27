<?php
declare(strict_types=1);

namespace Lms;

/** An incoming request, built from PHP globals in production and from arrays in tests. */
final class Request
{
    /**
     * @param array<string,string> $query
     * @param array<string,mixed> $form
     * @param array<string,string> $cookies
     * @param array<string,string> $headers lower-case names
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $form = [],
        public readonly array $cookies = [],
        public readonly array $headers = [],
        public readonly string $ip = '0.0.0.0',
        public readonly string $body = '',
        /** @var array<string,array<string,mixed>> uploaded files as in $_FILES (tests may pass 'content' instead of 'tmp_name') */
        public readonly array $files = [],
    ) {
    }

    public static function capture(): self
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $path === '' ? '/' : $path,
            $_GET, $_POST, $_COOKIE, $headers,
            (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            (string) file_get_contents('php://input'),
            $_FILES
        );
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function isJson(): bool
    {
        return str_contains($this->header('content-type'), 'application/json');
    }

    public function wantsJson(): bool
    {
        return $this->isJson() || str_contains($this->header('accept'), 'application/json');
    }

    /** @return array<string,mixed> */
    public function input(): array
    {
        if ($this->isJson()) {
            $d = json_decode($this->body, true);
            return is_array($d) ? $d : [];
        }
        return $this->form;
    }

    public function str(string $key, string $default = ''): string
    {
        $v = $this->input()[$key] ?? $this->query[$key] ?? $default;
        return is_scalar($v) ? trim((string) $v) : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->input()[$key] ?? $this->query[$key] ?? $default;
        return is_numeric($v) ? (int) $v : $default;
    }

    /** A form field sent as name[key]=value pairs; non-scalar values are dropped. @return array<int|string,string> */
    public function map(string $key): array
    {
        $v = $this->input()[$key] ?? [];
        $out = [];
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                if (is_scalar($x)) {
                    $out[$k] = trim((string) $x);
                }
            }
        }
        return $out;
    }

    /** Contents of an uploaded file, or null when none was sent. Throws a plain-language error for failed uploads. */
    public function upload(string $key, int $maxBytes): ?string
    {
        $f = $this->files[$key] ?? null;
        if ($f === null || (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        $err = (int) ($f['error'] ?? 0);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new DomainError('upload_too_big', 'That file is larger than this server accepts. Make it smaller (for a Khan report: one class and one date range) and try again.');
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new DomainError('upload_failed', 'The upload did not complete. Please try again.');
        }
        if (isset($f['content'])) {
            $data = (string) $f['content'];
        } else {
            $tmp = (string) ($f['tmp_name'] ?? '');
            if (!is_uploaded_file($tmp)) {
                throw new DomainError('upload_failed', 'The upload did not complete. Please try again.');
            }
            $data = (string) file_get_contents($tmp, false, null, 0, $maxBytes + 1);
        }
        if (strlen($data) > $maxBytes) {
            throw new DomainError('upload_too_big', 'That file is larger than ' . intdiv($maxBytes, 1_000_000) . ' MB.');
        }
        return $data;
    }

    public function cookie(string $name): string
    {
        return $this->cookies[$name] ?? '';
    }
}
