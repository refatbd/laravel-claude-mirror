<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Exceptions;

use Refatbd\LaravelClaudeMirror\Services\ClaudeUrlRewriter;

class UpstreamRequestException extends ClaudeMirrorException
{
    public static function fromStatus(int $status, string $body = '', string $cloudflareMitigation = ''): self
    {
        if (strtolower(trim($cloudflareMitigation)) === 'challenge'
            || ($status === 403 && preg_match('/<(?:!doctype\s+html|html)\b/i', $body) === 1
                && preg_match('/<title>\s*Just a moment|challenges\.cloudflare\.com|\/cdn-cgi\/challenge-platform/i', $body) === 1)) {
            return new self("Upstream Claude request failed with HTTP {$status}: Cloudflare returned a browser challenge.", $status);
        }

        $snippet = ClaudeUrlRewriter::scrubSecretTokens(
            trim(preg_replace('/\s+/', ' ', strip_tags(substr($body, 0, 240))) ?? '')
        );
        $message = $snippet !== ''
            ? "Upstream Claude request failed with HTTP {$status}: {$snippet}"
            : "Upstream Claude request failed with HTTP {$status}";

        return new self($message, $status);
    }
}
