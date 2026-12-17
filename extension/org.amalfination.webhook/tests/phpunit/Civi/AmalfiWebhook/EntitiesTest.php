<?php

namespace Civi\AmalfiWebhook\Tests;

use Civi\AmalfiWebhook\Entities;
use PHPUnit\Framework\TestCase;

class EntitiesTest extends TestCase {

  public function testIndividualSelectIsThePollersContactSelectPlusIsDeleted(): void {
    // amalfination dev@3d68e837 shared/shared/interfaces/civicrm.py:1641-1663 (contact_query).
    $poller = [
      'id', 'contact_type', 'contact_sub_type', 'first_name', 'last_name', 'display_name',
      'email_primary.email', 'phone_primary.phone', 'address_primary.street_address',
      'address_primary.city', 'address_primary.postal_code', 'address_primary.state_province_id:name',
    ];
    $this->assertSame(array_merge($poller, ['is_deleted']), Entities::select('Individual'));
  }

  public function testPollerSelectsAreCopiedExactly(): void {
    // civicrm.py:1666-1683, 1686-1712, 1715-1720.
    $this->assertSame(['id', 'total_amount', 'currency', 'receive_date', 'contribution_status_id:name', 'contact_id',
      'contact_id.display_name', 'contact_id.email_primary.email'], Entities::select('Contribution'));
    $this->assertSame(['id', 'name', 'label', 'description', 'parent_id', 'used_for'], Entities::select('Tag'));
    $this->assertSame(['id', 'title', 'summary', 'description', 'start_date', 'end_date', 'event_type_id:label',
      'event_type_id:name', 'max_participants', 'is_active', 'is_show_location',
      'loc_block_id.address_id.name', 'loc_block_id.address_id.street_address',
      'loc_block_id.address_id.supplemental_address_1', 'loc_block_id.address_id.city',
      'loc_block_id.address_id.state_province_id:abbr', 'loc_block_id.address_id.postal_code'], Entities::select('Event'));
  }

  public function testNoSelectCarriesFreeTextOrFinancialIds(): void {
    foreach (Entities::SELECT as $entity => $fields) {
      foreach (['details', 'subject', 'note', 'trxn_id', 'invoice_id', 'api_key', '*'] as $never) {
        $this->assertNotContains($never, $fields, "$entity selects $never");
      }
    }
  }

  public function testActivityAndRelationshipAreOffByDefault(): void {
    $this->assertNotContains('Activity', Entities::DEFAULT_ON);
    $this->assertNotContains('Relationship', Entities::DEFAULT_ON);
    $this->assertContains('Activity', Entities::all());
    foreach (['Individual', 'Email', 'Phone', 'Address', 'Tag', 'EntityTag', 'GroupContact', 'Event', 'Participant', 'Contribution', 'VolunteerProject', 'VolunteerNeed'] as $entity) {
      $this->assertContains($entity, Entities::DEFAULT_ON, $entity);
    }
  }

  public function testOnlyIndividualContactsAreSent(): void {
    $this->assertSame('Individual', Entities::payloadEntity('Individual'));
    $this->assertSame('Individual', Entities::payloadEntity('Contact'));
    $this->assertNull(Entities::payloadEntity('Organization'));
    $this->assertNull(Entities::payloadEntity('Household'));
    $this->assertNull(Entities::payloadEntity('Note'));
    $this->assertNull(Entities::payloadEntity('Profile'));
    $this->assertSame('EntityTag', Entities::payloadEntity('EntityTag'));
  }

  public function testTrashAndRestoreAreUpdates(): void {
    $this->assertSame('create', Entities::action('create'));
    $this->assertSame('update', Entities::action('edit'));
    $this->assertSame('update', Entities::action('trash'));
    $this->assertSame('update', Entities::action('restore'));
    $this->assertSame('delete', Entities::action('delete'));
    $this->assertNull(Entities::action('view'));
  }

  public function testTheIndividualReadIncludesTrashedContacts(): void {
    $this->assertContains(['is_deleted', 'IN', [TRUE, FALSE]], Entities::where('Individual', '42'));
    $this->assertContains(['id', '=', 42], Entities::where('Individual', '42'));
    $this->assertSame([['entity_table', '=', 'civicrm_contact'], ['entity_id', '=', 12], ['tag_id', '=', 5]], Entities::where('EntityTag', '12:5'));
    $this->assertSame([['contact_id', '=', 12], ['group_id', '=', 3]], Entities::where('GroupContact', '12:3'));
  }

  public function testABulkTagIsOneChangePerContact(): void {
    $changes = Entities::changesFromHook('EntityTag', 5, [[11, 12, 13], 'civicrm_contact']);
    $this->assertSame(['11:5', '12:5', '13:5'], array_column($changes, 'key'));
    $this->assertSame(['entity_id' => 12, 'tag_id' => 5, 'entity_table' => 'civicrm_contact'], $changes[1]['last_known']);
  }

  public function testTagsOnThingsOtherThanContactsAreIgnored(): void {
    $this->assertSame([], Entities::changesFromHook('EntityTag', 5, [[11], 'civicrm_activity']));
    $dao = (object) ['id' => 9, 'entity_table' => 'civicrm_case', 'entity_id' => 3, 'tag_id' => 5];
    $this->assertSame([], Entities::changesFromHook('EntityTag', 9, $dao));
  }

  public function testABulkGroupAddIsOneChangePerContact(): void {
    $changes = Entities::changesFromHook('GroupContact', 3, [21, 22]);
    $this->assertSame(['21:3', '22:3'], array_column($changes, 'key'));
  }

  public function testAnApiv4EntityTagDeleteUsesTheRowReadBeforeTheDelete(): void {
    $captured = ['row:77' => ['id' => 77, 'entity_table' => 'civicrm_contact', 'entity_id' => 12, 'tag_id' => 5]];
    $changes = Entities::changesFromHook('EntityTag', 77, (object) ['id' => 77], $captured);
    $this->assertSame('12:5', $changes[0]['key']);
    $this->assertSame(77, $changes[0]['id']);
    $this->assertSame(12, $changes[0]['last_known']['entity_id']);
  }

  public function testABulkRemovalCarriesTheRowIdsReadBeforeIt(): void {
    $captured = ['12:5' => ['id' => 300, 'entity_table' => 'civicrm_contact', 'entity_id' => 12, 'tag_id' => 5]];
    $changes = Entities::changesFromHook('EntityTag', 5, [[12], 'civicrm_contact'], $captured);
    $this->assertSame(300, $changes[0]['id']);
  }

  public function testBackfillRefusesCiviVolunteerEntitiesWithoutApiv4(): void {
    // Sending reads them with APIv3 when CiviVolunteer has no APIv4 class; back-fill pages with
    // APIv4 only, so it must refuse them plainly rather than fail inside the API.
    $this->assertNotNull(Entities::backfillRefusal('VolunteerProject', FALSE));
    $this->assertNotNull(Entities::backfillRefusal('VolunteerNeed', FALSE));
    $this->assertNull(Entities::backfillRefusal('VolunteerNeed', TRUE));
    $this->assertNull(Entities::backfillRefusal('Individual', FALSE));
  }

  public function testASingleRowChangeIsKeyedById(): void {
    $captured = ['8' => ['id' => 8, 'email' => 'x@example.org']];
    $this->assertSame([['key' => '8', 'id' => 8, 'last_known' => ['id' => 8, 'email' => 'x@example.org']]],
      Entities::changesFromHook('Email', 8, NULL, $captured));
    $this->assertSame([], Entities::changesFromHook('Email', NULL, NULL));
  }

}
