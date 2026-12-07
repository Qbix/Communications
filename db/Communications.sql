-- Communications plugin schema
-- Delivery events are stored in Streams (Communications/log/{trackerId}).
-- This table is a fast denormalized summary for dashboard queries.

CREATE TABLE IF NOT EXISTS `communications_send` (
  `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
  `trackerId`   varbinary(63)  NOT NULL,
  `publisherId` varbinary(31)  NOT NULL,
  `channel`     enum('email','sms') NOT NULL DEFAULT 'email',
  `sentCount`   int unsigned   NOT NULL DEFAULT 0,
  `openCount`   int unsigned   NOT NULL DEFAULT 0,
  `clickCount`  int unsigned   NOT NULL DEFAULT 0,
  `bounceCount` int unsigned   NOT NULL DEFAULT 0,
  `unsubCount`  int unsigned   NOT NULL DEFAULT 0,
  `insertedTime` timestamp     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updatedTime`  timestamp     NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trackerId` (`trackerId`),
  KEY `publisherId` (`publisherId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Unsubscribe log (durable; Users_Contact is the authority but this
-- gives an audit trail with timestamps and reasons).
CREATE TABLE IF NOT EXISTS `communications_unsubscribe` (
  `userId`       varbinary(31) NOT NULL,
  `channel`      enum('email','sms') NOT NULL DEFAULT 'email',
  `reason`       varchar(63)   NOT NULL DEFAULT 'user',
  `insertedTime` timestamp     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`userId`, `channel`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
