<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Providers;

use Capell\Admin\Contracts\Extenders\AdminPanelExtender;
use Capell\Core\Facades\CapellCore;
use Capell\FrontendAuthoring\Filament\Extenders\AuthoringMarkerPanelExtender;
use Illuminate\Support\ServiceProvider;

final class AdminServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! CapellCore::isPackageInstalled(FrontendAuthoringServiceProvider::$packageName)
            || ! interface_exists(AdminPanelExtender::class)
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
