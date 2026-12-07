<?php
/**
 * @module Communications
 */

/**
 * Drip sequence engine — sends a series of messages at configured
 * intervals after a trigger event (signup, purchase, etc.).
 *
 * A drip sequence is configured as an array of steps in plugin config:
 *
 * "Communications": {
 *   "drip": {
 *     "enabled": true,
 *     "sequences": {
 *       "onboarding": [
 *         {"delay": 0,      "templateId": "...", "channel": "email"},
 *         {"delay": 86400,  "templateId": "...", "channel": "email"},
 *         {"delay": 604800, "templateId": "...", "channel": "sms"}
 *       ]
 *     }
 *   }
 * }
 *
 * @class Communications_Drip
 */
class Communications_Drip
{
	/**
	 * Enroll a user in a drip sequence.
	 * Records enrollment time; cron picks up pending steps.
	 *
	 * @method enroll
	 * @static
	 * @param {string} $userId
	 * @param {string} $sequenceId  Key in Communications.drip.sequences config
	 * @param {array}  [$fields]    Merge fields carried through all steps
	 */
	static function enroll($userId, $sequenceId, $fields = array())
	{
		if (!Q_Config::get('Communications', 'drip', 'enabled', false)) {
			return;
		}

		$steps = Q_Config::get('Communications', 'drip', 'sequences', $sequenceId, array());
		if (empty($steps)) {
			return;
		}

		$streamName = 'Communications/drip/' . $sequenceId . '/' . $userId;
		$stream = Streams::fetchOne($userId, $userId, $streamName);
		if ($stream) {
			// Already enrolled — skip (idempotent)
			return;
		}

		$stream = Streams::create($userId, $userId, 'Communications/drip', array(
			'name'    => $streamName,
			'content' => Q::json_encode(array(
				'enrolledAt' => time(),
				'fields'     => $fields,
				'nextStep'   => 0
			))
		));
	}

	/**
	 * Process all due drip steps. Called by cron every minute.
	 *
	 * @method processAll
	 * @static
	 * @param {int} [$maxBatch]
	 * @return {array} ['sent'=>int, 'skipped'=>int]
	 */
	static function processAll($maxBatch = 1000)
	{
		$sequences = Q_Config::get('Communications', 'drip', 'sequences', array());
		$sent = $skipped = 0;

		foreach (array_keys($sequences) as $sequenceId) {
			$streams = Streams_Stream::select()
				->where(array('type' => 'Communications/drip'))
				->like('name', 'Communications/drip/' . $sequenceId . '/%')
				->limit($maxBatch)
				->fetchDbRows();

			foreach ($streams as $s) {
				$state   = Q::json_decode($s->content, true);
				$step    = (int)$state['nextStep'];
				$steps   = Q_Config::get('Communications', 'drip', 'sequences', $sequenceId, array());

				if ($step >= count($steps)) {
					continue; // Sequence complete
				}

				$stepConfig   = $steps[$step];
				$delay        = (int) Q::ifset($stepConfig, 'delay', 0);
				$due          = $state['enrolledAt'] + $delay;

				if (time() < $due) {
					continue; // Not yet due
				}

				$userId = $s->publisherId;
				$channel = Q::ifset($stepConfig, 'channel', 'email');

				if (Communications::isUnsubscribed($userId, $channel)) {
					$skipped++;
				} else {
					$templateId = $stepConfig['templateId'];
					$tpl = Streams::fetchOne($userId, $userId, $templateId);
					if ($tpl) {
						$rendered = Communications_Template::render($tpl, $state['fields']);
						Users::deliver($userId, 'Communications', 'drip', $state['fields'], array(
							'subject' => $rendered['subject'],
							'body'    => $rendered['body']
						));
						$sent++;
					}
				}

				// Advance step
				$state['nextStep'] = $step + 1;
				$s->content = Q::json_encode($state);
				$s->save();
			}
		}

		return array('sent' => $sent, 'skipped' => $skipped);
	}

	/**
	 * Unenroll a user from a drip sequence.
	 *
	 * @method unenroll
	 * @static
	 * @param {string} $userId
	 * @param {string} $sequenceId
	 */
	static function unenroll($userId, $sequenceId)
	{
		$streamName = 'Communications/drip/' . $sequenceId . '/' . $userId;
		$stream = Streams::fetchOne($userId, $userId, $streamName);
		if ($stream) {
			$stream->remove($userId);
		}
	}
}
