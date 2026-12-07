<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# YouTube Integration

YouTube Integration providing an inline video player for link previews, a smart picker and search provider for searching YouTube videos, channels, and playlists.

## Configuration

Set an API key in the Administration settings -> Connected Accounts -> YouTube Integration section to allow the search and smart picker

Note: The search and smart picker functionality is disabled by default. Users can opt-in to enable them from their respective settings.

### Audit log

When the **admin_audit** app is enabled, the app writes these actions to the audit log. On Nextcloud 36 and later, the operation is in the `data.operation` field of the entry.

| Operation | Written when |
|---|---|
| `integration_youtube.admin_config.updated` | An admin changed the API key in the "Connected accounts" admin section. Only the name of the setting, `token`, is written, never the key. |

## Screenshots

Smart Picker
![Smart Picker](img/screenshot1.png)

Unified Search
![Unified Search](img/screenshot2.png)

Reference Provider
![Reference Provider](img/screenshot3.png)

## Note

YouTube embed feature does not work if the "Referrer" header is stripped by the browser adblockers.
