<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use InvalidArgumentException;

/**
 * Parses raw `sessionKey` tokens, HTTP `Cookie:` strings, or browser Cookie-Editor JSON exports
 * into normalized Claude credential components.
 */
class ClaudeTokenInputParser
{
    /**
     * @return array{session_key: string, cf_clearance: ?string, org_id: ?string}
     */
    public function parse(string $raw): array
    {
        $trimmed = trim($raw);
        if (str_starts_with($trimmed, '"') && str_ends_with($trimmed, '"')) {
            $unwrapped = json_decode($trimmed, true);
            if (is_string($unwrapped)) {
                $trimmed = trim($unwrapped);
            }
        }
        if ($trimmed === '') {
            throw new InvalidArgumentException('Please provide a Claude sessionKey, Cookie string, or JSON cookie export.');
        }

        if (str_starts_with($trimmed, '[') || str_starts_with($trimmed, '{')) {
            $parsedJson = $this->tryParseJson($trimmed);
            if ($parsedJson !== null) {
                return $parsedJson;
            }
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
            ];
        }

        throw new InvalidArgumentException('Could not find a valid Claude sessionKey (expected sk-ant-sid... or sessionKey=...).');
    }

    /**
     * @return array{session_key: string, cf_clearance: ?string, org_id: ?string}|null
     */
    protected function tryParseJson(string $trimmed): ?array
    {
        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            return null;
        }

        if (isset($decoded['session_key']) && is_string($decoded['session_key']) && trim($decoded['session_key']) !== '') {
            return [
                'session_key' => trim($decoded['session_key']),
                'cf_clearance' => isset($decoded['cf_clearance']) && is_string($decoded['cf_clearance']) && trim($decoded['cf_clearance']) !== ''
                    ? trim($decoded['cf_clearance'])
                    : null,
                'org_id' => isset($decoded['org_id']) && is_string($decoded['org_id']) && trim($decoded['org_id']) !== ''
                    ? trim($decoded['org_id'])
                    : null,
            ];
        }

        $sessionKey = null;
        $cfClearance = null;
        $orgId = null;

        foreach ($decoded as $item) {
            if (!is_array($item) || !isset($item['name'], $item['value']) || !is_string($item['name']) || !is_string($item['value'])) {
                continue;
            }

            $name = trim($item['name']);
            $val = trim($item['value']);
            if ($val === '') {
                continue;
            }

            if ($name === 'sessionKey') {
                $sessionKey = $val;
            } elseif ($name === 'cf_clearance') {
                $cfClearance = $val;
            } elseif ($name === 'lastActiveOrg') {
                $orgId = $val;
            }
        }

        if ($sessionKey === null) {
            return null;
        }

        return [
            'session_key' => $sessionKey,
            'cf_clearance' => $cfClearance,
            'org_id' => $orgId,
        ];
    }

    /**
     * @return array{session_key: string, cf_clearance: ?string, org_id: ?string}|null
     */
    protected function tryParseCookieString(string $trimmed): ?array
    {
        $clean = preg_replace('/^cookie:\s*/i', '', $trimmed) ?? $trimmed;
        if (!str_contains($clean, '=') && !str_contains($clean, ';')) {
            return null;
        }

        $sessionKey = null;
        $cfClearance = null;
        $orgId = null;

        foreach (explode(';', $clean) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) {
                continue;
            }

            $name = trim($pair[0]);
            $val = trim($pair[1]);
            if ($val === '') {
                continue;
            }

            if ($name === 'sessionKey') {
                $sessionKey = $val;
            } elseif ($name === 'cf_clearance') {
                $cfClearance = $val;
            } elseif ($name === 'lastActiveOrg') {
                $orgId = $val;
            }
        }

        if ($sessionKey === null) {
            return null;
        }

        return [
            'session_key' => $sessionKey,
            'cf_clearance' => $cfClearance,
            'org_id' => $orgId,
        ];
    }
}
