<?php

declare(strict_types=1);

function sf_ap_request_auth_key(): ?string
{
    $raw = trim((string) getenv('SF_AUTOPLAYER_MASTER_KEY'));
    if ($raw !== '') {
        if (preg_match('/^[a-f0-9]{64}$/i', $raw)) {
            $seed = hex2bin($raw);
        } else {
            $decoded = base64_decode($raw, true);
            $seed = is_string($decoded) && strlen($decoded) === 32 ? $decoded : false;
        }
        if (!is_string($seed)) {
            return null;
        }
    } else {
        $seed = (string) ($GLOBALS['passSalt'] ?? '') . "\0" . (string) ($GLOBALS['cpSalt'] ?? '');
        if ($seed === "\0") {
            return null;
        }
    }
    return hash_hkdf('sha256', $seed, 32, 'sf-autoplayer-request-auth-v1');
}

function sf_ap_request_auth_host(string $host): string
{
    return strtolower((string) preg_replace('/:\d+$/', '', trim($host)));
}

function sf_ap_request_auth_sign(string $request, string $host, ?int $timestamp = null): string
{
    $key = sf_ap_request_auth_key();
    $host = sf_ap_request_auth_host($host);
    if ($key === null || $request === '' || !preg_match('/^[a-z0-9.-]+$/', $host)) {
        return '';
    }
    $timestamp ??= time();
    $signature = hash_hmac('sha256', $timestamp . "\n" . $host . "\n" . $request, $key);
    return 'v1:' . $timestamp . ':' . $signature;
}

function sf_ap_request_auth_valid(string $request, ?array $server = null, ?int $now = null): bool
{
    $config = is_array($GLOBALS['autoPlayers'] ?? null) ? $GLOBALS['autoPlayers'] : [];
    if (empty($config['enabled']) || !empty($config['dry_run'])) {
        return false;
    }
    $server ??= $_SERVER;
    $header = trim((string) ($server['HTTP_X_SF_AUTOPLAYER_AUTH'] ?? ''));
    if (!preg_match('/^v1:(\d{10}):([a-f0-9]{64})$/D', $header, $match)) {
        return false;
    }
    $timestamp = (int) $match[1];
    $now ??= time();
    if (abs($now - $timestamp) > 90) {
        return false;
    }
    $expected = sf_ap_request_auth_sign($request, (string) ($server['HTTP_HOST'] ?? ''), $timestamp);
    return $expected !== '' && hash_equals($expected, $header);
}

/**
 * The normal registration cap remains enabled for players. On a request signed
 * by the server-side worker, only that request's Cloudflare/origin addresses are
 * added to the in-memory exemption list. Nothing is persisted and no gameplay
 * or permission check is bypassed.
 */
function sf_ap_register_signed_request_ip_exemption(): bool
{
    $request = (string) ($_GET['req'] ?? '');
    if (!sf_ap_request_auth_valid($request)) {
        return false;
    }
    $candidates = [
        (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''),
        (string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''),
    ];
    foreach (explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')) as $candidate) {
        $candidates[] = trim($candidate);
    }
    $exempt = is_array($GLOBALS['accountsPerIpExempt'] ?? null)
        ? $GLOBALS['accountsPerIpExempt'] : [];
    foreach ($candidates as $candidate) {
        $candidate = trim($candidate);
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
            $exempt[] = $candidate;
        }
    }
    $GLOBALS['accountsPerIpExempt'] = array_values(array_unique($exempt));
    return true;
}
