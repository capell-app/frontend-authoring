# Using Frontend Authoring

This guide is for editors who spot something to change on the live site and owners deciding whether to turn the button on. Every step uses the labels you see on screen.

## Editing from the live site

### How to open a page in the editor

1. Sign in, then open the page on your site.
2. Select **Edit this page**, bottom right. The page opens in the page editor.
3. Make and save your changes there, as you would from the admin.

The button shows only on pages you are allowed to edit. Visitors never receive it.

## Rolling out Frontend Authoring (for owners)

### How to turn the button on or off

1. Set `CAPELL_FRONTEND_AUTHORING` in the host application's environment or `capell-frontend-authoring.enabled` in configuration.
2. When it is on, signed-in staff who may edit a page see the button on that page.
3. When it is off, nobody sees it, and visitors get the same page either way.

### How the button reaches staff

1. After a page loads, the site quietly checks whether the current visitor is signed-in staff who may edit that page.
2. Only then does the page add the button.
3. Public visitors never receive this, so cached public pages stay free of any editing data.

## Troubleshooting for editors

| What you see                         | What it means                                           | What to do                                     |
| ------------------------------------ | ------------------------------------------------------- | ---------------------------------------------- |
| I don't see the button               | You are signed out, cannot edit this page, or it is off | Sign in, or ask an admin for rights to edit it |
| My change isn't showing for visitors | The page is serving a cached copy                       | Wait a moment, or clear the page cache         |
