<?php
declare(strict_types=1);

/**
 * Shared helpers for the HTTP test suites. Each suite runs against a live instance:
 *   ADMIN_USER=... ADMIN_PASS=... php tests/<suite>.php [base-url]
 *   php tests/<suite>.php <base-url> <admin-username> <admin-password>
 * Suites create real data (users, invites, guests). Run them against a disposable database.
 */

// Admin credentials come from the command line or the environment, never from the code.
[$_, $base, $adminUser, $adminPass] = $argv + [null, getenv('BASE_URL') ?: 'http://localhost:8080', getenv('ADMIN_USER') ?: null, getenv('ADMIN_PASS') ?: null];
if (!$adminUser || !$adminPass) {
    fwrite(STDERR, "Set ADMIN_USER and ADMIN_PASS (a local test admin), or pass them as arguments.\n");
    exit(2);
}
$base = rtrim((string) $base, '/');
$suffix = substr(bin2hex(random_bytes(3)), 0, 6);

final class Client
{
    private string $jar;
    public string $csrf = '';

    public function __construct(public string $base)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'ch');
        $this->csrf = $this->call('GET', '/api/auth/session')[1]['csrf'] ?? '';
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    /**
     * @param array|string|null $body  array = JSON-encoded, string = sent as-is
     * @param string[] $headers extra request headers ("Name: value")
     * @return array{0:int,1:array,2:array<string,string>} status, decoded JSON, response headers (lower-cased names)
     */
    public function call(string $method, string $path, array|string|null $body = null, bool $withCsrf = true, array $headers = []): array
    {
        return self::finish($this->handle($method, $path, $body, $withCsrf, $headers), $this);
    }

    /** Builds a curl handle without running it (for curl_multi concurrency tests). */
    public function handle(string $method, string $path, array|string|null $body = null, bool $withCsrf = true, array $headers = []): CurlHandle
    {
        $ch = curl_init($this->base . $path);
        $headers[] = 'Accept: application/json';
        $multipart = is_array($body) && array_filter($body, fn ($v) => $v instanceof CURLFile);
        if ($multipart) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body); // curl sets the multipart Content-Type
        } elseif ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
        }
        if ($withCsrf && $method !== 'GET') {
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$responseHeaders) {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($k))][] = trim($v);
                }
                return strlen($line);
            },
        ]);
        // Kept on the handle so finish() can read them after curl_multi runs it.
        $this->pendingHeaders[spl_object_id($ch)] = &$responseHeaders;
        return $ch;
    }

    /** @var array<int, array> */
    private array $pendingHeaders = [];

    /** Reads a handle's result (after curl_exec or curl_multi). */
    public static function finish(CurlHandle $ch, Client $client, ?string $raw = null): array
    {
        $raw ??= (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $id = spl_object_id($ch);
        $headers = array_map(fn ($v) => implode(', ', $v), $client->pendingHeaders[$id] ?? []);
        unset($client->pendingHeaders[$id]);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $data = ['_raw' => $raw];
        }
        if (isset($data['csrf'])) {
            $client->csrf = $data['csrf'];
        }
        return [$status, $data, $headers];
    }

    /** Multipart upload of raw bytes as a file field. */
    public function upload(string $path, string $field, string $bytes, string $filename, string $mime, bool $withCsrf = true): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, $bytes);
        try {
            return $this->call('POST', $path, [$field => new CURLFile($tmp, $mime, $filename)], $withCsrf);
        } finally {
            @unlink($tmp);
        }
    }

    public function login(string $user, string $pass): array
    {
        return $this->call('POST', '/api/auth/login', ['username' => $user, 'password' => $pass]);
    }

    /** Raw cookie value from the jar (e.g. to compare session ids). */
    public function cookie(string $name): ?string
    {
        foreach (file($this->jar) ?: [] as $line) {
            $parts = explode("\t", trim($line));
            if (count($parts) === 7 && $parts[5] === $name) {
                return $parts[6];
            }
        }
        return null;
    }
}

/**
 * Runs several prepared requests at the same moment (true parallelism, not sequential).
 * @param array<int, array{0:Client,1:CurlHandle}> $requests
 * @return array<int, array{0:int,1:array,2:array}>
 */
function parallel(array $requests): array
{
    $mh = curl_multi_init();
    foreach ($requests as [, $ch]) {
        curl_multi_add_handle($mh, $ch);
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh);
        }
    } while ($running && $status === CURLM_OK);
    $out = [];
    foreach ($requests as $i => [$client, $ch]) {
        $out[$i] = Client::finish($ch, $client, (string) curl_multi_getcontent($ch));
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);
    return $out;
}

$passed = 0;
$failed = 0;

function section(string $name): void
{
    echo "$name\n";
}

function check(string $name, bool $cond, mixed $info = null): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  \033[32m✓\033[0m $name\n";
    } else {
        $failed++;
        echo "  \033[31m✗ $name\033[0m\n" . ($info !== null ? '    ' . json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n" : '');
    }
}

function finish(): never
{
    global $passed, $failed;
    echo "\n$passed passed, $failed failed\n";
    exit($failed ? 1 : 0);
}

function adminClient(): Client
{
    global $base, $adminUser, $adminPass;
    $admin = new Client($base);
    [$s, $d] = $admin->login($adminUser, $adminPass);
    if ($s !== 200) {
        fwrite(STDERR, "Admin login failed ($s): " . json_encode($d) . "\n");
        exit(2);
    }
    return $admin;
}

/**
 * Creates a user through the real invite flow and returns a signed-in client.
 * @return array{0:Client,1:array} client, user payload (includes id and player_id)
 */
function newUser(Client $admin, string $role, string $label): array
{
    global $base, $suffix;
    [, $d] = $admin->call('POST', '/api/admin/invites', ['role' => $role]);
    $token = explode('token=', $d['url'])[1];
    $c = new Client($base);
    [$s, $d] = $c->call('POST', '/api/auth/register', [
        'token' => $token, 'username' => "{$label}_$suffix", 'display_name' => ucfirst($label), 'password' => "{$label}pass123",
    ]);
    if ($s !== 200) {
        fwrite(STDERR, "Registering $label failed ($s): " . json_encode($d) . "\n");
        exit(2);
    }
    return [$c, $d['user']];
}

/** Sets a group setting as admin (version-checked endpoint). */
function setSetting(Client $admin, string $name, mixed $value): void
{
    [$s, $d] = $admin->call('PATCH', '/api/admin/settings', [$name => $value]);
    if ($s !== 200) {
        fwrite(STDERR, "Setting $name failed ($s): " . json_encode($d) . "\n");
        exit(2);
    }
}
