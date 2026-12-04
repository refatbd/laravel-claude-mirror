<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Facades;

use Illuminate\Support\Facades\Facade;

class ClaudeMirror extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Refatbd\LaravelClaudeMirror\ClaudeMirror::class;
    }
}
