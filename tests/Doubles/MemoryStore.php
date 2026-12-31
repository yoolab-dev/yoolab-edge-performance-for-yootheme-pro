<?php

declare(strict_types=1);

namespace EdgePerf\Tests\Doubles;

use EdgePerf\Profile\Profile;
use EdgePerf\Profile\ProfileStore;

/** A profile store that keeps the profile in memory and counts the writes. */
final class MemoryStore implements ProfileStore
{
    public int $saves = 0;

    /** @var array<string, mixed> */
    public array $data = [];

    public function load(): Profile
    {
        return Profile::fromArray($this->data);
    }

    public function save(Profile $profile): void
    {
        $this->saves++;
        $this->data = $profile->toArray();
    }
}
