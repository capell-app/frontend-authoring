<?php

declare(strict_types=1);

namespace Capell\FrontendAuthoring\Health;

use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\FrontendAuthoring\Support\CoreBeaconCompatibility;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;

final class FrontendAuthoringHealthCheck implements ChecksExtensionHealth
{
    private const string BEACON_ROUTE_NAME = 'capell-frontend.beacon';

    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    /**
     * @return Collection<int, DoctorCheckResultData>
     */
    public static function runDiagnostics(): Collection
    {
        $check = new self;

        return collect([
            $check->beaconRouteCheck(),
            $check->configurationCheck(),
            $check->frontendHookCheck(),
        ]);
    }

    public static function passed(): bool
    {
        return self::runDiagnostics()
            ->every(static fn (DoctorCheckResultData $result): bool => $result->passed);
    }

    /**
     * Asserts the admin beacon route is registered so staff can be offered the button.
     */
    public function beaconRouteCheck(): DoctorCheckResultData
    {
        $registered = $this->isBeaconRouteRegistered();

        return new DoctorCheckResultData(
            label: $this->translation('health.beacon_route.label'),
            passed: $registered,
            message: $registered
                ? $this->translation('health.beacon_route.passed')
                : $this->translation('health.beacon_route.failed'),
            remediation: $registered
                ? null
                : $this->translation('health.beacon_route.remediation'),
            id: 'legacy.frontend.authoring.beacon.route',
        );
    }

    /**
     * Asserts the enabled flag is readable so the beacon can be toggled.
     */
    public function configurationCheck(): DoctorCheckResultData
    {
        $readable = $this->isConfigurationReadable();

        return new DoctorCheckResultData(
            label: $this->translation('health.configuration.label'),
            passed: $readable,
            message: $readable
                ? $this->translation('health.configuration.passed')
                : $this->translation('health.configuration.failed'),
            remediation: $readable
                ? null
                : $this->translation('health.configuration.remediation'),
            id: 'legacy.frontend.authoring.configuration',
        );
    }

    /**
     * Asserts the installed Frontend package can carry the Edit this page button, so a missing button is reported.
     */
    public function frontendHookCheck(): DoctorCheckResultData
    {
        return $this->frontendHookResult(CoreBeaconCompatibility::incompatibility());
    }

    public function frontendHookResult(?string $reason): DoctorCheckResultData
    {
        return new DoctorCheckResultData(
            label: $this->translation('health.frontend_hook.label'),
            passed: $reason === null,
            message: $reason === null
                ? $this->translation('health.frontend_hook.passed')
                : $this->translation('health.frontend_hook.failed.' . $reason),
            remediation: $reason === null
                ? null
                : $this->translation('health.frontend_hook.remediation'),
            id: 'frontend-authoring.frontend.hook',
        );
    }

    public function isBeaconRouteRegistered(): bool
    {
        return Route::has(self::BEACON_ROUTE_NAME);
    }

    public function isConfigurationReadable(): bool
    {
        return config()->has('capell-frontend-authoring.enabled');
    }

    private function translation(string $key): string
    {
        return (string) __('capell-frontend-authoring::authoring.' . $key);
    }
}
