# Capell Frontend Authoring One Edit this page button on the public site for
signed-in staff. - Composer: `capell-app/frontend-authoring` - Keep authoring
metadata out of Blade, theme output, cached HTML, and public assets. - The
button comes only from an authenticated beacon response after page load. -
People who are not staff receive no authoring HTML, JavaScript, model IDs or
links. - There is no editing on the live page: changes are made and saved in the
admin.
