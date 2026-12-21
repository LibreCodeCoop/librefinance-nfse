<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# NFS-e screen inside LibreFinance

The NFS-e screen lives in this app. With LibreFinance core 0.18.80 or later,
`ScreensListener` answers core's `LoadModuleScreensEvent`: it adds this app's
bundle (`js/main.js`) and style (`css/main.css`) to the LibreFinance page.
The bundle registers one screen in `OCA.LibreFinance.moduleScreens`
(core `docs/MODULE_SCREENS.md`):

- id `nfse`, the id of core's "Brazilian NFS-e" menu entry, which belongs to
  this module, so the app's screen takes that entry's place;
- group `financeTax`, icon `fiscal`;
- `mount(element, context)` mounts the same Vue app as this app's own page,
  for `context.spaceId`, without its page header.

Core lists the screen only where the workspace has the `librefinance_nfse`
module enabled. Every read and write still goes through this app's API, which
checks the workspace role.

The app's own page (`/apps/librefinance_nfse/?spaceId=`) stays available and
uses the same bundle. An older core never dispatches the event, so nothing
changes there.

All style rules are prefixed with `lfn-`, so loading the style on the
LibreFinance page affects only this screen.

## Tests

`npm test` runs the screen tests in `tests/frontend` (Vitest in jsdom, fake HTTP layer, synthetic data only).
