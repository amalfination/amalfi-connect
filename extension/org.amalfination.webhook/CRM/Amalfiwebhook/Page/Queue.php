<?php

use Civi\AmalfiWebhook\Outbox;
use CRM_Amalfiwebhook_ExtensionUtil as E;

/**
 * Administer > System Settings > Amalfination Webhook Queue: pending and failed items.
 *
 * Read-only, and never shows row data. Retry and purge are APIv4 actions
 * (AmalfiWebhook.retry, AmalfiWebhook.purge) so that no link here changes anything on a GET.
 */
class CRM_Amalfiwebhook_Page_Queue extends CRM_Core_Page {

  public function run() {
    CRM_Utils_System::setTitle(E::ts('Amalfination Webhook Queue'));
    $outbox = new Outbox();
    $this->assign('counts', $outbox->counts());
    $this->assign('failed', $outbox->list('failed', 200));
    $this->assign('pending', $outbox->list('pending', 200));
    $this->assign('nonProduction', \Civi\AmalfiWebhook\Settings::nonProductionEnvironment());
    $this->assign('settingsUrl', CRM_Utils_System::url('civicrm/admin/amalfiwebhook', 'reset=1'));
    parent::run();
  }

}
