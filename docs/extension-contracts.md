# Worked extension examples

These developer-facing recipes are kept beside the package contract. Replace the example values with the site-specific records and data objects used by the calling workflow.

## Install lifecycle action

Normal installation invokes this action through the package lifecycle. A trusted
host integration can pass the selected package's existing `PackageData` record:

<!-- example: action install -->

```php
<?php
declare(strict_types=1);

function installSelectedPackage(\Capell\Core\Data\PackageData $package): void
{
    \Capell\FrontendAuthoring\Actions\InstallFrontendAuthoringPackageAction::run($package);
}
```

## AuthoringMarkerEligibility adapter

This adapter delegates to the shipped implementation so the existing eligibility,
ownership or pagination bounds remain in force. Resolve the backend by its concrete
class to avoid resolving the replacement contract recursively.

<!-- example: contract Capell\FrontendAuthoring\Contracts\AuthoringMarkerEligibility -->

```php
<?php
declare(strict_types=1);

final class ExampleAuthoringMarkerEligibilityAdapter implements \Capell\FrontendAuthoring\Contracts\AuthoringMarkerEligibility
{
    public function __construct(private readonly \Capell\FrontendAuthoring\Support\DefaultAuthoringMarkerEligibility $backend) {}

    #[\Override]
    public function isEligible(\Illuminate\Contracts\Auth\Authenticatable $user): bool
    {
        return $this->backend->isEligible($user);
    }
}

app()->bind(\Capell\FrontendAuthoring\Contracts\AuthoringMarkerEligibility::class, ExampleAuthoringMarkerEligibilityAdapter::class);
```
