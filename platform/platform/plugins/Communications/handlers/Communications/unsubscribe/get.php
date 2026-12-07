<?php
/**
 * GET Communications/unsubscribe/{token}
 *
 * One-click unsubscribe landing page.
 * Validates the signed token, records the opt-out, and renders a
 * confirmation view.
 */
function Communications_unsubscribe_get($params = array())
{
	$token = Q::ifset($params, 'token', Q_Request::get('token', ''));

	if (!$token) {
		Q_Response::setSlot('content', Q_View::render(
			'Communications/unsubscribe/error.php',
			array('error' => 'Missing token')
		));
		return;
	}

	// Validate token: payload.sig
	$parts = explode('.', $token, 2);
	if (count($parts) !== 2) {
		Q_Response::setSlot('content', Q_View::render(
			'Communications/unsubscribe/error.php',
			array('error' => 'Invalid token')
		));
		return;
	}

	list($payload, $sig) = $parts;
	$expected = substr(hash_hmac('sha256', $payload, Q_Config::get('Q', 'internal', 'secret', '')), 0, 16);

	if (!hash_equals($expected, $sig)) {
		Q_Response::setSlot('content', Q_View::render(
			'Communications/unsubscribe/error.php',
			array('error' => 'Invalid or expired token')
		));
		return;
	}

	$data    = Q::json_decode(base64_decode($payload), true);
	$userId  = Q::ifset($data, 'u', null);
	$channel = Q::ifset($data, 'c', 'email');
	$expiry  = Q::ifset($data, 'exp', 0);

	if (!$userId || time() > $expiry) {
		Q_Response::setSlot('content', Q_View::render(
			'Communications/unsubscribe/error.php',
			array('error' => 'Token expired')
		));
		return;
	}

	Communications::unsubscribe($userId, $channel, 'one_click');

	Q_Response::setSlot('content', Q_View::render(
		'Communications/unsubscribe/success.php',
		array('channel' => $channel)
	));
}
