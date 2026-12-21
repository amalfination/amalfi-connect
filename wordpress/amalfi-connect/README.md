# Amalfi Connect (WordPress plugin)

Built by cyan. Status: **alpha**. Licence: GPL-3.0-or-later.
Needs WordPress 6.0+, PHP 8.1+; sync needs CiviCRM 6.x in the same WordPress.

**Phase 1 and Phase 2 of the sign-in design** (Amalfination's internal design, sections 4, 8 and 9):
connection, sync and links (Phase 1), and the signed one-click hand-off with link revocation
(Phase 2, from 0.2.0). The hand-off does nothing until BOTH a site administrator picks roles here
AND a campaign Admin switches it on in Amalfi.

## What it does

1. **Sync.** Detects CiviCRM in the same WordPress. Installs and enables our CiviCRM extension
   `org.amalfination.webhook` (in `extension/` of this repository), then points it at
   `<Amalfi address>/api/v1/webhooks/civicrm/cib/<campaign id>` and switches it on. The extension
   queues CiviCRM changes and sends them, signed with HMAC-SHA256 (`X-CIB-Signature`).
2. **Menu.** An **Amalfi** admin menu. Feature links (Doorknocking, Maps, Volunteers, Website,
   Comms) open whole Amalfi pages in the browser; nothing from Amalfi is rebuilt in PHP. Only
   features switched on for the campaign get a link.
3. **Status.** Connected campaign, connection state, extension state, sync queue, links shown,
   one-click sign-in state, roles allowed, a clock warning, and link revocations still waiting.
4. **One-click sign-in (Phase 2).** See below.

## One-click sign-in (hand-off)

**Who sees the links.** A new capability, `amalfi_handoff`. On **Amalfi > Settings**, under
"One-click sign-in to Amalfi", tick the roles that may use it. Nobody holds it until you do (the
choice is kept and re-applied if the plugin is activated again). Holders see the Amalfi links in the
admin menu (people without `manage_options` get their own small AmalfiNation menu), in the toolbar,
and wherever the shortcode is used:

    [amalfi_link page="doorknocking"]Door knocking[/amalfi_link]

The shortcode shows nothing to signed-out people, to people without the capability, or for a page
Amalfi does not offer the campaign. Administrators without the capability keep the Phase 1 links.

**What a click does.** Every link is the site's own address, `<home_url>/?amalfi_handoff=<page>&_wpnonce=<nonce>`,
never `wp-admin`: Amalfi checks that the hand-off form comes from the connected site's origin, and
the admin address can be on another host (www and apex, a separate admin host, a domain-mapped
subsite). Drawing a page never makes a token. On the click the plugin checks, in order: the person
is signed in; the page is one Amalfi offers; the WordPress nonce for that page; that the person's
OWN roles and capabilities on this site grant `amalfi_handoff` (a super admin's blanket pass and
capabilities added by filters do not count); and, on multisite, that the person is a member of
THIS site. If Amalfi has one-click sign-in off for this connection (its
`/connection` answer, cached 5 minutes), the browser goes to the Phase 1 link. Otherwise the plugin
signs a hand-off token there and then and answers a page that posts it to `<Amalfi>/wp/handoff`
straight away (with a visible Continue button in case the script does not run). That page is sent with
`Cache-Control: no-store`, `Referrer-Policy: strict-origin-when-cross-origin` (also as a meta tag;
never `no-referrer`, which makes browsers send `Origin: null`, which Amalfi refuses), no framing,
and a Content-Security-Policy allowing only its one inline script.

**The token** (`typ` `amalfi-handoff+jwt`, Ed25519, signed with this site's connection key):
`iss` (connection id), `aud` (`<Amalfi>/wp/handoff`), `iat`, `exp` (60 seconds later), `jti`
(random, single use), `sub` (the WordPress user id), `page` (page key), `wp_site` (`home_url()`) and,
when it is a plausible login, `wp_login` (shown on Amalfi's one-time link confirmation page). It
carries no email address and no CiviCRM contact id; Amalfi refuses a token that does. A token is
not a sign-in by itself: the first time on each browser the person links their WordPress login to
their Amalfi account with Google or Microsoft, and the browser is remembered for 90 days.

**Revocation.** The plugin asks Amalfi to revoke a person's link (`POST /api/v1/wp/links/revoke`
with `{"wordpress_user_id":"42"}`, signed like every other call) when that person is deleted
(`delete_user`, `wpmu_delete_user`), removed from the site (`remove_user_from_blog`), or stops
holding `amalfi_handoff`: a role change (`set_user_role`, `remove_user_role`), a capability taken
from them directly (any change to their capabilities), or the capability taken from their ROLE
(unticking it on the settings page or with any role editor; every user of that role who no longer
holds it). Each waiting revocation is its own option (`amalfi_connect_revoke_<user id>`), so
concurrent requests never lose one another's. A few are sent at the end of the page load that
caused them; the hourly WP-Cron job sends the rest until the queue is empty or 20 seconds are
spent, stopping early if Amalfi cannot be reached. What is still waiting is shown on the status
page with its last error (there is also a "Send waiting link revocations now" button).

**The hourly check.** Hooks can miss a change (the plugin not loaded where a network
administrator acted, the plugin switched off at the time, a role editor that bypasses the usual
writes). So everyone handed off from this site is recorded when the token is made
(`amalfi_connect_minted_<user id>`), and the hourly job re-checks each of them: the user still
exists, is still a member of this site on multisite, and still holds `amalfi_handoff` from their
own roles and capabilities. Anyone who fails is queued for revocation and forgotten.

**Multisite: network-activate the plugin.** Otherwise a change made in the network admin while the
plugin is not loaded there is only caught by the hourly check. The status page warns when the
plugin is not network-activated.

Revocation only happens while the site is connected. A disconnect that Amalfi confirms revokes
every link of the connection there and clears the queue; one Amalfi did not confirm (unreachable)
keeps the queue and the status page asks you to have an Amalfi administrator disconnect the site.

**Clock.** Signed requests and hand-offs allow 60 seconds of clock difference. The status page
compares Amalfi's `server_time` with this server's clock and warns beyond 30 seconds.

## Install

1. Build a release zip: `bin/bundle-extension.sh` copies the extension into `bundled/` (git-ignored),
   then zip the `amalfi-connect` folder. Upload via Plugins > Add New > Upload.
2. Activate. Activation contacts nobody; it only stores default settings.
3. An Amalfi administrator creates a connection code in Amalfi (Settings, WordPress connection):
   `AMC-` and 24 characters, one use, 15 minutes.
4. **Amalfi > Settings**: paste the code and press **Connect to Amalfi**. The plugin creates an
   Ed25519 key pair on this site and registers the public key. The connection stays **pending**
   and the page shows six **key words**: an Amalfi administrator must TYPE those words in Amalfi
   (Settings, WordPress connection) to confirm. The plugin works the words out from its own key and
   refuses an Amalfi answer that gives different ones. The site address must be https. Then press **Check connection** (status becomes Connected).
5. Press **Install the CiviCRM extension**, then **Set up sync**. Set up sync asks Amalfi for a
   NEW webhook secret (the old one stops working) and hands it to the extension.

**wp-config.php.** Define `AMALFI_KEY` (a long random string) so the stored private key is
encrypted under it; without it the site's `AUTH_KEY` and `SECURE_AUTH_KEY` salts are used, and if
those change the plugin needs a new code. Define `CIVICRM_CRED_KEYS` (CiviCRM) or the sync secret
is stored as plain text in the CiviCRM database. The plugin warns on its pages when either is missing.

**If the extension cannot be installed automatically** (no bundled copy, or the extensions
directory is not writable), the plugin says so. Then: copy the folder `org.amalfination.webhook` into
CiviCRM's extensions directory (WordPress default `wp-content/uploads/civicrm/ext/`), open CiviCRM
**Administer > System Settings > Extensions**, click **Refresh**, install **Amalfination Webhook
Sender** (or from a shell: `cv api3 Extension.refresh` then `cv api3 Extension.install keys=org.amalfination.webhook`), and press the install button again. Cron must run every minute (see the extension README).

## What data leaves the site, and where it goes

- **From this plugin** to the Amalfi address you set (https only), signed with this site's key
  (no secret is sent): on Connect, the code, this site's address (`home_url()`), the PUBLIC key,
  plugin, WordPress and CiviCRM versions; then signed requests to read the features list (cached
  5 minutes), check status, ask for a webhook secret, rotate the key (automatically every 90 days
  when you press Check connection) and disconnect (also on uninstall). Menu links send the browser to
  `<Amalfi>/wp/open?c=<connection id>&page=<page>`. No user data is sent in Phase 1.
- **Phase 2, only once an administrator picked roles AND Amalfi switched it on:** on a click, the
  browser posts the hand-off token above (WordPress user id, login, page key, site address) to
  `<Amalfi>/wp/handoff`. The plugin sends Amalfi the WordPress user ids whose links must be revoked.
- **From the CiviCRM extension** (once sync is on): changes to Individuals' contact details,
  tags, groups, events, participants and contributions go to the webhook address above. The full
  list, and what is never sent, is in the extension's README.
- **Stored in WordPress options:** Amalfi address; connection id, key id, campaign name and id,
  fingerprint, status; the private key, **encrypted** (never plain). Phase 2: the roles chosen for
  one-click sign-in (`amalfi_connect_handoff_roles`), the `amalfi_handoff` capability on those roles,
  user ids waiting for revocation (`amalfi_connect_revoke_<id>`), user ids handed off from this
  site with the time (`amalfi_connect_minted_<id>`, for the hourly check), and Amalfi's
  `/connection` answer cached for 5 minutes. The webhook secret is passed
  straight to CiviCRM, which stores it (encrypted when the site has CiviCRM credential keys).
- Nothing is sent to anyone else. No analytics.

## Multiple campaigns

- **One WordPress site per campaign** is supported. Each site keeps its own connection.
- **A WordPress multisite network** where every site has its own CiviCRM is supported. Deleting the
  plugin from the network admin disconnects every site that is connected (best effort, one site's
  failure does not stop the others), switches each site's CiviCRM extension off where it sends to
  that site's own campaign, and deletes each site's plugin options.
- **Several campaigns sharing one CiviCRM is NOT supported.** The CiviCRM extension has a single
  target and secret and queues every contact, so a second campaign would either receive the first
  campaign's contacts or silently take its sync away. Set up sync therefore refuses, naming the
  campaign and host the CiviCRM already sends to. If that other campaign is truly gone, a CiviCRM
  administrator clears the target in CiviCRM (Administer > System Settings > Amalfination Webhook)
  and you press Set up sync again. Re-running Set up sync for the same campaign always works.

## Known gaps

- "Last delivery" time: the extension deletes a row once sent and keeps no last-success time, so the
  status panel shows the sync job's last run and queue counts instead. A true last-delivery time
  needs a small extension change or an Amalfi-side value.
- Deactivating does not disconnect (only uninstall does), so routine plugin updates cannot drop the connection.
- Phase 2 has unit tests only (PHPUnit, no WordPress). The menu, toolbar, shortcode, the
  front-end click handler, the hourly check and the revocation hooks have NOT yet been run inside a real WordPress
  or against a live Amalfi.
- Multisite: the revocation hooks run only where the plugin is loaded; without network activation
  such a change waits for the hourly check (see above).
- Roles defined only in memory (the `user_roles` option is not written) are not seen by the
  hooks or the hourly check, which read the stored roles.
- Sync-stop is best effort on the CiviCRM side: the plugin switches the extension's sending off and
  clears its stored secret through CiviCRM's settings API, and says so on the status page if that
  fails. That call was covered by unit tests and not separately re-run against a live CiviCRM after
  the 2026-12-18 test.

**Tested.** End to end on WordPress 7.2 with CiviCRM 6.21.2 against a live Amalfi server on
2026-12-18: connect, fingerprint confirmation, sync set-up, contact, phone and tag delivery, and
disconnect stopping deliveries.

Disconnect: when sync is stopped the plugin also switches the CiviCRM extension's sending off and
removes its secret, so edits in CiviCRM are no longer queued and refused. Uninstall does the same,
but only when the extension sends to this site's own campaign (so it never switches off sending
that belongs to another campaign). The extension stays installed. Pressing **Install the CiviCRM extension** on an installed extension
upgrades it when the plugin carries a newer version (it swaps the folder in one step, then runs
CiviCRM's refresh and upgrade).

Disconnect: only a confirmed connection can also stop CiviCRM sync (Amalfi replaces the webhook
secret, so deliveries are refused); a pending one cannot, so the option is not offered and the
plugin says sync was left running. Amalfi's reply (`sync_stopped`, `sync_stop_error`) is shown in
plain words. Local state is cleared in every case.

## Development

```
docker run --rm -v "$PWD":/app -w /app jitesoft/phpunit:8.3 phpunit    # no WordPress needed
# tests/fixtures/a110_wordpress_vectors.json is the server's own fixture (see tests/fixtures/README.md)
```

Uninstalling the plugin deletes its options (including the Phase 2 ones), removes `amalfi_handoff`
from every role and clears its scheduled job. It leaves the CiviCRM extension installed (removing it
would stop sync silently); uninstall that in CiviCRM if wanted.
