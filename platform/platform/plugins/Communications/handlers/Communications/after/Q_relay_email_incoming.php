<?php
/**
 * Communications/after/Q_relay_email_incoming
 *
 * Handles inbound email delivered by the server's native SMTP.
 * Normalizes params and delegates to Communications::routeInboundEmail(),
 * which threads the reply to the correct stream and fires
 * Q::event('Communications/email/routed') for app plugins.
 *
 * @param {array} $params from Q/relay/email/incoming event
 * @param {array} &$result
 */
function Communications_after_Q_relay_email_incoming($params, &$result)
{
	// Strip raw attachment data to avoid memory spikes.
	// Handlers that need the content can read $params['raw'].
	$attachments = array();
	foreach ((array) Q::ifset($params, 'attachments', array()) as $att) {
		$attachments[] = array(
			'filename'    => Q::ifset($att, 'filename', ''),
			'contentType' => Q::ifset($att, 'contentType', 'application/octet-stream'),
			'size'        => Q::ifset($att, 'size', 0),
		);
	}

	$cleaned = array(
		'from'        => Q::ifset($params, 'from', ''),
		'to'          => (array) Q::ifset($params, 'to', array()),
		'subject'     => Q::ifset($params, 'subject', ''),
		'text'        => Q::ifset($params, 'text', ''),
		'html'        => Q::ifset($params, 'html', ''),
		'headers'     => (array) Q::ifset($params, 'headers', array()),
		'attachments' => $attachments,
		'messageId'   => Q::ifset($params, 'messageId', ''),
		'raw'         => Q::ifset($params, 'raw', ''),
		'domain'      => Q::ifset($params, 'domain', ''),
	);

	$result = Communications::routeInboundEmail($cleaned);
}
