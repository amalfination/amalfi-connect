<?php

use CRM_Amalfiwebhook_ExtensionUtil as E;

/**
 * Install and uninstall.
 *
 * Install: sql/auto_install.sql creates the outbox (run by the base class).
 * Uninstall: the base class's onUninstall() calls uninstall() below and THEN sources
 * sql/auto_uninstall.sql, which drops the table (CRM_Extension_Upgrader_Base::onUninstall). The
 * settings are removed here so
 * the stored secret does not outlive the extension. The scheduled job is a managed entity
 * ('cleanup' => 'always') and is removed by CiviCRM.
 */
class CRM_Amalfiwebhook_Upgrader extends CRM_Extension_Upgrader_Base {

  /**
   * 1001: first_failed_at, the start of the 24-hour retry window (it used to be queued_at).
   * A fresh install gets it from sql/auto_install.sql.
   */
  public function upgrade_1001(): bool {
    if (!CRM_Core_BAO_SchemaHandler::checkIfFieldExists('civicrm_amalfi_webhook_outbox', 'first_failed_at', FALSE)) {
      CRM_Core_DAO::executeQuery("ALTER TABLE civicrm_amalfi_webhook_outbox ADD COLUMN first_failed_at int unsigned NULL
        COMMENT 'First failed attempt: start of the 24-hour retry window' AFTER attempts");
    }
    return TRUE;
  }

  public function uninstall(): void {
    CRM_Core_DAO::executeQuery("DELETE FROM civicrm_setting WHERE name LIKE 'amalfiwebhook\\_%'");
    Civi::cache('settings')->flush();
  }

}
