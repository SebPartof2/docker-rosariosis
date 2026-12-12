# Next

JSON API for the Next portal (served at `/next/`).

- Endpoint: `plugins/Next/api.php?action=...`
- Auth: the RosarioSIS session cookie; teachers only for now.
- Writes need the `X-CSRF-Token` header (token from `action=session`).
- The API answers only when the plugin is activated in
  School > Configuration > Plugins.
