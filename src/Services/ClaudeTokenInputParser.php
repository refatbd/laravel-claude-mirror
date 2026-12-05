<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use InvalidArgumentException;

/**
 * Parses raw `sessionKey` tokens, HTTP `Cookie:` headers, cURL commands, Netscape cookies.txt,
 * or browser Cookie-Editor JSON exports (including UTF-8 BOM files) into normalized credentials.
 */
class ClaudeTokenInputParser
{
    /**
     * @return array{
     *     session_key: string,
     *     cf_clearance: ?string,
     *     org_id: ?string,
     *     name: ?string,
     *     user_agent: ?string
     * }
     */
    public function parse(string $raw): array
    {
        $trimmed = $this->stripBomAndTrim($raw);
        if (str_starts_with($trimmed, '"') && str_ends_with($trimmed, '"')) {
            $unwrapped = json_decode($trimmed, true);
            if (is_string($unwrapped)) {
                $trimmed = $this->stripBomAndTrim($unwrapped);
            }
        }
        if ($trimmed === '') {
            throw new InvalidArgumentException('Please provide a Claude sessionKey, Cookie string, or cookie/session file export.');
        }

        if (str_starts_with($trimmed, '[') || str_starts_with($trimmed, '{')) {
            $parsedJson = $this->tryParseJson($trimmed);
            if ($parsedJson !== null) {
                return $parsedJson;
            }
        }

        $parsedCurlOrHeaders = $this->tryParseCurlOrHeaders($trimmed);
        if ($parsedCurlOrHeaders !== null) {
            return $parsedCurlOrHeaders;
        }

        $parsedNetscape = $this->tryParseNetscapeCookies($trimmed);
        if ($parsedNetscape !== null) {
            return $parsedNetscape;
        }

        $parsedCookie = $this->tryParseCookieString($trimmed);
        if ($parsedCookie !== null) {
            return $parsedCookie;
        }

        if (preg_match('/^(sk-ant-sid\S+)$/i', $trimmed, $m)) {
            return [
                'session_key' => $m[1],
                'cf_clearance' => null,
                'org_id' => null,
                'name' => null,
                'user_agent' => null,
            ];
        }

        throw new InvalidArgumentException('Could not find a valid Claude sessionKey (expected sk-ant-sid... or sessionKey=...).');
    }

    private function stripBomAndTrim(string $raw): string
    {
        $noBom = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        return trim($noBom);
    }

    /**
     * @return array{session_key: string, cf_clearance: ?string, org_id: ?string, name: ?string, user_agent: ?string}|null
     */
    protected function tryParseJson(string $trimmed): ?array
    {
        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            return null;
        }

        $directKey = $decoded['session_key'] ?? $decoded['sessionKey'] ?? null;
        if (is_string($directKey) && trim($directKey) !== '') {
            $directCf = $decoded['cf_clearance'] ?? null;
            $directOrg = $decoded['org_id'] ?? $decoded['lastActiveOrg'] ?? null;
            $directName = $decoded['name'] ?? null;
            $directUa = $decoded['user_agent'] ?? $decoded['userAgent'] ?? null;

            return [
                'session_key' => trim($directKey),
                'cf_clearance' => is_string($directCf) && trim($directCf) !== '' ? trim($directCf) : null,
                'org_id' => is_string($directOrg) && trim($directOrg) !== '' ? trim($directOrg) : null,
                'name' => is_string($directName) && trim($directName) !== '' ? trim($directName) : null,
                'user_agent' => is_string($directUa) && trim($directUa) !== '' ? trim($directUa) : null,
            ];
        }

        $userAgent = null;
        $rawUa = $decoded['user_agent'] ?? $decoded['userAgent'] ?? null;
        if (is_string($rawUa) && trim($rawUa) !== '') {
            $userAgent = trim($rawUa);
        }

        $items = $decoded;
        if (isset($decoded['cookies']) && is_array($decoded['cookies'])) {
            $items = $decoded['cookies'];
        }

        $pairs = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['name'], $item['value']) || !is_string($item['name']) || !is_string($item['value'])) {
                continue;
            }
            $name = trim($item['name']);
            $val = trim($item['value']);
            if ($name !== '' && $val !== '') {
                $pairs[$name] = $val;
            }
        }

        return $this->buildResultFromCookiePairs($pairs, $userAgent);
    }

    /**
     * @return array{session_key: string, cf_clearance: ?string, org_id: ?string, name: ?string, user_agent: ?string}|null
     */
    protected function tryParseCurlOrHeaders(string $trimmed): ?array
    {
        $isCurl = preg_match('/^\s*curl\b/i', $trimmed) === 1;
        $hasHeaderLines = preg_match('/^[\t ]*(?:cookie|user-agent)\s*:/im', $trimmed) === 1;
        if (!$isCurl && !$hasHeaderLines) {
            return null;
        }

        $userAgent = null;
        if (preg_match('/(?:-H|--header)\s+[\'"]user-agent\s*:\s*([^\'"]+)[\'"]/i', $trimmed, $m)) {
            $userAgent = trim($m[1]);
        } elseif (preg_match('/(?:-A|--user-agent)\s+[\'"]([^\'"]+)[\'"]/i', $trimmed, $m)) {
            $userAgent = trim($m[1]);
        } elseif (preg_match('/^[\t ]*user-agent\s*:\s*(.+)$/im', $trimmed, $m)) {
            $userAgent = trim($m[1]);
        }

        $cookieChunks = [];
        if (preg_match_all('/(?:-H|--header)\s+[\'"]cookie\s*:\s*([^\'"]+)[\'"]/i', $trimmed, $matches)) {
            foreach ($matches[1] as $c) {
                $cookieChunks[] = $c;
            }
        }
        if (preg_match_all('/(?:-b|--cookie)\s+[\'"]([^\'"]+)[\'"]/i', $trimmed, $matches)) {
            foreach ($matches[1] as $c) {
                $cookieChunks[] = $c;
            }
        }
        if ($cookieChunks === [] && preg_match_all('/^[\t ]*cookie\s*:\s*(.+)$/im', $trimmed, $matches)) {
            foreach ($matches[1] as $c) {
                $cookieChunks[] = $c;
            }
        }

        if ($cookieChunks === []) {
            return null;
        }

        $parsed = $this->tryParseCookieString(implode('; ', $cookieChunks));
        if ($parsed === null) {
            return null;
        }

        if ($userAgent !== null && $userAgent !== '') {
            $parsed['user_agent'] = $userAgent;
        }

        return $parsed;
    }

    /**
     * @return array{session_key: string, cf_clearance: ?string, org_id: ?string, name: ?string, user_agent: ?string}|null
     */
    protected function tryParseNetscapeCookies(string $trimmed): ?array
    {
        if (!str_contains($trimmed, "\t")) {
            return null;
        }

        $pairs = [];
        foreach (preg_split('/\r\n|\r|\n/', $trimmed) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $cols = explode("\t", $line);
            if (count($cols) < 7) {
                continue;
            }
            $name = trim($cols[5]);
            $val = trim($cols[6]);
            if ($name !== '' && $val !== '') {
                $pairs[$name] = $val;
            }
        }

        return $this->buildResultFromCookiePairs($pairs);
    }

    /**
     * @return array{session_key: string, cf_clearance: ?string, org_id: ?string, name: ?string, user_agent: ?string}|null
     */
    protected function tryParseCookieString(string $trimmed): ?array
    {
        $clean = preg_replace('/^cookie:\s*/i', '', $trimmed) ?? $trimmed;
        if (!str_contains($clean, '=') && !str_contains($clean, ';')) {
            return null;
        }

        $pairs = [];
        foreach (explode(';', $clean) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) {
                continue;
            }
            $name = trim($pair[0]);
            $val = trim($pair[1]);
            if ($name !== '' && $val !== '') {
                $pairs[$name] = $val;
            }
        }

        return $this->buildResultFromCookiePairs($pairs);
    }

    /**
     * @param array<string, string> $pairs
     * @return array{session_key: string, cf_clearance: ?string, org_id: ?string, name: ?string, user_agent: ?string}|null
     */
    protected function buildResultFromCookiePairs(array $pairs, ?string $userAgent = null): ?array
    {
        $sessionKey = $pairs['sessionKey'] ?? $pairs['sessionKeyV3'] ?? null;
        if ($sessionKey === null || $sessionKey === '') {
            return null;
        }

        $cfClearance = $pairs['cf_clearance'] ?? null;
        $orgId = $pairs['lastActiveOrg'] ?? null;
        $inferredName = isset($pairs['routingHint']) ? $this->extractNameFromRoutingHint($pairs['routingHint']) : null;

        return [
            'session_key' => $sessionKey,
            'cf_clearance' => $cfClearance !== null && $cfClearance !== '' ? $cfClearance : null,
            'org_id' => $orgId !== null && $orgId !== '' ? $orgId : null,
            'name' => $inferredName,
            'user_agent' => $userAgent !== null && $userAgent !== '' ? $userAgent : null,
        ];
    }

    protected function extractNameFromRoutingHint(string $routingHint): ?string
    {
        $clean = trim($routingHint);
        if (str_starts_with($clean, 'sk-ant-rh-')) {
            $clean = substr($clean, strlen('sk-ant-rh-'));
        }

        $parts = explode('.', $clean);
        if (count($parts) < 2 || $parts[1] === '') {
            return null;
        }

        $b64 = strtr($parts[1], '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }

        $json = base64_decode($b64, true);
        if ($json === false) {
            return null;
        }

        $claims = json_decode($json, true);
        if (!is_array($claims) || empty($claims['name']) || !is_string($claims['name'])) {
            return null;
        }

        $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $claims['name']) ?? '');
        return $name !== '' ? mb_strimwidth($name, 0, 80, '') : null;
    }
}
