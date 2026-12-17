<?php

namespace Civi\Api4\Action\AmalfiWebhook;

use Civi\AmalfiWebhook\Outbox;
use Civi\Api4\Generic\Result;

/**
 * Put failed items back in the queue as new messages, due now, with a fresh 24-hour window.
 *
 * @method $this setIds(array $ids)
 * @method array getIds()
 */
class Retry extends \Civi\Api4\Generic\AbstractAction {

  /**
   * Queue item ids; empty = every failed item.
   *
   * @var array
   */
  protected $ids = [];

  public function _run(Result $result) {
    $result[] = ['retried' => (new Outbox())->retryFailed((array) $this->ids)];
  }

}
