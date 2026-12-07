<?php
/**
 * After handler: Users/email/bounce
 *
 * Fired by the Users plugin's /Q/users/email/bounce webhook handler
 * after it validates and normalises an SES/SendGrid bounce notification.
 *
 * $params:
 *   messageId   - the Communications message ID embedded in the email headers
 *   eventType   - 'bounce' | 'complaint' | 'delivered'
 *   email       - the recipient email address
 *   raw         - raw webhook payload array
 */
function Communications_after_Users_email_bounce($params = array())
{
	$messageId = Q::ifset($params, 'messageId', null);
	$eventType = Q::ifset($params, 'eventType', 'bounce');
	$raw       = Q::ifset($params, 'raw', array());

	if (!$messageId) {
		return; // Not a Communications-tracked message
	}

	Communications::recordDeliveryEvent($messageId, $eventType, array(
		'email' => Q::ifset($params, 'email', ''),
		'raw'   => $raw
	));
}
