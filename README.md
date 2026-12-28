# Frontend Authoring

<!-- prettier-ignore-start -->

Jump from the live site to the page editor. Signed-in staff who can edit the page they are looking at see one small "Edit this page" button in the bottom-right corner. It opens that page in the admin editor. There is no editing on the live page itself.

The button appears only to people who could edit that page in the admin. Someone signed in without edit rights on that page sees nothing.

For the button to appear, open the admin first, signed in, in the same browser and on the same domain as the public site. Visitors see none of it, and nothing for it is added to the HTML they or your cache receive, because the button is requested after the page loads.

- **Price and availability:** Check current availability and price on the [Capell Marketplace listing](https://capell.app/marketplace/extensions/frontend-authoring).
- **Licence:** Published under MIT in `composer.json`.
- **Requires:** `PHP ^8.4`, `capell-app/admin ^1.0.100`, `capell-app/core ^1.0.92`, `capell-app/frontend ^1.0.72`, `capell-app/html-cache ^1.0`, `filament/filament ^5.12.1`, `spatie/laravel-package-tools ^1.14`.
- **Install:** `composer require capell-app/frontend-authoring`.

## Quick Start

1. Install the package: `composer require capell-app/frontend-authoring`.
2. Run `php artisan route:list` and verify the package routes are registered.

## For Developers

Editable-region registries, authorisation and validation Actions, signed URLs, and targeted cache invalidation keep editing behaviour outside public rendering and cached HTML.

## Configure

- **Configuration files:** `config/capell-frontend-authoring.php`.

## Limits And Pitfalls

- Install the required Capell packages at the versions in `composer.json`: `capell-app/admin ^1.0.100`, `capell-app/core ^1.0.92`, `capell-app/frontend ^1.0.72`, `capell-app/html-cache ^1.0`.
- Run migrations before opening package resources or public routes.
- Review middleware, throttling, signatures, and public-output safety in `routes/web.php` before exposing routes.
- Keep public Blade and cached HTML free of authoring markers, model IDs, permissions, signed editor URLs, and lazy database queries.
- Custom write integrations must preserve invalidation for `frontend-authoring` cache tags.

## Screens And Workflow

![Frontend page with the Edit this page button for staff](docs/screenshots/frontend-page-with-authoring-enabled.png)

![Beacon network request with admin sidebar menu open](docs/screenshots/frontend-authoring-admin-sidebar-menu-open.png)

- Frontend page with the Edit this page button for staff (frontend).
- Beacon network request with admin sidebar menu open (admin).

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

## Troubleshooting

| Symptom | Likely cause | Check | Fix |
| --- | --- | --- | --- |
| Package surface is missing after install | Provider or manifest is not loaded | Confirm `capell.json`, package `composer.json`, and provider registration | Reinstall the package, refresh Composer autoload, and clear host caches |
| Admin screen or command fails on missing table | Package migrations have not run | Check the tables listed in `Data Model` | Run host migrations and rerun the focused package test |
| Route returns unexpected output | Route cache, middleware, or signed URL setup does not match the package route file | Check the route files listed in `Technical Shape` | Clear route cache and verify middleware before exposing public routes |
| Public output leaks unexpected state | Render data, cache variation, or authoring boundary has regressed | Check public Blade, cache tags, and public-output safety tests | Move data loading out of Blade and rerun the package public-output tests |

## Upgrading

No manual steps between minor versions.

Read [CHANGELOG.md](CHANGELOG.md) before upgrading.

## Next Steps

- [Package docs](docs/README.md)
- [Overview](docs/overview.md)
- [Worked extension examples](docs/extension-contracts.md)
- [Admin guide](docs/admin-guide.md)
- Configuration files: [`config/capell-frontend-authoring.php`](config/capell-frontend-authoring.php).
- [Troubleshooting](#troubleshooting)
- [Developer reference](docs/reference.md)
- [Marketplace assets](docs/assets/marketplace/)
- [Capell content language plan](../../docs/CONTENT_LANGUAGE_PLAN.md)
- [Capell documentation design system](../../docs/DESIGN_SYSTEM.md)
- [Capell and package ERD notes](../../docs/erd/capell-and-package-erds.md)
- Related packages: [HTML Cache](../html-cache/README.md).

<!-- prettier-ignore-end -->
