<?php
/**
 * @module Communications
 */

/**
 * Manages digest batching — queues individual messages and flushes
 * them as a single bundled email/SMS on a schedule.
 *
 * Queue is backed by a Streams/queue stream per user. The cron job
 * calls Communications_Digest::flush() to drain and send.
 *
 * @class Communications_Digest
 */
class Communications_Digest
{
	const QUEUE_TYPE = 'Communications/digest/queue';

	/**
	 * Add a message to a user's digest queue.
	 *
	 * @method enqueue
	 * @static
	 * @param {string} $userId
	 * @param {string} $templateId  Stream name of the Communications/template
	 * @param {array}  $fields      Merge fields for this item
	 * @param {string} $trackerId   Metrics tracker ID for attribution
	 */
	static function enqueue($userId, $templateId, $fields = array(), $trackerId = null)
	{
		$publisherId = $userId;
		$streamName  = 'Communications/digest/' . $userId;

		$stream = Streams::fetchOne($publisherId, $publisherId, $streamName);
		if (!$stream) {
			$stream = Streams::create($publisherId, $publisherId, self::QUEUE_TYPE, array(
				'name' => $streamName
			));
		}

		$stream->post($publisherId, array(
			'type'    => 'Communications/queued',
			'content' => Q::json_encode(array(
				'templateId' => $templateId,
				'fields'     => $fields,
				'trackerId'  => $trackerId,
				'queued_at'  => time()
			))
		), true);
	}

	/**
	 * Flush queued digest messages for a single user — renders all pending
	 * items, bundles them, and sends via Users::deliver().
	 *
	 * @method flushUser
	 * @static
	 * @param {string} $userId
	 * @return {int} Number of items flushed
	 */
	static function flushUser($userId)
	{
		$publisherId = $userId;
		$streamName  = 'Communications/digest/' . $userId;

		$stream = Streams::fetchOne($publisherId, $publisherId, $streamName);
		if (!$stream) {
			return 0;
		}

		// Fetch all queued messages
		$messages = Streams_Message::fetch($publisherId, $streamName, array(
			'type'    => 'Communications/queued',
			'fromOrdinal' => 1
		));

		if (empty($messages)) {
			return 0;
		}

		$items = array();
		foreach ($messages as $msg) {
			$data = Q::json_decode($msg->content, true);
			if (!$data) {
				continue;
			}
			$tpl = Streams::fetchOne($publisherId, $publisherId, $data['templateId']);
			if (!$tpl) {
				continue;
			}
			$rendered = Communications_Template::render($tpl, $data['fields']);
			$items[]  = $rendered;
		}

		if (empty($items)) {
			return 0;
		}

		// Render digest wrapper view
		$digestHtml = Q_View::render('Communications/email/digest.php', array(
			'items' => $items
		));

		Users::deliver($userId, 'Communications', 'digest', array(), array(
			'subject' => 'Your ' . date('l') . ' digest',
			'body'    => $digestHtml
		));

		// Archive the queue by posting a flush event, then leave consumed messages
		$stream->post($publisherId, array(
			'type'    => 'Communications/flushed',
			'content' => Q::json_encode(array('count' => count($items)))
		), true);

		return count($items);
	}

	/**
	 * Flush all users with pending digest messages. Called by cron.
	 *
	 * @method flushAll
	 * @static
	 * @param {int} [$maxBatch] Max number of users to process per run
	 * @return {array} ['users'=>int, 'messages'=>int]
	 */
	static function flushAll($maxBatch = 500)
	{
		// Find all active digest queue streams
		$streams = Streams_Stream::select()
			->where(array('type' => self::QUEUE_TYPE))
			->limit($maxBatch)
			->fetchDbRows();

		$totalUsers    = 0;
		$totalMessages = 0;

		foreach ($streams as $s) {
			$userId = $s->publisherId;
			$count  = self::flushUser($userId);
			if ($count > 0) {
				$totalUsers++;
				$totalMessages += $count;
			}
		}

		return array('users' => $totalUsers, 'messages' => $totalMessages);
	}
}
