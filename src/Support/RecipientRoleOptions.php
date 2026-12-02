<?php

namespace Arzcode\SharedSecrets\Support;

use Closure;

/**
 * Bound as scoped, so each plugin's recipient roles are evaluated once per
 * request or job and never carried over by a long-lived worker.
 */
class RecipientRoleOptions
{
    /** @var array<int, array<string, string>> */
    protected array $options = [];

    /**
     * @param  Closure(): array<string, string>  $resolve
     * @return array<string, string>
     */
    public function remember(object $owner, Closure $resolve): array
    {
        return $this->options[spl_object_id($owner)] ??= $resolve();
    }

    public function forget(object $owner): void
    {
        unset($this->options[spl_object_id($owner)]);
    }
}
