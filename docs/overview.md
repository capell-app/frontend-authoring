# Frontend Authoring

<!-- prettier-ignore-start -->

Fix a typo in a page's title or text where you spot it on the live page, without finding the page in the admin first. Signed-in staff see a small panel with the page name and an Edit page button. Switch it on and edit buttons appear beside the page title and main text. Click one, change the words in a pop-up editor, save, and the public page is refreshed.

You can edit a field if you could edit that page in the admin. Pages written as plain content offer the main text. Pages built from blocks offer only the title and page description. If someone else changed a field after you opened it, your save is refused with a message about the conflict.

For the panel to appear, open the admin first, signed in, in the same browser and on the same domain as the public site. Visitors see none of it, and nothing for it is added to the HTML they or your cache receive.

Click the page name on the panel to see when the page was last updated and by whom, and whether the public copy is cached.

## What it does

Frontend Authoring lets authorised administrators edit selected fields while viewing the public site. Anonymous HTML and the shared cache contain no authoring script. For an authorised administrator, response middleware adds the beacon script after shared-cache rendering and marks the response private and non-cacheable. After the page loads, the browser calls an authenticated beacon and only that response can add the authoring dock, editable-region metadata, and signed editor links.

## Setup requirements

Install Admin, Core, Frontend, and HTML Cache first. Frontend Authoring installs a field-revision table and has no settings screen. Its host configuration controls whether it is enabled, the page selectors, and whether compatible edits require approval:

- `CAPELL_FRONTEND_AUTHORING` enables the beacon runtime and defaults to true;
- `CAPELL_FRONTEND_AUTHORING_REQUIRE_APPROVAL` enables the Publishing Studio path and defaults to false; and
- `CAPELL_FRONTEND_AUTHORING_WORKSPACE_NAME` names approval workspaces.

Installing the package creates the `frontend-authoring.edit` permission and gives it to the super admin role. Grant it to any other role that should edit regions, or rely on the underlying record's `editContent`/`update` ability for the requested page. The package's fallback gate adds no rule of its own, so a user with neither is denied. Being recognised as an administrator is necessary but does not grant edit regions by itself. Package-supplied regions can require additional gates too.

The administrator's session cookie must be valid on the public site's origin. The beacon deliberately starts only an existing session; it does not create a guest session or cookie. There is no queue worker or scheduler requirement.

## Edit a page

Sign in as an administrator, open the enabled public Page URL on the same origin, and select **Edit page** in the authoring dock. The built-in regions are the current language's page title, meta description, and content. Other packages can register more regions. A region appears only when its gate allows it, its record still matches the current editable manifest, and its configured CSS selector matches the rendered page.

Select a control to open its editor. Editor URLs require authentication, admin access, an unmodified payload, and a temporary Laravel signature; the URL expires after 15 minutes. Reload the public page to obtain fresh controls when a link expires or the page, language, site, selector, or region registration has changed.

The editor rechecks the current page identity, site, language, region definition, and permissions on mount and again on save. Fields are required and limited to 65,535 characters. The default regions write only `title`, `content`, or a registered `meta.*` path; a signed payload cannot be changed to expose another model field.

## Live save versus approval

With approval disabled, Save writes the live record immediately. Frontend Authoring then finds every HTML-cache URL indexed against that record and clears it; the current URL is requested for refresh, while other affected URLs follow the host's automatic cache-refresh setting. If the edited content is reused on several pages, the cleared count can be greater than one. Reload and verify the public result when cache infrastructure reports an error.

With approval enabled, the package uses Publishing Studio only for records that expose a `workspace_id` boundary. It creates a new workspace for the edit, copies the value into that workspace, submits it for approval, and redirects the administrator to a workspace preview. Live content and live HTML cache are not changed by that save. Publishing Studio must be installed, its tables available, and that model registered for workspaces; otherwise the save is rejected with HTTP 409. Records without a workspace boundary still save live even when approval is enabled, so verify each contributed region before relying on approval as a universal gate.

Approval submission failures are surfaced rather than silently publishing live. Review the new workspace and its status before retrying, because a failed request may have created workspace state before the approval step failed.

## Content safety boundary

Page content HTML is sanitised with the same policy the public renderer applies before it is stored, so scripts, frames and event handlers are removed even when the editor holds the edit permission without being a super-admin. Block-structured pages are not offered for inline content editing; use the page editor for those.

Anonymous visitors and authenticated non-admin users receive an empty beacon response with no authoring script, selectors, model IDs, fields, permission names, or signed URLs. Guests also receive no session cookie from the beacon. The beacon is CSRF-exempt so it can compose with cached public HTML, but it accepts only same-origin requests and posted URLs and is throttled to 60 requests per minute. The editor route remains authenticated and signed.

Keep `APP_KEY` stable because it signs the encoded region payloads and Laravel editor URLs. Rotating it invalidates outstanding links, which is safe but requires administrators to reload the page.

## Troubleshooting

- No dock: confirm the package and runtime flag are enabled, the administrator session cookie reaches the public origin, and the beacon URL is same-origin.
- Toolbar but no edit controls: confirm `frontend-authoring.edit` or record update permission, the current language has an enabled Page URL and translation, and the configured selectors match the theme markup.
- HTTP 403: the user is not an accepted administrator, the gate now denies the region, or its signed/encoded manifest is stale or modified. Reload rather than reusing the URL.
- HTTP 404 from the beacon: its posted URL did not resolve to a configured Site Domain.
- HTTP 409 on save: approval was requested but Publishing Studio or the model's workspace registration is unavailable.
- HTTP 422 or 429 from the beacon: the posted URL failed validation or the per-minute throttle was exceeded.

The package stores no separate authoring history. Direct-save history and audit behaviour belong to the edited model; approval history belongs to Publishing Studio.

---

For how to use Frontend Authoring, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
