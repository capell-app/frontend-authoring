<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Tests\Fixtures;

/** This package's test app has no admin package and so no page policy. Its live pages may be published by anybody. */
final class EverybodyMayPublishPolicy
{
    public function publish(): bool
    {
        return true;
    }
}
