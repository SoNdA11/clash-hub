<?php
declare(strict_types=1);

namespace App\Core;

final class Request
{
    private ?array $json = null;
    public array $params = [];

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        private readonly array $server
    ) {
    }

    public static function fromGlobals(): self
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        return new self(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), rtrim($path, '/') ?: '/', $_GET, $_SERVER);
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return $this->server[$key] ?? null;
    }

    public function ip(): string
    {
        return $this->server['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /** Decoded JSON body (max 256 KB). */
    public function body(): array
    {
        if ($this->json === null) {
            $raw = file_get_contents('php://input', false, null, 0, 262144) ?: '';
            if ($raw === '') {
                $this->json = [];
            } else {
                $data = json_decode($raw, true);
                if (!is_array($data)) {
                    throw new HttpException(400, 'Invalid JSON body.');
                }
                $this->json = $data;
            }
        }
        return $this->json;
    }

    /** An uploaded file from a multipart request, or null if the field is absent. */
    public function file(string $name): ?array
    {
        $f = $_FILES[$name] ?? null;
        return is_array($f) && is_string($f['tmp_name'] ?? null) ? $f : null;
    }

    public function param(string $name): int
    {
        return (int) ($this->params[$name] ?? 0);
    }
}
