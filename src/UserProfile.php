<?php

declare(strict_types=1);

namespace Timowae\OkSdk;

final class UserProfile
{
    /** @param array<string, mixed> $fields */
    public function __construct(public readonly array $fields)
    {
    }

    public function uid(): ?string
    {
        $uid = $this->fields['uid'] ?? null;

        return is_int($uid) || is_string($uid) ? (string) $uid : null;
    }
}
