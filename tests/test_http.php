<?php

declare(strict_types=1);

use HaS3Sleep\Config;
use HaS3Sleep\Http;
use HaS3Sleep\Request;
use HaS3Sleep\State;
use HaS3Sleep\Unraid;

class HttpFakeRequest extends Request
{
    /** @var list<array{source: string, force: bool}> */
    public array $submitted = [];

    /** @var array{ok: bool, request_id: string, pid: int, reason: string, message: string} */
    public array $response = [
        'ok' => true,
        'request_id' => 'req-http',
        'pid' => 4242,
        'reason' => '',
        'message' => 'Sleep request accepted.',
    ];

    public function __construct()
    {
    }

    public function submit(string $source, bool $force = false, bool $dryRun = false, bool $skipSuspend = false): array
    {
        $this->submitted[] = ['source' => $source, 'force' => $force];

        return $this->response;
    }
}

class HttpFakeUnraid extends Unraid
{
    public string $state = 'STARTED';

    public function __construct()
    {
    }

    public function arrayState(): string
    {
        return $this->state;
    }
}

/**
 * @return array{0: Http, 1: HttpFakeRequest, 2: State, 3: HttpFakeUnraid}
 */
function httpFixture(array $config = [], string $token = 'test-token', ?HttpFakeUnraid $unraid = null): array
{
    resetRuntimeFiles();

    $config = new Config(array_replace([
        'HTTP_ENABLED' => 'yes',
        'HTTP_PORT' => '8765',
        'HTTP_BIND' => '127.0.0.1',
        'HTTP_ALLOWLIST' => '',
    ], $config));

    Config::saveSecrets(['HTTP_TOKEN' => $token]);

    $state = new State();
    $request = new HttpFakeRequest();
    $unraid ??= new HttpFakeUnraid();

    return [new Http($config, $state, quietLogger(), $request, $unraid), $request, $state, $unraid];
}

/**
 * @param array{status: int, headers: array<string, string>, body: string} $response
 * @return array<string, mixed>
 */
function httpJson(array $response): array
{
    $decoded = json_decode($response['body'], true);

    assertTrue(is_array($decoded), 'response body must be JSON: ' . $response['body']);

    return $decoded;
}

const HTTP_AUTH = ['authorization' => 'Bearer test-token'];

test('http: GET /status returns the published state and topics', function (): void {
    [$http, , $state] = httpFixture();
    $state->patch(['stage' => 'idle', 'array_state' => 'STARTED']);

    $response = $http->handle('GET', '/status', '127.0.0.1', HTTP_AUTH);
    $json = httpJson($response);

    assertSame(200, $response['status']);
    assertSame('application/json; charset=utf-8', $response['headers']['Content-Type']);
    assertSame('no-store', $response['headers']['Cache-Control']);
    assertSame(true, $json['ok']);
    assertSame('ha-s3-sleep', $json['service']);
    assertSame('unraid-test', $json['hostname']);
    assertSame('unraid/unraid-test/sleep/set', $json['topics']['command']);
    assertSame('idle', $json['state']['stage']);
});

test('http: /status refreshes the array state from Unraid', function (): void {
    [$http, , $state, $unraid] = httpFixture();
    $unraid->state = 'STOPPED';

    $response = $http->handle('GET', '/status', '127.0.0.1', HTTP_AUTH);

    assertSame(200, $response['status']);
    assertSame('STOPPED', $state->read()['array_state']);
});

test('http: missing, malformed and wrong tokens are rejected', function (): void {
    [$http, $request] = httpFixture();

    $missing = $http->handle('GET', '/status', '127.0.0.1');
    assertSame(401, $missing['status']);
    assertSame('Bearer realm="ha-s3-sleep"', $missing['headers']['WWW-Authenticate']);
    assertSame('a bearer token is required', httpJson($missing)['error']);

    $malformed = $http->handle('GET', '/status', '127.0.0.1', ['authorization' => 'Basic abc']);
    assertSame(401, $malformed['status']);

    $wrong = $http->handle('GET', '/status', '127.0.0.1', ['authorization' => 'Bearer nope']);
    assertSame(401, $wrong['status']);
    assertSame('invalid token', httpJson($wrong)['error']);

    assertSame([], $request->submitted);
});

test('http: X-Token is accepted as an alternative', function (): void {
    [$http] = httpFixture();

    $response = $http->handle('GET', '/status', '127.0.0.1', ['x-token' => 'test-token']);

    assertSame(200, $response['status']);
});

test('http: an enabled API without a token fails closed', function (): void {
    resetRuntimeFiles();
    $config = new Config(['HTTP_ENABLED' => 'yes']);
    $http = new Http($config, new State(), quietLogger(), new HttpFakeRequest(), new HttpFakeUnraid());

    $response = $http->handle('GET', '/status', '127.0.0.1', ['authorization' => 'Bearer anything']);

    assertSame(503, $response['status']);
    assertContains('token is not configured', httpJson($response)['error']);
});

test('http: the allowlist runs before authentication', function (): void {
    [$http, $request] = httpFixture(['HTTP_ALLOWLIST' => '192.168.1.0/24, 10.0.0.5, 2001:db8::/32']);

    assertSame(403, $http->handle('GET', '/status', '192.168.2.10', HTTP_AUTH)['status']);
    assertSame(403, $http->handle('GET', '/status', '192.168.2.10')['status'], 'no token leak outside the allowlist');
    assertSame(200, $http->handle('GET', '/status', '192.168.1.42', HTTP_AUTH)['status']);
    assertSame(200, $http->handle('GET', '/status', '10.0.0.5', HTTP_AUTH)['status']);
    assertSame(200, $http->handle('GET', '/status', '::ffff:192.168.1.7', HTTP_AUTH)['status']);
    assertSame(200, $http->handle('GET', '/status', '2001:db8::1', HTTP_AUTH)['status']);
    assertSame(403, $http->handle('POST', '/sleep', '8.8.8.8', HTTP_AUTH)['status']);
    assertSame([], $request->submitted);
});

test('http: CIDR matching handles exact IPs, v4 and v6 ranges', function (): void {
    assertTrue(Http::ipMatches('192.168.1.5', '192.168.1.5'));
    assertFalse(Http::ipMatches('192.168.1.6', '192.168.1.5'));
    assertTrue(Http::ipMatches('192.168.1.255', '192.168.1.0/24'));
    assertFalse(Http::ipMatches('192.168.2.1', '192.168.1.0/24'));
    assertTrue(Http::ipMatches('10.0.0.1', '10.0.0.0/8'));
    assertTrue(Http::ipMatches('172.16.5.4', '172.16.0.0/12'));
    assertFalse(Http::ipMatches('172.32.0.1', '172.16.0.0/12'));
    assertTrue(Http::ipMatches('2001:db8::5', '2001:db8::/32'));
    assertFalse(Http::ipMatches('2001:db9::5', '2001:db8::/32'));
    assertFalse(Http::ipMatches('192.168.1.1', '192.168.1.0/33'));
    assertFalse(Http::ipMatches('not-an-ip', '192.168.1.0/24'));
});

test('http: POST /sleep accepts the request before suspending', function (): void {
    [$http, $request] = httpFixture();

    $response = $http->handle('POST', '/sleep', '127.0.0.1', HTTP_AUTH, '');
    $json = httpJson($response);

    assertSame(202, $response['status']);
    assertSame(true, $json['ok']);
    assertSame('req-http', $json['request_id']);
    assertSame(false, $json['force']);
    assertSame([['source' => 'http', 'force' => false]], $request->submitted);
});

test('http: force is honoured from the query string or a JSON body', function (): void {
    [$http, $request] = httpFixture();

    assertSame(202, $http->handle('POST', '/sleep?force=1', '127.0.0.1', HTTP_AUTH)['status']);
    assertSame(202, $http->handle('POST', '/sleep', '127.0.0.1', HTTP_AUTH, '{"force":true}')['status']);

    assertSame([
        ['source' => 'http', 'force' => true],
        ['source' => 'http', 'force' => true],
    ], $request->submitted);
});

test('http: busy and disabled responses map to useful status codes', function (): void {
    [$http, $request] = httpFixture();

    $request->response = ['ok' => false, 'request_id' => '', 'pid' => 10, 'reason' => 'busy', 'message' => 'Already running.'];
    $busy = $http->handle('POST', '/sleep', '127.0.0.1', HTTP_AUTH);
    assertSame(409, $busy['status']);
    assertSame('busy', httpJson($busy)['reason']);

    $request->response = ['ok' => false, 'request_id' => '', 'pid' => 0, 'reason' => 'service-disabled', 'message' => 'Disabled.'];
    assertSame(503, $http->handle('POST', '/sleep', '127.0.0.1', HTTP_AUTH)['status']);

    $request->response = ['ok' => false, 'request_id' => '', 'pid' => 0, 'reason' => 'spawn-failed', 'message' => 'No cli.'];
    assertSame(500, $http->handle('POST', '/sleep', '127.0.0.1', HTTP_AUTH)['status']);
});

test('http: wrong methods, unknown routes and oversized bodies are refused', function (): void {
    [$http, $request] = httpFixture();

    $getSleep = $http->handle('GET', '/sleep', '127.0.0.1', HTTP_AUTH);
    assertSame(405, $getSleep['status']);
    assertSame('POST', $getSleep['headers']['Allow']);

    $postStatus = $http->handle('POST', '/status', '127.0.0.1', HTTP_AUTH);
    assertSame(405, $postStatus['status']);
    assertSame('GET', $postStatus['headers']['Allow']);

    assertSame(404, $http->handle('GET', '/unknown', '127.0.0.1', HTTP_AUTH)['status']);
    assertSame(413, $http->handle('POST', '/sleep', '127.0.0.1', HTTP_AUTH, str_repeat('x', 5000))['status']);
    assertSame([], $request->submitted);
});

test('http: serverAddress brackets IPv6 literals', function (): void {
    assertSame('127.0.0.1:8765', Http::serverAddress(new Config(['HTTP_BIND' => '127.0.0.1', 'HTTP_PORT' => '8765'])));
    assertSame('[::1]:9000', Http::serverAddress(new Config(['HTTP_BIND' => '::1', 'HTTP_PORT' => '9000'])));
    assertSame('0.0.0.0:8765', Http::serverAddress(new Config(['HTTP_BIND' => '0.0.0.0'])));
    assertSame('[::]:8765', Http::serverAddress(new Config(['HTTP_BIND' => '::'])));
});

test('config: the HTTP token is generated once and other secrets survive', function (): void {
    resetRuntimeFiles();
    Config::saveSecrets(['MQTT_PASSWORD' => 'broker-pass']);

    $token = Config::ensureHttpToken();

    assertSame(64, strlen($token));
    assertTrue(ctype_xdigit($token));
    assertSame($token, Config::ensureHttpToken());
    assertSame($token, (new Config())->secret('HTTP_TOKEN'));
    assertSame('broker-pass', (new Config())->secret('MQTT_PASSWORD'));

    $rotated = Config::ensureHttpToken();
    assertSame($token, $rotated);

    resetRuntimeFiles();
});
