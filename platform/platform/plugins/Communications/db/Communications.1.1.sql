/**
 * Communications 1.1 — A/B testing tables and performance tracking
 */

-- A/B tests
CREATE TABLE IF NOT EXISTS `{{prefix}}communications_ab_test` (
  `testId`              varbinary(63)   NOT NULL,
  `publisherId`         varbinary(31)   NOT NULL,
  `name`                varchar(255)    NOT NULL DEFAULT '',
  `metric`              enum('openRate','clickRate') NOT NULL DEFAULT 'clickRate',
  `confidence`          decimal(4,3)    NOT NULL DEFAULT 0.950,
  `minSendsPerVariant`  int unsigned    NOT NULL DEFAULT 50,
  `variantCount`        tinyint unsigned NOT NULL DEFAULT 2,
  `status`              enum('running','concluded','cancelled') NOT NULL DEFAULT 'running',
  `winnerIndex`         tinyint unsigned DEFAULT NULL,
  `concludedReason`     varchar(31)     DEFAULT NULL COMMENT 'significant, expired, manual',
  `insertedTime`        timestamp       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expiresTime`         timestamp       NULL DEFAULT NULL,
  `concludedTime`       timestamp       NULL DEFAULT NULL,
  PRIMARY KEY (`testId`),
  KEY `byPublisher` (`publisherId`, `status`),
  KEY `byStatus` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A/B test variants (one row per variant per test)
CREATE TABLE IF NOT EXISTS `{{prefix}}communications_ab_variant` (
  `testId`              varbinary(63)   NOT NULL,
  `variantIndex`        tinyint unsigned NOT NULL,
  `templateId`          varchar(255)    NOT NULL COMMENT 'Communications/template stream name',
  `label`               varchar(127)    NOT NULL DEFAULT '',
  `sentCount`           int unsigned    NOT NULL DEFAULT 0,
  `openCount`           int unsigned    NOT NULL DEFAULT 0,
  `clickCount`          int unsigned    NOT NULL DEFAULT 0,
  PRIMARY KEY (`testId`, `variantIndex`),
  CONSTRAINT `fk_ab_variant_test` FOREIGN KEY (`testId`)
    REFERENCES `{{prefix}}communications_ab_test` (`testId`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
