<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * The optional HTTP transport.
 *
 * Only two routes exist: POST /sleep and GET /status. Authentication is a
 * bearer token (or X-Token) compared in constant time, optionally preceded by
 * an IP allowlist. Every response is JSON and the sleep route answers before
 * the detached sequence process can suspend the host.
 */
class Http
{
    public function __construct(
        private Config $config,
        private State $state,
        private Logger $logger,
        private Request $request,
        private ?Unraid $unraid = null,
    ) {
    }

    /**
     * @param array<string, string> $headers lowercase header names
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function handle(string $method, string $uri, string $remote, array $headers = [], string $body = ''): array
    {
        $method = strtoupper(trim($method));
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) ? rtrim($path, '/') : '';

        if ($path === '') {
            $path = '/';
        }

        if ($path !== '/sleep' && $path !== '/status') {
            return $this->json(404, ['ok' => false, 'error' => 'not found']);
        }

        if (!$this->addressAllowed($remote)) {
            $this->logger->warn('Rejected an HTTP request from an address outside the allowlist', [
                'remote' => substr($remote, 0, 64),
                'path' => $path,
            ]);

            return $this->json(403, ['ok' => false, 'error' => 'source address is not allowed']);
        }

        $authorization = $this->authorize($headers);

        if (!$authorization['ok']) {
            if ($authorization['status'] === 401) {
                $this->logger->warn('Rejected an unauthenticated HTTP request', [
                    'remote' => substr($remote, 0, 64),
                    'path' => $path,
                    'reason' => $authorization['error'],
                ]);
            }

            $response = $this->json($authorization['status'], ['ok' => false, 'error' => $authorization['error']]);

            if ($authorization['status'] === 401) {
                $response['headers']['WWW-Authenticate'] = 'Bearer realm="ha-s3-sleep"';
            }

            return $response;
        }

        if ($path === '/sleep') {
            if ($method !== 'POST') {
                $response = $this->json(405, ['ok' => false, 'error' => 'use POST /sleep']);
                $response['headers']['Allow'] = 'POST';

                return $response;
            }

            if (strlen($body) > 4096) {
                return $this->json(413, ['ok' => false, 'error' => 'request body is too large']);
            }

            return $this->sleep($uri, $body);
        }

        if ($method !== 'GET') {
            $response = $this->json(405, ['ok' => false, 'error' => 'use GET /status']);
            $response['headers']['Allow'] = 'GET';

            return $response;
        }

        return $this->status();
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function sleep(string $uri, string $body): array
    {
        $force = $this->forceRequested($uri, $body);
        $result = $this->request->submit('http', $force);

        if ($result['ok']) {
            $this->logger->info('HTTP sleep request accepted', [
                'request_id' => $result['request_id'],
                'pid' => $result['pid'],
                'force' => $force,
            ]);

            return $this->json(202, [
                'ok' => true,
                'request_id' => $result['request_id'],
                'message' => $result['message'],
                'force' => $force,
            ]);
        }

        $status = match ($result['reason']) {
            'busy' => 409,
            'service-disabled' => 503,
            'spawn-failed' => 500,
            default => 500,
        };

        return $this->json($status, [
            'ok' => false,
            'reason' => $result['reason'],
            'error' => $result['message'],
        ]);
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function status(): array
    {
        if ($this->unraid !== null) {
            $arrayState = $this->unraid->arrayState();
            $current = $this->state->read();

            if (($current['array_state'] ?? '') !== $arrayState) {
                $this->state->patch(['array_state' => $arrayState]);
            }
        }

        $prefix = $this->config->mqttPrefix();

        return $this->json(200, [
            'ok' => true,
            'service' => 'ha-s3-sleep',
            'version' => Version::VERSION,
            'hostname' => Config::hostname(),
            'topics' => [
                'command' => $prefix . '/sleep/set',
                'state' => $prefix . '/state',
                'availability' => $prefix . '/availability',
                'macs' => $prefix . '/macs',
                'discovery' => $this->config->discoveryPrefix(),
            ],
            'state' => $this->state->read(),
        ]);
    }

    /**
     * The allowlist is checked before the token so a scanning host learns
     * nothing about whether a token exists.
     *
     * @return array{ok: bool, status: int, error: string}
     */
    private function authorize(array $headers): array
    {
        $expected = $this->config->secret('HTTP_TOKEN');

        if ($expected === '') {
            return ['ok' => false, 'status' => 503, 'error' => 'the HTTP token is not configured'];
        }

        $provided = $this->tokenFromHeaders($headers);

        if ($provided === '') {
            return ['ok' => false, 'status' => 401, 'error' => 'a bearer token is required'];
        }

        if (!hash_equals($expected, $provided)) {
            return ['ok' => false, 'status' => 401, 'error' => 'invalid token'];
        }

        return ['ok' => true, 'status' => 200, 'error' => ''];
    }

    /**
     * @param array<string, string> $headers
     */
    private function tokenFromHeaders(array $headers): string
    {
        $authorization = trim((string) ($headers['authorization'] ?? ''));

        if ($authorization !== '' && preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches) === 1) {
            return trim($matches[1]);
        }

        return trim((string) ($headers['x-token'] ?? ''));
    }

    private function addressAllowed(string $remote): bool
    {
        $allowlist = trim($this->config->get('HTTP_ALLOWLIST'));

        if ($allowlist === '') {
            return true;
        }

        $remote = strtolower(trim($remote));

        // Dual-stack sockets report IPv4 peers as IPv4-mapped IPv6 addresses.
        if (str_starts_with($remote, '::ffff:') && filter_var(substr($remote, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $remote = substr($remote, 7);
        }

        foreach (preg_split('/[\s,]+/', $allowlist) ?: [] as $entry) {
            $entry = trim($entry);

            if ($entry !== '' && self::ipMatches($remote, $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compare an address against an exact IP or a CIDR range.
     */
    public static function ipMatches(string $ip, string $range): bool
    {
        if (!str_contains($range, '/')) {
            return filter_var($ip, FILTER_VALIDATE_IP) !== false
                && filter_var($range, FILTER_VALIDATE_IP) !== false
                && inet_pton($ip) === inet_pton($range);
        }

        [$subnet, $bits] = explode('/', $range, 2);

        if (filter_var($ip, FILTER_VALIDATE_IP) === false || filter_var($subnet, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $packedIp = inet_pton($ip);
        $packedSubnet = inet_pton($subnet);

        if ($packedIp === false || $packedSubnet === false || strlen($packedIp) !== strlen($packedSubnet)) {
            return false;
        }

        $maxBits = strlen($packedIp) * 8;
        $bits = (int) $bits;

        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $wholeBytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if ($wholeBytes > 0 && substr($packedIp, 0, $wholeBytes) !== substr($packedSubnet, 0, $wholeBytes)) {
            return false;
        }

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remainder)) & 0xff;

        return (ord($packedIp[$wholeBytes]) & $mask) === (ord($packedSubnet[$wholeBytes]) & $mask);
    }

    private function forceRequested(string $uri, string $body): bool
    {
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        if (truthy($query['force'] ?? '')) {
            return true;
        }

        if (trim($body) === '') {
            return false;
        }

        $json = json_decode($body, true);

        return is_array($json) && truthy($json['force'] ?? '');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function json(int $status, array $payload): array
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'status' => $status,
            'headers' => [
                'Content-Type' => 'application/json; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
            'body' => $body === false ? '{"ok":false,"error":"cannot encode response"}' : $body,
        ];
    }

    /**
     * The address php -S should bind to. IPv6 literals need brackets.
     */
    public static function serverAddress(Config $config): string
    {
        $bind = trim($config->get('HTTP_BIND')) ?: '127.0.0.1';
        $port = $config->int('HTTP_PORT');

        if (str_contains($bind, ':') && !str_starts_with($bind, '[')) {
            return '[' . $bind . ']:' . $port;
        }

        return $bind . ':' . $port;
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: array<string, string>, 4: string}
     */
    public static function fromGlobals(): array
    {
        $headers = [];

        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }

            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            }
        }

        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (isset($_SERVER[$key]) && is_string($_SERVER[$key])) {
                $headers[$name] = $_SERVER[$key];
            }
        }

        return [
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            (string) ($_SERVER['REQUEST_URI'] ?? '/'),
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            $headers,
            (string) file_get_contents('php://input'),
        ];
    }
}
