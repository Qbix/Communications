<?php
/**
 * After handler: Users/mobile/status
 *
 * Fired by the Users plugin's /Q/users/mobile/status webhook handler
 * after it validates and normalises a Twilio status callback.
 *
 * $params:
 *   messageId  - the Communications message ID embedded in StatusCallback URL
 *   eventType  - 'delivered' | 'failed' | 'undelivered'
 *   to         - destination phone number
 *   raw        - raw POST payload
 */
function Communications_after_Users_mobile_status($params = array())
{
	$messageId = Q::ifset($params, 'messageId', null);
	$eventType = Q::ifset($params, 'eventType', 'delivered');
	$raw       = Q::ifset($params, 'raw', array());

	if (!$messageId) {
		return; // Not a Communications-tracked SMS
	}

	Communications::recordDeliveryEvent($messageId, $eventType, array(
		'to'  => Q::ifset($params, 'to', ''),
		'raw' => $raw
	));
}
