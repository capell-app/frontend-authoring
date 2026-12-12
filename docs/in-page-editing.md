# In-page Editing

Frontend Authoring gives staff who may edit a page one "Edit this page" button on the rendered frontend without putting editor metadata into public HTML. The page renders normally, the beacon runs after load, and only an authenticated staff beacon response can add the button.

## Admin Flow

1. The public page is rendered by the active frontend theme and can be served from HTML cache.
2. The frontend beacon client posts the current URL to `capell-frontend.beacon` after the page has loaded.
3. The beacon resolves the URL to `PageUrl`, checks the authenticated user, and stops unless the user is an admin.
4. For staff the beacon returns `staff: true`, plus the editor link when the user may `update` that page. The beacon script then adds one fixed "Edit this page" link, bottom right. Anyone who is not staff gets an empty response, and the script stops asking for the rest of that tab.

There is no editing on the live page. The editable-region contracts below are left over from the earlier in-page editor and are not used by the button.

## Non-admin Safety

Anonymous and non-admin users must be completely unaware that authoring exists. They receive no editor HTML, editor JavaScript, editable attributes, labels, selectors, model IDs, field paths, package hints, permissions, or signed URLs.

Do not add authoring markers to Blade, theme components, public JavaScript, or cached HTML. If a frontend package needs editable regions, register them with the authoring registry so the admin-only beacon can return them after the page has loaded.

## Built-in Regions

| Region           | Model field                    | Field type    | Default selector                         |
| ---------------- | ------------------------------ | ------------- | ---------------------------------------- |
| Page title       | `Translation.title`            | Text input    | `#main h1:first-of-type`                 |
| Page description | `Translation.meta.description` | Textarea      | `#main h1:first-of-type`                 |
| Page content     | `Translation.content`          | HTML textarea | `#main .content-component:first-of-type` |

Package-owned regions should be registered through the `capell-frontend-authoring:editable-regions` tag. Use stable selectors that already exist for presentation; do not add hidden authoring-only markers to cached markup.

Every region payload must include the current `PageUrl` ID, site ID, language ID, and a stable `regionKey`. The editor rejects signed links when the region is no longer present in the current manifest or the user no longer has permission to edit that region.

## HTML Cache Invalidation

Before saving, `UpdateEditableRegionAction` reads the `cached_model_urls` table and collects every cached URL linked to the edited model morph type and record ID. After the Filament field save, `ClearAffectedCachedUrlsAction` removes each matching cached HTML file, deletes the cache index rows for that URL, and queues warmups for affected URLs when auto-refresh is enabled.

That gives authoring enough information to refresh every cached URL that used the edited record, while the public cache still contains ordinary HTML.

## Screenshot Package Requirements

The screenshot/demo package must Composer require the full stack below before running browser screenshots. Requiring only `capell-app/frontend-authoring` can prove the service provider boots, but it does not prove that a frontend page, default beacon script, admin route, and editor iframe can work together.

```bash
composer require \
  capell-app/core \
  capell-app/admin \
  capell-app/frontend \
  capell-app/theme-foundation \
  capell-app/frontend-authoring
```

The committed screenshot manifest records the same stack in `composerRequires` so deployment can install the real frontend authoring surface before capturing screenshots.

## Browser Test Contract

The screenshot runner should execute browser checks against the installed demo site, not a Blade-only render:

| Scenario                          | Expected result                                                                                                 |
| --------------------------------- | --------------------------------------------------------------------------------------------------------------- |
| Anonymous page load               | Page renders with no authoring DOM, no authoring styles, no authoring scripts, and no authoring console errors. |
| Non-admin authenticated page load | Beacon returns an empty response; the DOM remains free of authoring UI and metadata.                            |
| Admin page load                   | Beacon returns the editor link and one button appears bottom right; it opens the page editor.                   |
| Editor without rights on the page | Beacon returns only `staff: true` and no button appears; the next page is still checked.                        |

At minimum, capture desktop and mobile screenshots for the admin page-load state and keep one network/console proof that non-admin responses did not include authoring metadata.
