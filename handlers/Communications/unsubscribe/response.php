<?php
/**
 * GET Communications/unsubscribe/{token}
 *
 * One-click unsubscribe landing page.
 * Validates the signed token, records the opt-out, and renders a
 * confirmation view.
 */
function Communications_unsubscribe_response($params = array())
{
	$token = (string) Q_Dispatcher::uri()->token;

	if (!$token) {
		echo Q::view(
			'Communications/unsubscribe/error.php',
			array('error' => 'Missing token')
		);
		return false;
	}

	// Validate token: payload.sig
	$parts = explode('.', $token, 2);
	if (count($parts) !== 2) {
		echo Q::view(
			'Communications/unsubscribe/error.php',
			array('error' => 'Invalid token')
		);
		return false;
	}

	list($payload, $sig) = $parts;
	$expected = substr(hash_hmac('sha256', $payload, Q_Config::get('Q', 'internal', 'secret', '')), 0, 16);

	if (!hash_equals($expected, $sig)) {
		echo Q::view(
			'Communications/unsubscribe/error.php',
			array('error' => 'Invalid or expired token')
		);
		return false;
	}

	$data    = Q::json_decode(base64_decode($payload), true);
	$userId  = Q::ifset($data, 'u', null);
	$channel = Q::ifset($data, 'c', 'email');
	$expiry  = Q::ifset($data, 'exp', 0);

	if (!$userId || time() > $expiry) {
		echo Q::view(
			'Communications/unsubscribe/error.php',
			array('error' => 'Token expired')
		);
		return false;
	}

	Communications::unsubscribe($userId, $channel, 'one_click');

	echo Q::view(
		'Communications/unsubscribe/success.php',
		array('channel' => $channel)
	);
	return false; // the view is a whole page
}
