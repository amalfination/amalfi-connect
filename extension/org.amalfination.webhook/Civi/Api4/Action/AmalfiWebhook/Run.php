<?php

namespace Civi\Api4\Action\AmalfiWebhook;

use Civi\AmalfiWebhook\Settings;
use Civi\Api4\Generic\Result;

/**
 * Send what is due now: what the scheduled job does every cron run.
 *
 * @method $this setLimit(int $limit)
 * @method int getLimit()
 */
class Run extends \Civi\Api4\Generic\AbstractAction {

  /**
   * @var int
   */
  protected $limit = 200;

  public function _run(Result $result) {
    $result[] = civicrm_api3('Job', 'amalfi_webhook_send', ['limit' => (int) $this->limit])['values'];
  }

}
