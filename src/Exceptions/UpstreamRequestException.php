<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Exceptions;

use Refatbd\LaravelClaudeMirror\Services\ClaudeUrlRewriter;

class UpstreamRequestException extends ClaudeMirrorException
{
    public static function fromStatus(int $status, string $body = ''): self
    {
        $snippet = ClaudeUrlRewriter::scrubSecretTokens(
            trim(preg_replace('/\s+/', ' ', strip_tags(substr($body, 0, 240))) ?? '')
        );
        $message = $snippet !== ''
            ? "Upstream Claude request failed with HTTP {$status}: {$snippet}"
            : "Upstream Claude request failed with HTTP {$status}";

        return new self($message, $status);
    }
}
