<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Contracts;

use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;

interface ClaudeTokenPoolInterface
{
    public function acquire(?string $preferredTokenId = null, ?string $orgId = null): ?ClaudeMirrorToken;

    public function release(ClaudeMirrorToken $token, bool $success = true, ?int $statusCode = null, ?string $errorMessage = null): void;

    public function primaryOrgId(): ?string;
}
