<?php

declare(strict_types=1);

require_once __DIR__ . '/autoplayer_request_auth.php';

/**
 * Normal game-protocol client used by the autonomous-player CLI worker.
 * It does not include req.php or write gameplay state directly. Every mutation
 * is performed by the same encrypted endpoint and handlers used by players.
 */
final class SfAutoPlayerClient
{
    private const ANONYMOUS_SSID = '00000000000000000000000000000000';
    private const KEY_ID = '0-00000000000000';
    private const KEY = '[_/$VV&*Qg&)r?~g';
    private const IV = 'jXT#/vz]3]5X7Jl\\';

    /** @var array<string,mixed> */
    private array $world;
    /** @var array<string,mixed> */
    private array $config;
    private string $deviceToken;
    /** @var array<string,array{base:string,host_header:?string,label:string}> */
    private static array $resolvedEndpoints = [];

    /** @param array<string,mixed> $world @param array<string,mixed> $config */
    public function __construct(array $world, array $config, string $deviceToken)
    {
        $this->world = $world;
        $this->config = $config;
        $this->deviceToken = preg_match('/^[a-f0-9]{48}$/', $deviceToken)
            ? $deviceToken
            : substr(hash('sha256', $deviceToken), 0, 48);
    }

    /**
     * @param list<string|int> $args
     * @return array{ok:bool,http_status:int,error:string,packets:array<string,list<string>>,body:string}
     */
    public function request(string $ssid, string $action, array $args = []): array
    {
        $ssid = strtolower(trim($ssid));
        if (!preg_match('/^[a-f0-9]{32}$/', $ssid)) {
            return $this->failure('invalid local ssid', 0);
        }
        $action = strtolower(trim($action));
        if (!preg_match('/^[a-z0-9]+$/', $action)) {
            return $this->failure('invalid local action', 0);
        }

        $safeArgs = [];
        foreach ($args as $arg) {
            $value = (string) $arg;
            if (str_contains($value, '|') || str_contains($value, '/') || str_contains($value, "\0")) {
                return $this->failure('invalid local argument delimiter', 0);
            }
            $safeArgs[] = $value;
        }

        /* req.php ZERO-padding'i temizlemeden son argumana birakiyor. Sondaki
           protokol ayiraci, padding'in gercek son argumana (login challenge,
           guild country, opponent name) yapismasini engeller. Handler'lar oyun
           istemcisinin de gonderebildigi fazladan argumanlari yok sayar. */
        $plain = $ssid . '|' . $action . ':' . implode('/', $safeArgs) . '/';
        $payload = $this->encrypt($plain);
        if ($payload === null) {
            return $this->failure('request encryption failed', 0);
        }

        $resolved = $this->resolveEndpoint();
        if ($resolved['endpoint'] === null) {
            return $this->failure($resolved['error'], $resolved['http_status']);
        }
        $response = $this->sendPayload($resolved['endpoint'], $payload);
        if ($this->transportUnavailable($response)) {
            unset(self::$resolvedEndpoints[$this->endpointCacheKey()]);
        }
        return $response;
    }

    /**
     * Resolves routing with a read-only game request before any state-changing
     * action is sent. DirectAdmin/LiteSpeed installations do not always expose
     * their named virtual hosts on 127.0.0.1; in that case the exact configured
     * world host is reached over HTTPS through Cloudflare. The actual action is
     * never replayed across candidates.
     *
     * @return array{endpoint:?array{base:string,host_header:?string,label:string},error:string,http_status:int}
     */
    private function resolveEndpoint(): array
    {
        $cacheKey = $this->endpointCacheKey();
        if (isset(self::$resolvedEndpoints[$cacheKey])) {
            return ['endpoint' => self::$resolvedEndpoints[$cacheKey], 'error' => '', 'http_status' => 200];
        }

        $plain = self::ANONYMOUS_SSID . '|getserverversion:/';
        $probePayload = $this->encrypt($plain);
        if ($probePayload === null) {
            return ['endpoint' => null, 'error' => 'endpoint probe encryption failed', 'http_status' => 0];
        }

        $issues = [];
        $lastStatus = 0;
        foreach ($this->endpointCandidates() as $candidate) {
            $response = $this->sendPayload($candidate, $probePayload);
            $lastStatus = (int) $response['http_status'];
            if ($lastStatus >= 200 && $lastStatus < 300
                && self::packetFirst($response, 'serverversion') !== null) {
                self::$resolvedEndpoints[$cacheKey] = $candidate;
                return ['endpoint' => $candidate, 'error' => '', 'http_status' => $lastStatus];
            }
            $reason = trim((string) $response['error']);
            if ($reason === '') {
                $reason = $lastStatus > 0 ? 'HTTP ' . $lastStatus : 'no response';
            }
            $issues[] = $candidate['label'] . ': ' . $reason;
        }

        if ($issues === []) {
            $issues[] = 'no safe protocol endpoint candidate';
        }
        return [
            'endpoint' => null,
            'error' => 'protocol endpoint unavailable (' . implode('; ', $issues) . ')',
            'http_status' => $lastStatus,
        ];
    }

    /** @return list<array{base:string,host_header:?string,label:string}> */
    private function endpointCandidates(): array
    {
        $host = strtolower(trim((string) ($this->world['request_host'] ?? '')));
        if (!preg_match('/^[a-z0-9.-]+(?::\d{1,5})?$/', $host)) {
            return [];
        }

        $candidates = [];
        $internal = $this->normalizeLoopbackBase((string) ($this->world['internal_http_url'] ?? ''));
        if ($internal !== null) {
            $candidates[] = ['base' => $internal, 'host_header' => $host, 'label' => 'origin loopback'];
        }

        $public = $this->normalizeExactWorldHttpsBase($host);
        if ($public !== null) {
            $candidates[] = ['base' => $public, 'host_header' => null, 'label' => 'world HTTPS'];
        }

        $unique = [];
        foreach ($candidates as $candidate) {
            $unique[$candidate['base'] . '|' . (string) $candidate['host_header']] = $candidate;
        }
        return array_values($unique);
    }

    private function normalizeLoopbackBase(string $base): ?string
    {
        $base = rtrim(trim($base), '/');
        $parts = parse_url($base);
        if (!is_array($parts)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || !in_array(strtolower((string) ($parts['host'] ?? '')), ['127.0.0.1', 'localhost'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : 0;
        if ($port < 0 || $port > 65535) {
            return null;
        }
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        if ($path !== '' && !preg_match('~^/[a-zA-Z0-9/_-]*$~', $path)) {
            return null;
        }
        return strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host'])
            . ($port > 0 ? ':' . $port : '') . $path;
    }

    private function normalizeExactWorldHttpsBase(string $requestHost): ?string
    {
        $parts = parse_url('https://' . $requestHost);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? (int) $parts['port'] : 443;
        if ($host === '' || !str_contains($host, '.') || $port !== 443
            || in_array($host, ['localhost', '127.0.0.1'], true)) {
            return null;
        }
        return 'https://' . $host;
    }

    private function endpointCacheKey(): string
    {
        return strtolower(trim((string) ($this->world['request_host'] ?? ''))) . '|'
            . rtrim(trim((string) ($this->world['internal_http_url'] ?? '')), '/');
    }

    /**
     * @param array{base:string,host_header:?string,label:string} $endpoint
     * @return array{ok:bool,http_status:int,error:string,packets:array<string,list<string>>,body:string}
     */
    private function sendPayload(array $endpoint, string $payload): array
    {
        $request = self::KEY_ID . $payload;
        $url = $endpoint['base'] . '/req.php?req=' . rawurlencode($request);
        $ch = curl_init($url);
        if ($ch === false) {
            return $this->failure('curl initialization failed', 0);
        }
        $timeout = max(2, min(30, (int) ($this->config['http_timeout_seconds'] ?? 12)));
        $headers = [
            'Accept: text/plain',
            'Cache-Control: no-store',
            'Cookie: sf_device=' . $this->deviceToken,
        ];
        $signature = sf_ap_request_auth_sign(
            $request,
            (string) ($this->world['request_host'] ?? '')
        );
        if ($signature !== '') {
            $headers[] = 'X-SF-Autoplayer-Auth: ' . $signature;
        }
        if (is_string($endpoint['host_header']) && $endpoint['host_header'] !== '') {
            array_unshift($headers, 'Host: ' . $endpoint['host_header']);
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => (string) ($this->config['user_agent'] ?? 'RoadPVP Autonomous Player Worker/1.0'),
        ]);
        $body = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (!is_string($body)) {
            return $this->failure($curlError !== '' ? $curlError : 'empty transport response', $httpStatus);
        }
        $parsed = $this->parse($body, $httpStatus);
        if ($curlError !== '' && $parsed['error'] === '') {
            $parsed['ok'] = false;
            $parsed['error'] = $curlError;
        }
        return $parsed;
    }

    /** @param array{ok:bool,http_status:int,error:string,packets:array<string,list<string>>,body:string} $response */
    private function transportUnavailable(array $response): bool
    {
        $status = (int) $response['http_status'];
        return $status === 0 || in_array($status, [404, 408, 421, 425, 429, 500, 502, 503, 504], true);
    }

    /** @param list<string|int> $args */
    public function anonymous(string $action, array $args = []): array
    {
        return $this->request(self::ANONYMOUS_SSID, $action, $args);
    }

    /** @return array{ok:bool,http_status:int,error:string,packets:array<string,list<string>>,body:string} */
    public function createAccount(string $name, string $password, string $email, int $gender, int $race, int $class, string $face): array
    {
        return $this->anonymous('accountcreate', [$name, $password, $email, $gender, $race, $class, $face]);
    }

    /** @return array{ok:bool,http_status:int,error:string,packets:array<string,list<string>>,body:string} */
    public function login(string $name, string $password, string $passSalt): array
    {
        $challenge = bin2hex(random_bytes(12));
        $storedHash = sha1($password . $passSalt);
        $proof = sha1($storedHash . $challenge);
        return $this->anonymous('accountlogin', [$name, $proof, $challenge]);
    }

    /**
     * Submit the same mushroom-priced Webshop forms used by a signed-in player.
     * The world is still selected by the resolved Host and the player's normal
     * ssid cookie; no shop function or gameplay table is called directly.
     *
     * @param array<string,string|int> $fields
     * @return array{ok:bool,http_status:int,error:string,packets:array<string,list<string>>,body:string}
     */
    public function webshopPurchase(string $ssid, string $page, array $fields): array
    {
        $ssid = strtolower(trim($ssid));
        if (!preg_match('/^[a-f0-9]{32}$/', $ssid)) {
            return $this->failure('invalid local ssid', 0);
        }
        $page = strtolower(trim($page));
        if (!in_array($page, ['tavern', 'boost', 'mount', 'gold', 'stats'], true)) {
            return $this->failure('unsupported webshop page', 0);
        }
        $post = [];
        foreach ($fields as $key => $value) {
            $key = strtolower(trim((string) $key));
            $value = (string) $value;
            if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key)
                || strlen($value) > 64 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                return $this->failure('invalid webshop field', 0);
            }
            $post[$key] = $value;
        }
        if ($post === []) {
            return $this->failure('empty webshop purchase', 0);
        }

        $resolved = $this->resolveEndpoint();
        if ($resolved['endpoint'] === null) {
            return $this->failure($resolved['error'], $resolved['http_status']);
        }
        $candidates = [$resolved['endpoint']];
        foreach ($this->endpointCandidates() as $candidate) {
            $duplicate = false;
            foreach ($candidates as $known) {
                if ($known['base'] === $candidate['base'] && $known['host_header'] === $candidate['host_header']) {
                    $duplicate = true;
                    break;
                }
            }
            if (!$duplicate) $candidates[] = $candidate;
        }

        $last = $this->failure('webshop endpoint unavailable', 0);
        foreach ($candidates as $index => $endpoint) {
            $last = $this->sendWebshopForm($endpoint, $ssid, $page, $post);
            if ($last['ok']) return $last;

            /* A refused request cannot have completed the purchase, so trying
               the other already-validated route is safe. Any 2xx response is
               never replayed because its mutation outcome may be ambiguous. */
            $safeRefusal = in_array((int) $last['http_status'], [403, 404, 421], true);
            if (!$safeRefusal || $index === array_key_last($candidates)) break;
        }
        return $last;
    }

    /**
     * @param array{base:string,host_header:?string,label:string} $endpoint
     * @param array<string,string> $post
     * @return array{ok:bool,http_status:int,error:string,packets:array<string,list<string>>,body:string}
     */
    private function sendWebshopForm(array $endpoint, string $ssid, string $page, array $post): array
    {
        $url = $endpoint['base'] . '/shop/?page=' . rawurlencode($page);
        $ch = curl_init($url);
        if ($ch === false) {
            return $this->failure('webshop curl initialization failed', 0);
        }
        $timeout = max(2, min(30, (int) ($this->config['http_timeout_seconds'] ?? 12)));
        $requestHost = strtolower(trim((string) ($this->world['request_host'] ?? '')));
        $publicOrigin = preg_match('/^[a-z0-9.-]+(?::\d{1,5})?$/', $requestHost)
            ? 'https://' . $requestHost : $endpoint['base'];
        $headers = [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.8',
            'Cache-Control: no-store',
            'Content-Type: application/x-www-form-urlencoded',
            'Cookie: ssid=' . $ssid . '; sf_device=' . $this->deviceToken,
            'Origin: ' . $publicOrigin,
            'Referer: ' . $publicOrigin . '/shop/?page=' . rawurlencode($page),
            'Sec-Fetch-Dest: document',
            'Sec-Fetch-Mode: navigate',
            'Sec-Fetch-Site: same-origin',
            'Upgrade-Insecure-Requests: 1',
        ];
        $signature = sf_ap_request_auth_sign('webshop:' . $page, $requestHost);
        if ($signature !== '') {
            $headers[] = 'X-SF-Autoplayer-Auth: ' . $signature;
        }
        if (is_string($endpoint['host_header']) && $endpoint['host_header'] !== '') {
            array_unshift($headers, 'Host: ' . $endpoint['host_header']);
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($post, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => (string) ($this->config['webshop_user_agent']
                ?? 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
                    . '(KHTML, like Gecko) Chrome/127.0.0.0 Safari/537.36'),
        ]);
        $body = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body)) {
            return $this->failure($curlError !== '' ? $curlError : 'empty webshop response', $httpStatus);
        }
        if ($this->transportUnavailable(['ok' => false, 'http_status' => $httpStatus,
            'error' => $curlError, 'packets' => [], 'body' => $body])) {
            unset(self::$resolvedEndpoints[$this->endpointCacheKey()]);
        }

        $success = $httpStatus >= 200 && $httpStatus < 300
            && preg_match('/class=["\'][^"\']*msg\s+ok[^"\']*["\']/', $body) === 1;
        $error = '';
        if (!$success) {
            if (preg_match('/<div[^>]+class=["\'][^"\']*msg\s+err[^"\']*["\'][^>]*>(.*?)<\/div>/is',
                $body, $match) === 1) {
                $error = trim(html_entity_decode(strip_tags((string) $match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
            if ($error === '') {
                $error = $curlError !== '' ? $curlError
                    : ($httpStatus >= 200 && $httpStatus < 300 ? 'webshop purchase was not confirmed' : 'HTTP ' . $httpStatus);
            }
            $error = $endpoint['label'] . ': ' . $error;
        }
        return ['ok' => $success, 'http_status' => $httpStatus, 'error' => $error,
            'packets' => [], 'body' => $body];
    }

    public static function packetFirst(array $response, string $key): ?string
    {
        $values = $response['packets'][strtolower($key)] ?? [];
        return isset($values[0]) ? (string) $values[0] : null;
    }

    private function encrypt(string $plain): ?string
    {
        $pad = (16 - (strlen($plain) % 16)) % 16;
        if ($pad > 0) {
            $plain .= str_repeat("\0", $pad);
        }
        $raw = openssl_encrypt(
            $plain,
            'AES-128-CBC',
            self::KEY,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
            self::IV
        );
        if (!is_string($raw)) {
            return null;
        }
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** @return array{ok:bool,http_status:int,error:string,packets:array<string,list<string>>,body:string} */
    private function parse(string $body, int $httpStatus): array
    {
        $packets = [];
        foreach (explode('&', trim($body)) as $packet) {
            if ($packet === '') {
                continue;
            }
            $parts = explode(':', $packet, 2);
            $key = strtolower(trim($parts[0]));
            $value = $parts[1] ?? '';
            $packets[$key] ??= [];
            $packets[$key][] = $value;
        }
        $error = '';
        foreach (['error'] as $key) {
            if (!empty($packets[$key])) {
                $error = trim((string) $packets[$key][0]);
                break;
            }
        }
        if ($error === '' && ($httpStatus < 200 || $httpStatus >= 300)) {
            $error = $httpStatus > 0 ? 'HTTP ' . $httpStatus : 'transport failed';
        }
        $ok = $httpStatus >= 200 && $httpStatus < 300 && $error === '' && trim($body) !== '';
        return ['ok' => $ok, 'http_status' => $httpStatus, 'error' => $error,
            'packets' => $packets, 'body' => $body];
    }

    /** @return array{ok:bool,http_status:int,error:string,packets:array<string,list<string>>,body:string} */
    private function failure(string $error, int $httpStatus): array
    {
        return ['ok' => false, 'http_status' => $httpStatus, 'error' => $error, 'packets' => [], 'body' => ''];
    }
}
