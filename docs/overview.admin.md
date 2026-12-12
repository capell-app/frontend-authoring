## What it does

Frontend Authoring gives signed-in staff one small **Edit this page** button on the public site, fixed to the bottom right, that opens the page in the page editor. It appears only for people who may edit that page. Anonymous HTML and the shared cache contain no authoring script. For a signed-in administrator, response middleware adds the beacon script after shared-cache rendering and marks the response private and non-cacheable. After the page loads, the browser calls an authenticated beacon, and only that response can add the button.

## Setup requirements

Install Admin, Core, Frontend, and HTML Cache first. Frontend Authoring has no settings screen. `CAPELL_FRONTEND_AUTHORING` turns the beacon on or off and defaults to true.

The button appears when the signed-in user is an administrator and the page's `update` policy allows them to edit that page. Rights can differ from page to page, so the browser keeps asking on each page while the user is staff.

The administrator's session cookie must be valid on the public site's origin. The beacon starts only an existing session and never creates a guest session or cookie. There is no queue worker or scheduler requirement.

## Edit a page

Sign in as an administrator, open the public page on the same origin, and select **Edit this page**. The page opens in the page editor, where all changes are made and saved.

## Safety boundary

Anonymous visitors and authenticated non-admin users receive an empty beacon response with no script, page data, model IDs or links, and the browser stops asking for the rest of that tab. Staff who cannot edit the page receive only a marker that keeps the browser asking on later pages. Guests receive no session cookie from the beacon. The beacon is CSRF-exempt so it can compose with cached public HTML, but it accepts only same-origin requests and posted URLs and is throttled to 60 requests per minute.

## Troubleshooting

- No button: confirm the package and runtime flag are enabled, the administrator session cookie reaches the public origin, the beacon URL is same-origin, and the user may edit that page.
- HTTP 404 from the beacon: its posted URL did not resolve to a configured Site Domain.
- HTTP 422 or 429 from the beacon: the posted URL failed validation or the per-minute throttle was exceeded.
