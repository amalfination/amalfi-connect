<?php

namespace Civi\Api4\Action\AmalfiWebhook;

use Civi\AmalfiWebhook\Outbox;
use Civi\Api4\Generic\Result;

/**
 * List queued items: what is waiting to be sent and what failed. Never includes row data.
 *
 * @method $this setStatus(string $status)
 * @method string getStatus()
 * @method $this setLimit(int $limit)
 * @method int getLimit()
 */
class GetQueue extends \Civi\Api4\Generic\AbstractAction {

  /**
   * pending, failed or all.
   *
   * @var string
   * @options pending,failed,all
   */
  protected $status = 'all';

  /**
   * @var int
   */
  protected $limit = 200;

  public function _run(Result $result) {
    if (!in_array($this->status, ['pending', 'failed', 'all'], TRUE)) {
      throw new \CRM_Core_Exception('status must be pending, failed or all');
    }
    $outbox = new Outbox();
    foreach ($outbox->list($this->status, (int) $this->limit) as $item) {
      $result[] = $item;
    }
    $result->rowCount = count($result);
  }

}
