<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Actions;

use Capell\Core\Actions\Install\RunArtisanCommandAction;
use Capell\Core\Contracts\PackageLifecycleAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\PackageData;
use Capell\Core\Support\Install\NullProgressReporter;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Override;

final class InstallFrontendAuthoringPackageAction implements PackageLifecycleAction
{
    use AsFake;
    use AsObject;

    #[Override]
    public function handle(PackageData $package, array $arguments = [], ?ProgressReporter $reporter = null): void
    {
        $reporter ??= new NullProgressReporter;

        RunArtisanCommandAction::run('vendor:publish', [
            '--tag' => 'capell-frontend-authoring-assets',
            '--force' => true,
        ], $reporter);

        $reporter->report('Capell Frontend Authoring installed successfully.');
    }
}
