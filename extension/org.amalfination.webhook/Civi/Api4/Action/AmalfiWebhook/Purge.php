<?php

namespace Civi\Api4\Action\AmalfiWebhook;

use Civi\AmalfiWebhook\Outbox;
use Civi\Api4\Generic\Result;

/**
 * Delete failed items (a failed delete holds the deleted row; this removes it too).
 *
 * @method $this setIds(array $ids)
 * @method array getIds()
 */
class Purge extends \Civi\Api4\Generic\AbstractAction {

  /**
   * Queue item ids; empty = every failed item.
   *
   * @var array
   */
  protected $ids = [];

  public function _run(Result $result) {
    $result[] = ['purged' => (new Outbox())->purgeFailed((array) $this->ids)];
  }

}
