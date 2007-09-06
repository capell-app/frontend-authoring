# Frontend Authoring

<!-- prettier-ignore-start -->

## What This Plugin Adds

Frontend Authoring is an **Available**, **Schema-owning** Capell package in the **Capell Foundation** product group. It ships as `capell-app/frontend-authoring` and extends these surfaces: frontend, console.

Frontend Authoring adds in-page editing through an admin-only beacon that returns editable regions and signed editor URLs after an ordinary public page has loaded.

Authorized admins see post-load edit controls on the live page, while anonymous and non-admin visitors receive no authoring payload, markers, model identifiers, or editor URLs.

Evidence: [`capell.json`](capell.json), [`routes/web.php`](routes/web.php), [`src/Actions/BuildBeaconResponseAction.php`](src/Actions/BuildBeaconResponseAction.php), [`src/Providers/FrontendAuthoringServiceProvider.php`](src/Providers/FrontendAuthoringServiceProvider.php), [`docs/screenshots.json`](docs/screenshots.json), [`src/Http/Controllers/BeaconController.php`](src/Http/Controllers/BeaconController.php), [`tests/Feature/BeaconControllerTest.php`](tests/Feature/BeaconControllerTest.php), [`tests/Unit/Support/FrontendAuthoringRuntimeManifestContributorTest.php`](tests/Unit/Support/FrontendAuthoringRuntimeManifestContributorTest.php).

Status details:

- Status: Available
- Tier: premium
- Bundle: foundation
- Composer package: `capell-app/frontend-authoring`
- Namespace: `Capell\FrontendAuthoring`
- Theme key: not applicable

## Why It Matters

**For developers:** Editable-region registries, authorization and validation Actions, signed URLs, and targeted cache invalidation keep editing behavior outside public rendering and cached HTML.

**For teams:** Editors can make contextual page changes without searching through the admin, using either direct updates or the configured approval workflow.

Evidence: [`src/Support/EditableRegionRegistry.php`](src/Support/EditableRegionRegistry.php), [`src/Actions/AuthorizeEditableRegionAction.php`](src/Actions/AuthorizeEditableRegionAction.php), [`src/Actions/ValidateEditableRegionPayloadAction.php`](src/Actions/ValidateEditableRegionPayloadAction.php), [`tests/Feature/EditableRegionEditingTest.php`](tests/Feature/EditableRegionEditingTest.php), [`docs/overview.admin.md`](docs/overview.admin.md), [`config/capell-frontend-authoring.php`](config/capell-frontend-authoring.php), [`src/Actions/UpdateEditableRegionAction.php`](src/Actions/UpdateEditableRegionAction.php), [`tests/Feature/EditRegionFieldTest.php`](tests/Feature/EditRegionFieldTest.php).

## Screens And Workflow

Screenshot contract: `docs/screenshots.json`.

![Capell app frontend authoring working on the public homepage](docs/screenshots/capell-app-frontend-authoring-working.png)

![Capell app frontend authoring working on mobile](docs/screenshots/capell-app-frontend-authoring-mobile.png)

- Frontend page with authoring enabled for admins (frontend, supplementary evidence).
- Capell app frontend authoring working on the public homepage (frontend, required evidence).
- Capell app frontend authoring working on mobile (frontend, required evidence).
- Beacon network request with admin sidebar menu open (admin, supplementary evidence).

## Technical Shape

### Service providers

- `Capell\FrontendAuthoring\Providers\FrontendAuthoringServiceProvider`

### Config files

- `packages/frontend-authoring/config/capell-frontend-authoring.php`

### Migrations

- `packages/frontend-authoring/database/migrations/2026_09_25_000001_create_frontend_authoring_field_revisions_table.php`

### Livewire components

- `EditRegionField`

### Route files

- `packages/frontend-authoring/routes/web.php`

### Extension contracts

- `EditableRegionApprovalWorkflow`
- `EditableRegionEditorSurface`

### Actions

- `AuthorizeEditableRegionAction`
- `BuildAuthoringBannerContextAction`
- `BuildBeaconResponseAction`
- `BuildEditableRegionManifestAction`
- `ClearAffectedCachedUrlsAction`
- `CollectAffectedCachedUrlsAction`
- `UpdateEditableRegionAction`
- `ValidateEditableRegionPayloadAction`

### Data objects

- `EditableRegionData`
- `EditableRegionPayloadData`

### Manifest contributions

- `route: Capell\FrontendAuthoring\Manifest\FrontendAuthoringRoutesContribution`

### Health checks

- `Capell\FrontendAuthoring\Health\FrontendAuthoringHealthCheck`

### Blade views

- `packages/frontend-authoring/resources/views/authoring/bootstrap-script.blade.php`
- `packages/frontend-authoring/resources/views/components/page-data.blade.php`
- `packages/frontend-authoring/resources/views/editor/filament-shell-assets.blade.php`
- `packages/frontend-authoring/resources/views/editor/region.blade.php`
- `packages/frontend-authoring/resources/views/livewire/edit-region-field.blade.php`

### Cache tags

- `frontend-authoring`


## Data Model

- Required tables: `frontend_authoring_field_revisions`.
- Migration files: `2026_09_25_000001_create_frontend_authoring_field_revisions_table.php`.
- Migration impact: run host migrations through the package install flow before opening package surfaces.
- Deletion/retention behaviour: Docs gap: migrations and manifest contributions do not prove a cascade, pruning command, or timed retention policy.

## Install Impact

- Required packages: `capell-app/admin`, `capell-app/core`, `capell-app/frontend`, `capell-app/html-cache`.
- Admin navigation: no admin page or resource contribution is declared.
- Admin/editor extensions: none declared.
- Permissions: `frontend-authoring.edit`.
- Public routes: loads `routes/web.php`; registers `FrontendAuthoringRoutesContribution`.
- Database changes: package migrations are declared.
- Config: `config/capell-frontend-authoring.php`.
- Settings: no package settings declared.
- Queues or schedules: none declared.
- Cache tags: `frontend-authoring`.
- Commands: none declared.

## Common Pitfalls

- Keep required Capell packages on compatible v4 releases: `capell-app/admin`, `capell-app/core`, `capell-app/frontend`, `capell-app/html-cache`.
- Run migrations before opening package resources or public routes.
- Review package configuration before production-like verification: `config/capell-frontend-authoring.php`.
- Review middleware, throttling, signatures, and public-output safety in `routes/web.php` before exposing routes.
- Keep public Blade and cached HTML free of authoring markers, model IDs, permissions, signed editor URLs, and lazy database queries.
- Custom write integrations must preserve invalidation for `frontend-authoring` cache tags.

## Troubleshooting

| Symptom | Likely cause | Check | Fix |
| --- | --- | --- | --- |
| Package surface is missing after install | Provider or manifest is not loaded | Confirm `capell.json`, package `composer.json`, and provider registration | Reinstall the package, refresh Composer autoload, and clear host caches |
| Admin screen or command fails on missing table | Package migrations have not run | Check the tables listed in `Data Model` | Run host migrations and rerun the focused package test |
| Route returns unexpected output | Route cache, middleware, or signed URL setup does not match the package route file | Check the route files listed in `Technical Shape` | Clear route cache and verify middleware before exposing public routes |
| Public output leaks unexpected state | Render data, cache variation, or authoring boundary has regressed | Check public Blade, cache tags, and public-output safety tests | Move data loading out of Blade and rerun the package public-output tests |

## Quick Start

1. Install the package: `composer require capell-app/frontend-authoring`.
2. Open `/` and confirm the public output renders without admin state.

## Next Steps

- [Package docs](docs/README.md)
- [Overview](docs/overview.md)
- [Worked extension examples](docs/extension-contracts.md)
- [Admin guide](docs/admin-guide.md)
- Configuration files: [`config/capell-frontend-authoring.php`](config/capell-frontend-authoring.php).
- [Troubleshooting](#troubleshooting)
- [Screenshot contract](docs/screenshots.json)
- [Marketplace assets](docs/assets/marketplace/)
- [Capell content language plan](../../docs/CONTENT_LANGUAGE_PLAN.md)
- [Capell documentation design system](../../docs/DESIGN_SYSTEM.md)
- [Capell and package ERD notes](../../docs/erd/capell-and-package-erds.md)
- Related packages: [Html Cache](../html-cache/README.md).
- Focused tests: `vendor/bin/pest packages/frontend-authoring/tests --configuration=phpunit.xml`.

<!-- prettier-ignore-end -->
