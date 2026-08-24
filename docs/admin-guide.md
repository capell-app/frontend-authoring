# Using Frontend Authoring

This guide is for authorised editors who make quick edits on the live site and owners deciding where in-context editing fits. Every step uses the labels you see on screen.

## Using Frontend Authoring (editor how-to)

### How to edit a page from the live site

1. Sign in with the `frontend-authoring.edit` permission, then open the page on your site.
2. Select **Edit page** in the authoring dock (bottom-right of the page) to turn on **Edit mode**. Editable areas are highlighted.
3. Select an editable control to open the inline editor.

### How to change content and save

1. With an area open, change the text or content.
2. Save your change. The confirmation tells you whether it saved live or was submitted as a draft for approval.
3. If you don't want to keep it, close the editor and discard the unsaved changes instead.

### How to finish editing

1. Close the inline editor when you are done, then select **Edit page** again in the dock to turn editing off.
2. The authoring controls disappear from your view; visitors never receive them.

## Rolling out Frontend Authoring (for owners)

### Turn on first

- **In-context edits for trusted admins.** Use it for small text and content fixes where seeing the page helps.

### How to turn inline editing on or off safely

1. Set `CAPELL_FRONTEND_AUTHORING` in the host application's environment or `capell-frontend-authoring.enabled` in configuration.
2. When it is on, only signed-in admins see editing controls.
3. When it is off, public visitors get the same plain page either way, with no editing controls exposed.

![Confirm authoring can be turned on or off without exposing controls to public visitors.](screenshots/frontend-authoring-enabled-disabled-configuration-proof.png)

### How editing controls reach admins

1. After a page loads, the site quietly checks whether the current visitor is a signed-in admin.
2. Only when that check confirms an admin does the page add the editing controls.
3. Public visitors never receive this, so cached public pages stay free of any editing data.

![Verify the background check returns editing data only for signed-in admins.](screenshots/beacon-network-request.png)

### Add when needed

| Need                               | Enable                                 |
| ---------------------------------- | -------------------------------------- |
| Quick fixes without the full admin | Inline editing on selected page fields |
| Bigger structural changes          | The full page editor in admin instead  |

### Don't enable yet

- Don't use inline editing for large layout changes. It is best for small, in-place edits; use the page editor for structure.

### Who does what

| Role       | First useful screen                               |
| ---------- | ------------------------------------------------- |
| Editor     | The live page with **Edit page** turned on         |
| Site owner | Decide which pages and editors use inline editing |

## Troubleshooting for editors

| What you see                         | What it means                                                                 | What to do                                                           |
| ------------------------------------ | ----------------------------------------------------------------------------- | -------------------------------------------------------------------- |
| I don't see edit areas on the page   | You lack the authoring permission, authoring is disabled, or edit mode is off | Sign in with the authoring permission and select **Edit page**      |
| My change isn't showing for visitors | The page is serving a cached copy                                             | Wait a moment, or clear the page cache                               |
| I can't edit part of the page        | That area isn't set as editable                                               | Use the full page editor for areas that aren't editable inline       |
| I changed the wrong thing            | The edit isn't saved yet                                                      | Close the editor and discard the unsaved changes before saving       |
