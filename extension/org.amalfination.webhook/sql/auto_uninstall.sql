-- org.amalfination.webhook: drop the outbox (pending and failed items are lost).
DROP TABLE IF EXISTS `civicrm_amalfi_webhook_outbox`;
