<?php

/**
 * End-to-end check of org.amalfination.webhook against a real, THROWAWAY CiviCRM.
 *
 *   cv scr tests/e2e/run.php      (with stub_receiver.php serving on 127.0.0.1:8099)
 *
 * It changes settings, creates and deletes contacts and tags, and empties the outbox: never run
 * it on a CiviCRM that holds real data. It prints one line per check (ids and counts only) and
 * a final "E2E: n passed, m failed". The webhook secret is generated here, written for the stub
 * only, and never printed.
 */

use Civi\AmalfiWebhook\Outbox;
use Civi\AmalfiWebhook\Settings;
use Civi\Api4\Contact;
use Civi\Api4\EntityTag;
use Civi\Api4\Tag;

// `cv scr` includes this file inside a function: top-level variables are not globals, so the
// helpers share state through constants and $GLOBALS only.
define('E2E_STUB_DIR', getenv('STUB_DIR') ?: '/tmp/amalfiwebhook-stub');
$stubDir = E2E_STUB_DIR;
$GLOBALS['e2e_passes'] = 0;
$GLOBALS['e2e_failures'] = 0;

function check(string $name, bool $ok, string $detail = ''): void {
  $GLOBALS[$ok ? 'e2e_passes' : 'e2e_failures']++;
  echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' ? " ($detail)" : '') . "\n";
}

function stubStatus(int $status): void {
  file_put_contents(E2E_STUB_DIR . '/status', (string) $status);
}

/** Requests the stub received since the last call. */
function received(): array {
  static $seen = 0;
  $file = E2E_STUB_DIR . '/requests.jsonl';
  $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
  $new = array_slice($lines, $seen);
  $seen = count($lines);
  return array_map(function ($l) {
    $r = json_decode($l, TRUE);
    $r['payload'] = json_decode($r['body'], TRUE);
    return $r;
  }, $new);
}

function runJob(): array {
  return civicrm_api3('Job', 'amalfi_webhook_send', [])['values'];
}

function outboxRows(): array {
  return (new Outbox())->list('all', 1000);
}

function clearOutbox(): void {
  CRM_Core_DAO::executeQuery('DELETE FROM civicrm_amalfi_webhook_outbox');
}

function messagesFor(array $requests, string $entity): array {
  return array_values(array_filter($requests, function ($r) use ($entity) {
    return ($r['payload']['entity'] ?? NULL) === $entity;
  }));
}

// ---------------------------------------------------------------------------------------------
// Configure: a throwaway secret, the stub on loopback http.
@mkdir($stubDir, 0700, TRUE);
$secret = bin2hex(random_bytes(24));
file_put_contents("$stubDir/secret", $secret);
@unlink("$stubDir/requests.jsonl");
stubStatus(200);
Civi::settings()->set(Settings::ENABLED, TRUE);
Civi::settings()->set(Settings::URL, 'http://127.0.0.1:8099/api/v1/webhooks/civicrm/cib/e2e-division');
Civi::settings()->set(Settings::ENTITIES, \Civi\AmalfiWebhook\Entities::DEFAULT_ON);
Settings::saveSecret($secret);
Settings::flush();
clearOutbox();
received();

check('settings are ready', Settings::current()['ready'] === TRUE);
$stored = (string) Civi::settings()->get(Settings::SECRET);
check('the stored secret is not the secret in clear', $stored !== '' && strpos($stored, $secret) === FALSE,
  'CIVICRM_CRED_KEYS ' . (defined('CIVICRM_CRED_KEYS') && CIVICRM_CRED_KEYS !== '' ? 'set' : 'NOT set'));

// 1. Create, then edit twice before the job runs: one queued item per row.
$marker = 'e2e' . bin2hex(random_bytes(3));
$contact = Contact::create(FALSE)->setValues([
  'contact_type' => 'Individual', 'first_name' => 'First', 'last_name' => $marker,
  'email_primary.email' => "$marker@example.invalid",
])->execute()->first();
$cid = (int) $contact['id'];
Contact::update(FALSE)->addWhere('id', '=', $cid)->addValue('first_name', 'Second')->execute();
Contact::update(FALSE)->addWhere('id', '=', $cid)->addValue('first_name', 'Third')->execute();
$rows = outboxRows();
$individual = array_values(array_filter($rows, function ($r) use ($cid) {
  return $r['entity'] === 'Individual' && $r['entity_key'] === (string) $cid;
}));
check('three saves of one contact collapse into one queued item', count($individual) === 1, count($individual) . ' item(s)');
check('create then edits stays a create', ($individual[0]['action'] ?? NULL) === 'create');
check('the email row is queued too', (bool) array_filter($rows, function ($r) {
  return $r['entity'] === 'Email';
}));

$stats = runJob();
$req = received();
$ind = messagesFor($req, 'Individual');
check('job sent the contact', count($ind) === 1 && $stats['sent'] >= 2, json_encode($stats));
check('every request carried a valid signature', $req && !array_filter($req, function ($r) {
  return !$r['signature_ok'];
}));
$p = $ind[0]['payload'] ?? [];
check('payload is the contact as it is at send time', ($p['data']['first_name'] ?? NULL) === 'Third' && ($p['data']['email_primary.email'] ?? NULL) === "$marker@example.invalid");
check('payload shape', array_keys($p) === ['entity', 'action', 'id', 'data', 'event_id', 'occurred_at', 'sent_at', 'schema', 'site'] && $p['schema'] === 1 && $p['id'] === $cid,
  implode(',', array_keys($p)));
check('data is exactly the poller select plus is_deleted', array_keys($p['data'] ?? []) === \Civi\AmalfiWebhook\Entities::select('Individual'));
check('content type and path', ($ind[0]['content_type'] ?? '') === 'application/json' && ($ind[0]['path'] ?? '') === '/api/v1/webhooks/civicrm/cib/e2e-division');
check('sent items leave the outbox', count(outboxRows()) === 0);
$email = messagesFor($req, 'Email')[0]['payload'] ?? [];
check('email message carries contact_id and is_primary', ($email['data']['contact_id'] ?? NULL) === $cid && ($email['data']['is_primary'] ?? NULL) === TRUE);

// 2. Trash and restore: updates carrying is_deleted.
Contact::delete(FALSE)->addWhere('id', '=', $cid)->setUseTrash(TRUE)->execute();
runJob();
$m = messagesFor(received(), 'Individual');
check('trash is sent as update with is_deleted true', count($m) === 1 && $m[0]['payload']['action'] === 'update' && $m[0]['payload']['data']['is_deleted'] === TRUE);
Contact::update(FALSE)->addWhere('id', '=', $cid)->addValue('is_deleted', FALSE)->execute();
runJob();
$m = messagesFor(received(), 'Individual');
check('restore is sent as update with is_deleted false', count($m) === 1 && $m[0]['payload']['data']['is_deleted'] === FALSE);

// 3. Bulk tagging: one message per contact, both ways.
$tagId = (int) Tag::create(FALSE)->setValues(['name' => $marker, 'label' => "Label $marker", 'used_for' => ['civicrm_contact']])->execute()->first()['id'];
$others = [];
for ($i = 0; $i < 3; $i++) {
  $others[] = (int) Contact::create(FALSE)->setValues(['contact_type' => 'Individual', 'first_name' => "Bulk$i", 'last_name' => $marker])->execute()->first()['id'];
}
runJob();
received();
$ids = $others;
CRM_Core_BAO_EntityTag::addEntitiesToTag($ids, $tagId, 'civicrm_contact', FALSE);
runJob();
$m = messagesFor(received(), 'EntityTag');
check('bulk tag: one create per contact', count($m) === 3 && !array_filter($m, function ($r) {
  return $r['payload']['action'] !== 'create';
}), count($m) . ' message(s)');
check('bulk tag messages carry entity_id and tag_id', !array_diff($others, array_map(function ($r) {
  return $r['payload']['data']['entity_id'] ?? 0;
}, $m)) && ($m[0]['payload']['data']['tag_id'] ?? NULL) === $tagId);
$ids = $others;
CRM_Core_BAO_EntityTag::removeEntitiesFromTag($ids, $tagId, 'civicrm_contact', FALSE);
runJob();
$m = messagesFor(received(), 'EntityTag');
check('bulk untag: one delete per contact, with the row id', count($m) === 3 && !array_filter($m, function ($r) {
  return $r['payload']['action'] !== 'delete' || empty($r['payload']['id']);
}));

// Review on #2: untag and re-tag in bulk before a send. The deleted row's id must not survive: the
// message's id is the new row's, equal to data.id, and the receiver ends with the tag applied.
$ids = [$others[0]];
CRM_Core_BAO_EntityTag::addEntitiesToTag($ids, $tagId, 'civicrm_contact', FALSE);
runJob();
received();
$ids = [$others[0]];
CRM_Core_BAO_EntityTag::removeEntitiesFromTag($ids, $tagId, 'civicrm_contact', FALSE);
$ids = [$others[0]];
CRM_Core_BAO_EntityTag::addEntitiesToTag($ids, $tagId, 'civicrm_contact', FALSE);
runJob();
$m = messagesFor(received(), 'EntityTag');
$row = EntityTag::get(FALSE)->addWhere('entity_table', '=', 'civicrm_contact')->addWhere('entity_id', '=', $others[0])
  ->addWhere('tag_id', '=', $tagId)->execute()->first();
check('bulk untag then re-tag before a send: one create whose id is the new row and equals data.id',
  count($m) === 1 && $m[0]['payload']['action'] === 'create' && $m[0]['payload']['id'] === (int) $row['id']
  && $m[0]['payload']['id'] === ($m[0]['payload']['data']['id'] ?? NULL),
  json_encode(['n' => count($m), 'id' => $m[0]['payload']['id'] ?? NULL, 'data_id' => $m[0]['payload']['data']['id'] ?? NULL, 'row' => $row['id'] ?? NULL]));
$ids = [$others[0]];
CRM_Core_BAO_EntityTag::removeEntitiesFromTag($ids, $tagId, 'civicrm_contact', FALSE);
runJob();
received();

// APIv4 single tag add and delete.
$et = EntityTag::create(FALSE)->setValues(['entity_table' => 'civicrm_contact', 'entity_id' => $others[0], 'tag_id' => $tagId])->execute()->first();
runJob();
$m = messagesFor(received(), 'EntityTag');
check('APIv4 tag add is one create', count($m) === 1 && $m[0]['payload']['action'] === 'create' && $m[0]['payload']['id'] === (int) $et['id']);
EntityTag::delete(FALSE)->addWhere('id', '=', $et['id'])->execute();
runJob();
$m = messagesFor(received(), 'EntityTag');
check('APIv4 tag delete carries the pair read before the delete', count($m) === 1 && $m[0]['payload']['action'] === 'delete'
  && ($m[0]['payload']['data']['entity_id'] ?? NULL) === $others[0] && ($m[0]['payload']['data']['tag_id'] ?? NULL) === $tagId);

// Groups: bulk add, then removal (the row stays with status Removed).
$groupId = (int) \Civi\Api4\Group::create(FALSE)->setValues(['title' => "Group $marker", 'name' => "g_$marker"])->execute()->first()['id'];
runJob();
received();
$ids = [$others[0], $others[1]];
CRM_Contact_BAO_GroupContact::addContactsToGroup($ids, $groupId);
runJob();
$m = messagesFor(received(), 'GroupContact');
check('group add: one message per contact with status Added', count($m) === 2 && ($m[0]['payload']['data']['status'] ?? NULL) === 'Added'
  && ($m[0]['payload']['data']['group_id'] ?? NULL) === $groupId, count($m) . ' message(s)');
$ids = [$others[0]];
CRM_Contact_BAO_GroupContact::removeContactsFromGroup($ids, $groupId);
runJob();
$m = messagesFor(received(), 'GroupContact');
check('group removal: a delete with status Removed', count($m) === 1 && $m[0]['payload']['action'] === 'delete'
  && ($m[0]['payload']['data']['status'] ?? NULL) === 'Removed' && ($m[0]['payload']['data']['contact_id'] ?? NULL) === $others[0]);

// 4. Permanent delete carries the last-known row.
Contact::delete(FALSE)->addWhere('id', '=', $others[2])->setUseTrash(FALSE)->execute();
runJob();
$m = messagesFor(received(), 'Individual');
check('permanent delete carries the row as it was', count($m) === 1 && $m[0]['payload']['action'] === 'delete'
  && ($m[0]['payload']['data']['first_name'] ?? NULL) === 'Bulk2' && $m[0]['payload']['id'] === $others[2]);

// Review on #2: Activity and Relationship, when switched on, are sent only if every contact they
// name is an Individual.
Civi::settings()->set(Settings::ENTITIES, array_merge(\Civi\AmalfiWebhook\Entities::DEFAULT_ON, ['Activity', 'Relationship']));
Settings::flush();
$orgForLinks = (int) Contact::create(FALSE)->setValues(['contact_type' => 'Organization', 'organization_name' => "LinkOrg $marker"])->execute()->first()['id'];
runJob();
received();
$relOrg = (int) \Civi\Api4\Relationship::create(FALSE)->setValues(['contact_id_a' => $others[0], 'contact_id_b' => $orgForLinks,
  'relationship_type_id:name' => 'Employee of'])->execute()->first()['id'];
$relInd = (int) \Civi\Api4\Relationship::create(FALSE)->setValues(['contact_id_a' => $others[0], 'contact_id_b' => $others[1],
  'relationship_type_id:name' => 'Sibling of'])->execute()->first()['id'];
$actOrg = (int) \Civi\Api4\Activity::create(FALSE)->setValues(['activity_type_id:name' => 'Meeting', 'source_contact_id' => $others[0],
  'target_contact_id' => [$orgForLinks], 'subject' => "s $marker"])->execute()->first()['id'];
$actInd = (int) \Civi\Api4\Activity::create(FALSE)->setValues(['activity_type_id:name' => 'Meeting', 'source_contact_id' => $others[0],
  'target_contact_id' => [$others[1]], 'subject' => "s $marker"])->execute()->first()['id'];
runJob();
$req = received();
$relIds = array_map(function ($r) { return $r['payload']['id']; }, messagesFor($req, 'Relationship'));
$actIds = array_map(function ($r) { return $r['payload']['id']; }, messagesFor($req, 'Activity'));
check('a relationship with an organization is not sent; one between individuals is', !in_array($relOrg, $relIds, TRUE) && in_array($relInd, $relIds, TRUE), json_encode($relIds));
check('an activity involving an organization is not sent; one between individuals is', !in_array($actOrg, $actIds, TRUE) && in_array($actInd, $actIds, TRUE), json_encode($actIds));
check('an activity message never carries its subject', strpos(json_encode($req), "s $marker") === FALSE);
Civi::settings()->set(Settings::ENTITIES, \Civi\AmalfiWebhook\Entities::DEFAULT_ON);
Settings::flush();

// 5. Organizations are never sent.
$org = (int) Contact::create(FALSE)->setValues(['contact_type' => 'Organization', 'organization_name' => "Org $marker", 'email_primary.email' => "org-$marker@example.invalid"])->execute()->first()['id'];
Contact::update(FALSE)->addWhere('id', '=', $org)->addValue('organization_name', "Org2 $marker")->execute();
runJob();
$req = received();
check('nothing about an organization is sent', !array_filter($req, function ($r) use ($org) {
  $d = $r['payload']['data'] ?? [];
  return ($r['payload']['id'] ?? NULL) === $org || ($d['contact_id'] ?? NULL) === $org;
}), count($req) . ' request(s)');

// 6. A rolled-back save queues nothing.
$before = count(outboxRows());
$tx = new CRM_Core_Transaction();
Contact::create(FALSE)->setValues(['contact_type' => 'Individual', 'first_name' => 'Rollback', 'last_name' => $marker])->execute();
$tx->rollback();
$tx = NULL;
check('a rolled-back save queues nothing', count(outboxRows()) === $before);

// 7. Retry: 503 reschedules, 401 fails, retry revives.
stubStatus(503);
Contact::update(FALSE)->addWhere('id', '=', $others[0])->addValue('first_name', 'Retry')->execute();
runJob();
received();
$row = outboxRows()[0] ?? [];
check('a 503 is rescheduled with backoff', ($row['status'] ?? '') === 'pending' && $row['attempts'] === 1 && $row['last_status'] === 503
  && strtotime($row['next_attempt_at']) - time() >= 50, json_encode(['status' => $row['status'] ?? NULL, 'attempts' => $row['attempts'] ?? NULL]));
runJob();
check('not retried before its time', count(received()) === 0);
CRM_Core_DAO::executeQuery('UPDATE civicrm_amalfi_webhook_outbox SET next_attempt_at = 0');
stubStatus(401);
runJob();
received();
$row = outboxRows()[0] ?? [];
check('a 401 fails without retry', ($row['status'] ?? '') === 'failed' && $row['last_status'] === 401);
$queue = \Civi\Api4\AmalfiWebhook::getQueue(FALSE)->setStatus('failed')->execute();
check('AmalfiWebhook.getQueue lists the failed item without row data', count($queue) === 1 && !array_key_exists('last_known', (array) $queue[0]) && strpos(json_encode((array) $queue[0]), 'Retry') === FALSE);
stubStatus(200);
$retried = \Civi\Api4\AmalfiWebhook::retry(FALSE)->execute()->first()['retried'];
runJob();
$m = messagesFor(received(), 'Individual');
check('AmalfiWebhook.retry sends it again', $retried === 1 && count($m) === 1 && $m[0]['payload']['data']['first_name'] === 'Retry' && count(outboxRows()) === 0);

// 8. Destination down: no response is retried; the run stops early.
Civi::settings()->set(Settings::URL, 'http://127.0.0.1:8098/closed');
Settings::flush();
foreach ($others as $i => $other) {
  if ($i < 2) {
    Contact::update(FALSE)->addWhere('id', '=', $other)->addValue('last_name', "$marker-down")->execute();
  }
}
for ($i = 0; $i < 3; $i++) {
  Contact::create(FALSE)->setValues(['contact_type' => 'Individual', 'first_name' => "Down$i", 'last_name' => $marker])->execute();
}
$stats = runJob();
$pending = array_filter(outboxRows(), function ($r) {
  return $r['status'] === 'pending' && $r['attempts'] === 1;
});
check('connection refused is retried, error class recorded', count($pending) >= 3 && strpos(reset($pending)['last_error'], 'no response: ') === 0, reset($pending)['last_error'] ?? '');
check('the run stopped after three undeliverable items', $stats['stopped_early'] === TRUE && $stats['retry'] === 3, json_encode($stats));
Civi::settings()->set(Settings::URL, 'http://127.0.0.1:8099/api/v1/webhooks/civicrm/cib/e2e-division');
Settings::flush();
CRM_Core_DAO::executeQuery('UPDATE civicrm_amalfi_webhook_outbox SET next_attempt_at = 0');
runJob();
received();
check('queue drains once the destination is back', count(outboxRows()) === 0);

// Review on #2: outside Production, cron's scheduled-job run skips this job (core's rule); the
// queue keeps the change; AmalfiWebhook.run still sends it by hand.
Civi::settings()->set('environment', 'Development');
Contact::create(FALSE)->setValues(['contact_type' => 'Individual', 'first_name' => 'NonProd', 'last_name' => $marker])->execute();
(new CRM_Core_JobManager())->executeJobByAction('Job', 'amalfi_webhook_send');
check('outside Production the scheduled job does not send', count(received()) === 0 && count(outboxRows()) >= 1);
check('the admin notice reports the environment', \Civi\AmalfiWebhook\Settings::nonProductionEnvironment() === 'Development');
\Civi\Api4\AmalfiWebhook::run(FALSE)->execute();
check('AmalfiWebhook.run sends by hand outside Production', count(messagesFor(received(), 'Individual')) >= 1);
Civi::settings()->set('environment', 'Production');
check('in Production there is no notice', \Civi\AmalfiWebhook\Settings::nonProductionEnvironment() === NULL);

// 9. The extension cannot fail a save: break the outbox and save.
CRM_Core_DAO::executeQuery('RENAME TABLE civicrm_amalfi_webhook_outbox TO civicrm_amalfi_webhook_outbox_away');
$saved = NULL;
try {
  $saved = Contact::create(FALSE)->setValues(['contact_type' => 'Individual', 'first_name' => 'Broken', 'last_name' => $marker])->execute()->first();
}
catch (Throwable $e) {
  $saved = NULL;
}
CRM_Core_DAO::executeQuery('RENAME TABLE civicrm_amalfi_webhook_outbox_away TO civicrm_amalfi_webhook_outbox');
check('a save succeeds while the outbox is broken', !empty($saved['id']));

// 10. Back-fill.
clearOutbox();
$result = \Civi\Api4\AmalfiWebhook::backfill(FALSE)->setEntity('Individual')->setSince(date('Y-m-d H:i:s', time() - 3600))->execute()->first();
check('back-fill queues recently changed individuals', $result['queued'] >= 5, 'queued ' . $result['queued']);
$again = \Civi\Api4\AmalfiWebhook::backfill(FALSE)->setEntity('Individual')->setSince(date('Y-m-d H:i:s', time() - 3600))->execute()->first();
check('a second back-fill collapses into the same items', count(outboxRows()) === $result['queued'], count(outboxRows()) . ' items');
$tags = \Civi\Api4\AmalfiWebhook::backfill(FALSE)->setEntity('Tag')->execute()->first();
check('back-fill of tags (no change time: all of them)', $tags['queued'] >= 1, 'queued ' . $tags['queued']);
try {
  \Civi\Api4\AmalfiWebhook::backfill(FALSE)->setEntity('Activity')->execute();
  check('back-fill refuses an entity that is switched off', FALSE);
}
catch (CRM_Core_Exception $e) {
  check('back-fill refuses an entity that is switched off', TRUE);
}
$stats = runJob();
while ($stats['sent'] > 0 && count(outboxRows()) > 0) {
  $stats = runJob();
}
$req = received();
check('back-fill sent, all signed', count($req) >= $result['queued'] && !array_filter($req, function ($r) {
  return !$r['signature_ok'];
}), count($req) . ' request(s)');

// 11. Switched off: nothing queued.
Civi::settings()->set(Settings::ENABLED, FALSE);
Settings::flush();
Contact::create(FALSE)->setValues(['contact_type' => 'Individual', 'first_name' => 'Off', 'last_name' => $marker])->execute();
check('nothing is queued while switched off', count(outboxRows()) === 0);
Civi::settings()->set(Settings::ENABLED, TRUE);
Settings::flush();

// 12. Logs carry no secret and no row data.
$logDir = Civi::paths()->getPath('[civicrm.log]/.');
$logText = '';
foreach (glob(rtrim($logDir, '/.') . '/*.log*') ?: [] as $file) {
  $logText .= file_get_contents($file);
}
check('CiviCRM logs never contain the secret', strpos($logText, $secret) === FALSE, strlen($logText) . ' bytes of log');
check('CiviCRM logs never contain a sent email address', strpos($logText, "$marker@example.invalid") === FALSE);
check('the extension logged (ids only)', strpos($logText, 'amalfiwebhook: Individual') !== FALSE);
check('the broken-outbox save was logged as a capture failure', strpos($logText, 'capture failed') !== FALSE);

echo "E2E: {$GLOBALS['e2e_passes']} passed, {$GLOBALS['e2e_failures']} failed\n";
