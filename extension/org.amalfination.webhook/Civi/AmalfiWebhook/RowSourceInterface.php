<?php

namespace Civi\AmalfiWebhook;

/**
 * Reads rows at send time. CiviCRM implementation: ApiRowSource (APIv4); tests use a fake.
 */
interface RowSourceInterface {

  /** The row as it is now (Entities::SELECT fields), or NULL if it is not there. */
  public function fetch(string $entity, string $key): ?array;

  /** Whether a row may be sent at all: a contact's row only if the contact is an Individual. */
  public function inScope(string $entity, array $row): bool;

}
