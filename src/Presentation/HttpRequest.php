<?php

declare(strict_types=1);

namespace App\Presentation;

final readonly class HttpRequest
{
    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers lowercase keys
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $headers = [],
        public string $rawBody = '',
    ) {}

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';

        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $query[$k] = (string) $v;
            }
        }

        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (is_string($k) && str_starts_with($k, 'HTTP_') && is_scalar($v)) {
                $name = strtolower(str_replace('_', '-', substr($k, 5)));
                $headers[$name] = (string) $v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE']) && is_scalar($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        if (!isset($headers['authorization'])) {
            if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && is_scalar($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
                $headers['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
            }
        }

        $raw = file_get_contents('php://input');
        return new self($method, $path, $query, $headers, $raw !== false ? $raw : '');
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
