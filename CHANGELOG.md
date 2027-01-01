# Changelog

All notable changes to `capell-app/frontend-authoring` will be documented in this file.

## Unreleased

- **Edit this page** opens the details of the page. The visual editor is one button further, for a page built from sections.
- The title is not offered for editing on the page where its big heading is formatted, because visitors would go on reading the old words. An editor that is already open says to change both in the page form. Every other page is edited as before.
- The editor on the live page is gone from the code as well. Its button went on 10 December, and nobody could open it since. What is left is **Edit this page**, which opens the page in the admin. With the editor go the permission `frontend-authoring.edit`, the settings `selectors` and `workflow`, the address `/authoring/regions/...` and the contracts for editable regions. The table `frontend_authoring_field_revisions` stays for now; nothing reads it.
- HTML Cache is no longer needed for this extension.
- Diagnostics no longer reports faults of the editor that was taken out.
- **Edit this page** comes back on the next page after a server fault. One fault used to hide it until the tab was closed.
- **Edit this page** is written in the language the person chose for the admin. It followed the language of the application.
- The Marketplace listing describes the one **Edit this page** button. It still promised a pop-up editor on the live page.
- **Edit this page** opens a page built from sections in the visual editor, when Layout Builder is installed and the person may use it. Other pages open in the page form as before.
- Opening an edit link after your admin session has ended now takes you to sign in. It used to be an error page on a site without a route named `login`.
- Editing a live article in place needs the publish right, as it does for a page, and keeps a version of the article. Before, anybody who could edit the article could change it there.
- The inline editor now says when a save did not go through, and keeps the edit. A validation error or a save conflict shows a notice above the field, and a failed request (an expired session, a server error, no connection, no permission) shows a notice in the editor instead of Livewire's reload prompt. The conflict message now says someone else saved first.
- Inline editing no longer offers the page content region on block-structured pages, sanitises saved content HTML with the public renderer's policy, leaves the live field revision alone when a save only creates a pending approval, gives the meta description its own `selectors.meta_description` anchor, lets optional fields be cleared, and loads cached URL rows and contributed region records in batches. The `html_policy` config key is removed.
- Moved Frontend Authoring into the free Foundation tier: the manifest now declares `free` tier, free licence and first-party support, and no paid package is needed to use in-page editing.
- Made the public beacon session-free for visitors without an existing session cookie, removed the unused CSRF token response, and declared the post-load authoring bridge cache-safe so anonymous HTML cache hits remain viable.
- Added a bundled Spanish `authoring.php` locale and key-parity coverage against English strings.
- Added optional per-region permission requirements so package-supplied editable regions can be filtered by granular Gate abilities.
- Added a built-in `media` editor surface and registered it beside the existing field surface, with manifest/controller coverage for package-supplied media regions.
- Replaced editable-region field/type/surface/status string comparisons with backed enums while preserving the public payload values used by signed editor URLs.
- Extracted beacon response assembly into `BuildBeaconResponseAction` so the controller delegates admin manifest, page resolution, origin checks, and script rendering to an Action.
- Added translated Diagnostics messages and focused failure-mode coverage for the real `FrontendAuthoringHealthCheck` probes.
- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.

## 2026-06-03

- Replaced the stub `FrontendAuthoringHealthCheck` with real probes (beacon route registration, registry/signer resolvability, configuration readability, and signing-secret availability) so the `critical` diagnostics severity reflects actual surface health.
- Documented the signed-payload editor flow: HMAC-signed region payloads (`EditableRegionSigner`) drive the `auth`+`signed` edit route and are re-validated against the live manifest on load and save.
- Documented beacon origin hardening: the beacon returns an empty response for anonymous users, non-admins, cross-origin requests, and posted-URL/origin mismatches before any database work.
- Documented the optional approval-workspace save flow used when inline edits are routed through publishing for review.
- Sharpened marketplace and composer copy to outcome-led messaging and promoted real desktop and mobile authoring captures into the marketplace screenshots.
- Added a focused `EditableRegionSigner` unit test covering tampered and malformed payload rejection.
- Removed a stray duplicate screenshot asset nested under `packages/frontend-authoring/` inside the package.
