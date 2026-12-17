-- org.amalfination.webhook: the outbox. One row per CiviCRM row with a change waiting to be sent.
-- Sent rows are deleted; only pending and failed rows remain. Times are epoch seconds.
CREATE TABLE IF NOT EXISTS `civicrm_amalfi_webhook_outbox` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `entity` varchar(64) NOT NULL COMMENT 'Payload entity, e.g. Individual, EntityTag',
  `entity_key` varchar(64) NOT NULL COMMENT 'Row id, or contact:other for EntityTag and GroupContact',
  `entity_id` int unsigned NULL COMMENT 'Row id sent as the payload id',
  `action` varchar(16) NOT NULL COMMENT 'create, update or delete',
  `status` varchar(16) NOT NULL DEFAULT 'pending' COMMENT 'pending or failed',
  `event_id` char(36) NOT NULL COMMENT 'uuid4 of the message; new on every change',
  `occurred_at` int unsigned NOT NULL,
  `queued_at` int unsigned NOT NULL COMMENT 'When the change (as it now is) was queued',
  `next_attempt_at` int unsigned NOT NULL,
  `attempts` int unsigned NOT NULL DEFAULT 0,
  `first_failed_at` int unsigned NULL COMMENT 'First failed attempt: start of the 24-hour retry window',
  `last_status` smallint unsigned NULL COMMENT 'HTTP status of the last attempt',
  `last_error` varchar(255) NULL COMMENT 'Why the last attempt failed; never row data',
  `last_known` longtext NULL COMMENT 'Deletes only: the row as it was before the delete (JSON)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `UI_entity_key` (`entity`, `entity_key`),
  KEY `index_status_next` (`status`, `next_attempt_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
