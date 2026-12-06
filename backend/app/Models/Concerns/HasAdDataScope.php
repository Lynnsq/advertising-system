<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Scopes\AdDataScope;

trait HasAdDataScope
{
    public static function bootHasAdDataScope(): void
    {
        static::addGlobalScope(new AdDataScope);
    }

    /**
     * @return array<string, string>
     */
    abstract public function adDataScopeColumns(): array;
}
