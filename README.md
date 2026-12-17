# Amalfi Connect

Connect a WordPress + CiviCRM campaign site to [Amalfination](https://amalfination.com).

| Folder | What it is |
|---|---|
| [`wordpress/amalfi-connect/`](wordpress/amalfi-connect/) | WordPress plugin. Connects the site to an Amalfi campaign, sets up CiviCRM sync, and adds menu links that open Amalfi pages. |
| [`extension/org.amalfination.webhook/`](extension/org.amalfination.webhook/) | CiviCRM extension. Queues CiviCRM changes and sends them to Amalfi, signed with HMAC-SHA256. The plugin installs it for you. |

Status: **alpha**. Needs WordPress 6.0+, PHP 8.1+ and CiviCRM 6.x in the same WordPress.

## How it works

1. An Amalfi administrator creates a one-time connection code (`AMC-…`, 15 minutes).
2. A WordPress administrator pastes it into **Amalfi > Settings**. The plugin makes an Ed25519 key
   pair on the site and registers the public key with Amalfi.
3. The plugin shows six key words. The Amalfi administrator types them into Amalfi to confirm the
   connection, so a code intercepted in transit cannot connect someone else's site.
4. The plugin installs the CiviCRM extension and asks Amalfi for a webhook secret. From then on,
   CiviCRM changes reach Amalfi.
5. The plugin adds menu links for the Amalfi areas the campaign has switched on (door knocking,
   maps, volunteers, website, comms). Each link opens the whole Amalfi page.

Every request the plugin makes to Amalfi is signed with its private key (compact JWS, 60-second
lifetime, single use, bound to the method, address and body). See each folder's README for setup
detail.

## Running the tests

Both test suites are pure unit tests: no WordPress, CiviCRM or database needed.

```sh
cd wordpress/amalfi-connect && composer install && vendor/bin/phpunit
cd extension/org.amalfination.webhook && phpunit   # PHPUnit 10 or later
```

## Licence

GPL-3.0-or-later. See [LICENSE](LICENSE).

Contributions are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md). Report security problems
privately: see [SECURITY.md](SECURITY.md).

<sub>Built by cyan.</sub>
