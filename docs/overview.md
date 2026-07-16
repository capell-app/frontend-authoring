# Frontend Authoring

<!-- prettier-ignore-start -->

## What it does for you

Frontend Authoring lets authorised administrators edit selected page fields directly on the live site. After the page loads, an authenticated authoring beacon adds the toolbar and editable controls; anonymous visitors receive no authoring data or controls. It is best for quick, in-context edits.

## Your screens

- **The live page in edit mode**: the page itself, with editable areas highlighted.
- **The inline editor**: the panel that opens when you select an editable area.

## What you can do

- Edit a page from the live site.
- See which areas of a page are editable.
- Change content in place and save it live, or submit it to the configured approval workflow.

## Where to find it

Sign in with the Frontend Authoring edit permission and open the page on your site. Select **Show edit areas** in the authoring toolbar to turn on edit mode.

## Good to know

- The package is enabled in the host application's `capell-frontend-authoring` configuration; it has no package settings page.
- Select **Show edit areas**, then use an editable control to open the inline editor.
- Depending on the host workflow, an edit either saves live or creates a workspace preview for approval.

---

For how to use Frontend Authoring, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
