# Amalfination Webhook Sender (`org.amalfination.webhook`)

Sends changes made in CiviCRM to one HTTPS address (a "webhook"), so that Amalfination, or any
receiver that speaks the same format, learns about new and changed contacts, tags, groups, events,
participants and contributions within about a minute.

- Works on CiviCRM 6.x: Standalone, WordPress, Drupal and Backdrop. No CMS-specific code.
- Never sends from inside a save. A change is written to a queue when it is committed, and a
  scheduled job sends the queue. If the destination is slow or down, CiviCRM is not affected.
- Signs every message with a shared secret (HMAC-SHA256), retries with backoff for up to 24 hours,
  and lists anything it gave up on.

Status: **alpha** (1.0.0-alpha1). Tested end to end on CiviCRM 6.20.0 Standalone, and on WordPress
7.2 with CiviCRM 6.21.2 (2026-12-18, driven by the Amalfi Connect plugin against a live Amalfi
server: contact, phone and tag delivery). Not yet run on Drupal, and not yet run with CiviVolunteer
installed.

---

## 1. Install

1. Copy the folder `org.amalfination.webhook` into your CiviCRM extensions directory
   (**Administer > System Settings > Directories > CiviCRM Extensions Directory**; on Standalone
   usually `ext/`, on WordPress usually `wp-content/uploads/civicrm/ext/`).
2. **Administer > System Settings > Extensions**, click **Refresh**, find
   **Amalfination Webhook Sender**, click **Install**.
   Or from a shell: `cv ext:enable org.amalfination.webhook`.

Installing creates one table (`civicrm_amalfi_webhook_outbox`) and one scheduled job
(**Send Amalfination webhook queue**). Nothing is sent until you switch it on (section 2).

**Cron must be running.** The scheduled job runs on every cron run; run CiviCRM's cron every
minute (see the CiviCRM documentation, "Managing Scheduled Jobs").

**Only Production sites send, by default.** When the site's **Environment** setting
(**Administer > System Settings > Debugging and Error Handling**) is not **Production**, CiviCRM
runs no scheduled job, this one included, unless the job's parameters say
`runInNonProductionEnvironment=1`. This extension keeps that default on purpose: a staging or
development copy of a live CRM usually still holds the live target URL and secret, and must not
send its test edits to a real campaign. Changes are still queued there, and the settings and queue
pages show a notice saying the job will not run. On a test site that should send:
**Administer > System Settings > Scheduled Jobs**, edit **Send Amalfination webhook queue**, and
put `runInNonProductionEnvironment=1` in **Command parameters**. Or send by hand with
`cv api4 AmalfiWebhook.run`, which is not subject to that rule.

## 2. Configure

**Administer > System Settings > Amalfination Webhook** (`civicrm/admin/amalfiwebhook`). You need
the **administer CiviCRM** permission.

| Field | What to enter |
|---|---|
| Send changes to the webhook | Tick to start. Untick to stop queueing and sending. |
| Target URL | The address you were given, e.g. `https://amalfination.com/api/v1/webhooks/civicrm/cib/<your division id>`. Must start with `https://` (`http://` is accepted only for `localhost`, for testing). No user name or password in it. |
| Shared secret | The webhook secret you were given, at least 32 characters. It is never shown again (the page says only "set (N characters)"). Leave the field empty to keep the stored secret; type a new one to replace it. How it is stored: see below. |
| Entities to send | Which kinds of record to send. See section 3. |

**How the secret is stored.** As a CiviCRM setting, run through CiviCRM's credential encryption
(`crypto.token`, the same as the SMTP password). It is encrypted in the database only when the site
has credential keys (`CIVICRM_CRED_KEYS` in `civicrm.settings.php`). CiviCRM's installer creates
one; a site whose settings file has none stores the secret as plain text, like any other setting.
Either way, anyone who can read the database AND the settings file can recover it.

**One destination.** Version 1 sends to one address with one secret. To send to two receivers,
put a relay in front of them.

## 3. What is sent

Every message is a JSON object, POSTed with `Content-Type: application/json`:

```json
{"entity": "Individual", "action": "update", "id": 123,
 "data": {"id": 123, "first_name": "...", "email_primary.email": "...", "is_deleted": false},
 "event_id": "6f1c2b9e-...", "occurred_at": "2026-12-10T03:21:00Z", "sent_at": "2026-12-10T03:21:04Z",
 "schema": 1, "site": "https://crm.example.org"}
```

- `entity`, `action` (`create`, `update` or `delete`), `id`, `data`: the Campaign In A Box format.
- `data` is the record **as it is when the message is sent** (an APIv4 read), not as it was at
  the time of each change, so a late or repeated message can never put old values back.
- `event_id` (a new one per message), `occurred_at` (when the change was saved), `sent_at` (when
  this attempt was sent), `schema` (1), `site` (this CiviCRM's address).
- Header `X-CIB-Signature`: lower-case hex HMAC-SHA256 of the exact request body, keyed with the
  shared secret. Because `sent_at` and `event_id` are inside the signed body, a receiver can refuse
  old or repeated messages.

| Entity | Sent by default | `data` holds |
|---|---|---|
| Individual | yes | id, contact type and sub-type, first, last and display name, primary email, primary phone, primary address (street, city, postcode, state), `is_deleted` |
| Email | yes | id, contact id, email, is primary |
| Phone | yes | id, contact id, phone, is primary |
| Address | yes | id, contact id, is primary, street, city, postcode, state |
| Tag | yes | id, name, label, description, parent, used for (contact tags only) |
| EntityTag (a tag on a contact) | yes | id, `entity_table` (always `civicrm_contact`), contact id, tag id |
| GroupContact | yes | id, group id, contact id, status |
| Event | yes | id, title, summary, description, start and end, type, maximum participants, active, show location, venue address |
| Participant | yes | id, event id, contact id, status, role, registration date |
| Contribution | yes | id, amount, currency, received date, status, contact id, contact display name, contact primary email |
| VolunteerProject, VolunteerNeed | yes, **only if CiviVolunteer is installed** | the project or need's own fields (title, dates, quantity, role) |
| Activity | **no** | id, type, status, date. Never the subject or details. Sent only if every contact on it (source, targets, assignees) is an Individual; a deleted activity is not sent. |
| Relationship | **no** | id, type, the two contact ids, active, start and end dates. Sent only if both contacts are Individuals. |

Rules that apply to every entity:

- **Only Individuals.** Nothing is sent about an Organization or a Household, including their
  emails, phones, addresses, tags, groups, participations, contributions, activities and
  relationships (an activity or relationship involving one is not sent at all).
- **Trash** is sent as an `update` of the Individual with `"is_deleted": true`; restoring from the
  Trash sends `"is_deleted": false`. A permanent delete is sent as `delete`, with `data` holding
  the record as it was just before it was deleted.
- **Bulk tagging** (tagging or untagging many contacts at once) sends one message per contact.
  Removing a contact from a group is sent as a `delete` with `"status": "Removed"`.
- **Repeated changes collapse.** If a record changes three times before the job runs, one message
  is sent, with the record as it is then. A record created and then edited is still sent as `create`;
  a tag removed and applied again is sent as `create` of the new tag row.
- The top-level `id` is always the id of the record in `data` (for a delete, the record as it was).
- Test contributions and event templates are not sent (CiviCRM's API leaves them out of a read).
- Changes CiviCRM makes without its hooks (direct SQL, some imports, smart group refreshes) are
  not seen. Use a back-fill (section 5), and keep the receiver's own polling as a safety net.

## 4. What is never sent

- Notes, cases, activity subjects and details, custom fields, relationships unless you switch them on.
- Financial transaction ids, invoice ids, payment tokens, card or bank details.
- API keys, passwords, the site key, the shared secret.
- Anything about an Organization or Household.

**Logs.** The extension writes to CiviCRM's log (channel `amalfiwebhook`) only the entity, the
record id, the action and the outcome, for example
`amalfiwebhook: Individual 123 update sent (HTTP 200)`. Never names, emails, phones, addresses,
the target's reply or the secret.

## 5. Retries, failures and back-fill

**Retry.** After a failed attempt the message is tried again after 1, 2, 4, 8, 16 and 32 minutes,
then every 60 minutes.

| The destination answers | What happens |
|---|---|
| 2xx | Sent. The message leaves the queue. |
| No answer (cannot connect, timeout of 5 s to connect or 15 s overall, TLS error), 5xx, or 429 | Tried again later. A `Retry-After` header on a 429 or 503 is respected, up to 60 minutes. |
| Any other 4xx (for example 401 wrong secret, 404 wrong address, 422 format not understood), or a redirect | **Failed** at once, not retried. Redirects are never followed. |
| Still not delivered 24 hours after its **first failed** attempt | **Failed**. |

A message the destination accepts is delivered however late it is (for example after cron was
down for a day): `data` is read and `sent_at` stamped when it is sent, so it carries the record as
it is now and is not refused as old. Only failed attempts start the 24-hour limit.

A run of the job sends at most 200 messages and stops after about 50 seconds, or as soon as three
messages in a row could not be delivered (the destination is probably down; the rest wait for
their next try). Two runs never overlap.

**See the queue:** **Administer > System Settings > Amalfination Webhook Queue**
(`civicrm/admin/amalfiwebhook/queue`) lists pending and failed messages: entity, record id,
action, attempts, last HTTP status and reason. It never shows record contents.

**API keys.** The `cv api4` commands below need a CiviCRM API key for the contact you run them as
(or run `cv` on the server, which needs none). An API key must be **at most 32 characters**:
`civicrm_contact.api_key` is `varchar(32)`, and a longer key is silently truncated when saved, so
the key you hold no longer matches the stored one and authentication fails. This extension itself
does not use an API key.

**Failed messages stay failed** until you act. A new change to the same record also revives it.
Using the API Explorer (**Support > Developer > API Explorer v4**, entity `AmalfiWebhook`) or `cv`:

```
cv api4 AmalfiWebhook.getQueue status=failed    # list them
cv api4 AmalfiWebhook.retry                     # retry every failed message (or ids=[1,2])
cv api4 AmalfiWebhook.purge                     # discard every failed message (or ids=[1,2])
cv api4 AmalfiWebhook.run                       # send what is due now, without waiting for cron
```

**Back-fill** queues current records again, for example after the destination was down for more
than 24 hours, or to send existing records once after installing:

```
cv api4 AmalfiWebhook.backfill entity=Individual since="2026-12-01 00:00:00"
cv api4 AmalfiWebhook.backfill entity=Tag
```

`since` keeps only records changed since then (CiviCRM's time zone) where CiviCRM records a change
time: Individual, Participant, Contribution, Activity and Relationship by their own modified
date; Email, Phone and Address by their contact's. Tag, EntityTag, GroupContact, Event and the
CiviVolunteer entities have no change time and are back-filled in full. A site whose CiviVolunteer
has no APIv4 support cannot back-fill VolunteerProject or VolunteerNeed (back-fill says so); their
changes are still sent as they happen. A back-fill only queues;
the job sends. Running it twice sends each record once. It refuses an entity that is switched off.

One CiviCRM, one campaign: the extension has a single target URL and secret and queues every
contact, so two campaigns cannot share one CiviCRM. The WordPress plugin refuses to repoint a
CiviCRM that already sends to a different campaign; clear the target here first if that other
campaign is gone.

## 6. Uninstall cleanly

1. Untick **Send changes to the webhook** and save, so nothing new is queued.
2. If you want the queue delivered first, wait until the queue page shows 0 pending.
3. **Administer > System Settings > Extensions**: **Disable**, then **Uninstall**
   (or `cv ext:disable org.amalfination.webhook` then `cv ext:uninstall org.amalfination.webhook`).

Uninstalling drops the queue table (pending and failed messages, including the copies of deleted
records that failed deletes hold), deletes the extension's settings (including the stored secret)
and removes the scheduled job. Then remove the folder. Disabling without uninstalling stops all
capturing and sending but keeps the table and settings.

## 7. For developers

- Layout follows what `civix` generates (format 25.10.2), written by hand. Hooks:
  `hook_civicrm_pre` (deletes only: reads the record before it goes) and
  `hook_civicrm_postCommit` (queues the change after commit). Both catch every error: a failure
  is logged (entity, id, exception class) and the save carries on.
- Queue: table `civicrm_amalfi_webhook_outbox`, one row per record with a change waiting, unique
  on (entity, key). Not `Civi::queue()`: its items cannot be found by record, so changes could not
  collapse, and its retry interval is fixed.
- The field lists are copied from Amalfination's poller (`shared/shared/interfaces/civicrm.py`);
  the source lines are cited in `Civi/AmalfiWebhook/Entities.php`.
- Unit tests (no CiviCRM needed): `phpunit` in this folder (PHPUnit 10+). With Docker:
  `docker run --rm -v "$PWD":/app -w /app jitesoft/phpunit:8.3 phpunit`.
- End to end against a throwaway CiviCRM in Docker:
  `CIVICRM_COMPOSE_FILE=/path/to/compose.yaml bash tests/e2e/run-local.sh`. Supply your own Compose
  file with services `db` (MariaDB: database and user `civicrm`, password from MYSQL_PASSWORD),
  `app` (the CiviCRM image with `cv`, serving on port 80) and `caddy` (switched off for the run); it
  must read CIVICRM_VERSION, PHP_VERSION, MARIADB_VERSION, CADDY_VERSION, CIVICRM_HOST,
  MYSQL_PASSWORD and MYSQL_ROOT_PASSWORD from the env file the script generates.
- `tests/fixtures/cross_check.json` holds real request bodies, signed with a made-up test secret; Amalfination's
  receiver test suite posts them to its webhook route. Regenerate with
  `AMALFIWEBHOOK_WRITE_FIXTURE=1 phpunit` and copy it to the receiver.

## Licence

GPL-3.0-or-later (see `LICENSE.txt`). CiviCRM is AGPL-3.0; GPL-3.0 code may be combined with AGPL-3.0 code (GPLv3 section 13).
