<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Providers;

use Capell\Admin\Contracts\Extenders\AdminPanelExtender;
use Capell\Core\Support\Packages\RegistersInstalledRuntime;
use Capell\FrontendAuthoring\Filament\Extenders\AuthoringMarkerPanelExtender;
use Illuminate\Support\ServiceProvider;
use Override;

final class AdminServiceProvider extends ServiceProvider
{
    use RegistersInstalledRuntime;

    #[Override]
    public function register(): void
    {
        $this->registerInstalledRuntime(FrontendAuthoringServiceProvider::$packageName, 'admin');
    }

    protected function bootInstalledRuntime(): void
    {
        if (! interface_exists(AdminPanelExtender::class)
            || $this->isPanelExtenderRegistered()) {
            return;
        }

        $this->app->tag([AuthoringMarkerPanelExtender::class], AdminPanelExtender::TAG);
    }

    private function isPanelExtenderRegistered(): bool
    {
        return collect($this->app->tagged(AdminPanelExtender::TAG))->contains(
            static fn (mixed $extender): bool => $extender instanceof AuthoringMarkerPanelExtender,
        );
    }
}
