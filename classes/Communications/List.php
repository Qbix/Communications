<?php
/**
 * @module Communications
 */

/**
 * Represents a Communications/list stream — a mailing list with
 * subscribers backed by Streams participation and Users_Contact labels.
 *
 * @class Communications_List
 */
class Communications_List
{
	/**
	 * Create a new mailing list stream.
	 *
	 * @method create
	 * @static
	 * @param {string} $publisherId  Owner of the list
	 * @param {string} $title        Human-readable list name
	 * @param {array}  [$attributes] Extra stream attributes
	 * @return {Streams_Stream}
	 */
	static function create($publisherId, $title, $attributes = array())
	{
		$stream = Streams::create($publisherId, $publisherId, 'Communications/list', array(
			'title'      => $title,
			'attributes' => Q::json_encode($attributes)
		));
		return $stream;
	}

	/**
	 * Subscribe a user to a mailing list.
	 * Sets up Streams participation and removes any unsubscribe opt-out.
	 *
	 * @method subscribe
	 * @static
	 * @param {string} $publisherId
	 * @param {string} $streamName
	 * @param {string} $userId
	 */
	static function subscribe($publisherId, $streamName, $userId)
	{
		$stream = Streams::fetchOne($publisherId, $publisherId, $streamName, true);

		// Join stream (level 10 = subscribed)
		Streams::join($userId, $publisherId, array($stream), array('skipAccess' => true));

		// Remove unsubscribe opt-out
		foreach (array('email', 'sms') as $channel) {
			Communications::resubscribe($userId, $channel);
		}

		// Log the subscription event
		$stream->post($publisherId, array(
			'type'    => 'Communications/subscribed',
			'content' => Q::json_encode(array('userId' => $userId))
		), true);
	}

	/**
	 * Remove a user from a mailing list.
	 *
	 * @method unsubscribe
	 * @static
	 * @param {string} $publisherId
	 * @param {string} $streamName
	 * @param {string} $userId
	 * @param {string} $channel 'email', 'sms', or 'all'
	 */
	static function unsubscribe($publisherId, $streamName, $userId, $channel = 'all')
	{
		// Leave stream participation
		Streams::leave($userId, $publisherId, array($streamName), array('skipAccess' => true));

		$channels = ($channel === 'all') ? array('email', 'sms') : array($channel);
		foreach ($channels as $ch) {
			Communications::unsubscribe($userId, $ch, 'list:' . $streamName);
		}

		$stream = Streams::fetchOne($publisherId, $publisherId, $streamName);
		if ($stream) {
			$stream->post($publisherId, array(
				'type'    => 'Communications/unsubscribed',
				'content' => Q::json_encode(array(
					'userId'  => $userId,
					'channel' => $channel
				))
			), true);
		}
	}

	/**
	 * Return all active subscriber user IDs for a list.
	 *
	 * @method subscribers
	 * @static
	 * @param {string} $publisherId
	 * @param {string} $streamName
	 * @param {array}  [$options]
	 *   @param {string} [$options.channel] Filter to users with a valid email or mobile
	 * @return {array} of userId strings
	 */
	static function subscribers($publisherId, $streamName, $options = array())
	{
		$participants = Streams_Participant::select()
			->where(array(
				'publisherId' => $publisherId,
				'streamName'  => $streamName,
				'state'       => 'participating'
			))
			->fetchDbRows();

		$userIds = array();
		foreach ($participants as $p) {
			// Skip global unsubscribes
			$channel = Q::ifset($options, 'channel', null);
			if ($channel && Communications::isUnsubscribed($p->userId, $channel)) {
				continue;
			}
			$userIds[] = $p->userId;
		}
		return $userIds;
	}

	/**
	 * Count active subscribers.
	 *
	 * @method count
	 * @static
	 * @param {string} $publisherId
	 * @param {string} $streamName
	 * @return {int}
	 */
	static function count($publisherId, $streamName)
	{
		return Streams_Participant::select('COUNT(*) c')
			->where(array(
				'publisherId' => $publisherId,
				'streamName'  => $streamName,
				'state'       => 'participating'
			))
			->fetchAll(PDO::FETCH_COLUMN)[0];
	}
}
