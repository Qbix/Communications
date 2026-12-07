<?php
/**
 * GET Communications/track/click/{messageId}
 *
 * Click-tracking redirect endpoint.
 * Records the click event then redirects to the target URL.
 *
 * Required query param: url (the destination, URL-encoded)
 */
function Communications_track_click_get($params = array())
{
	$messageId = Q::ifset($params, 'messageId', Q_Request::get('messageId', ''));
	$url       = Q_Request::get('url', '');

	if (!$url) {
		Q_Response::redirect(Q_Request::baseUrl());
		return;
	}

	// Validate URL to prevent open redirect abuse
	$parsed = parse_url($url);
	if (!$parsed || !in_array(Q::ifset($parsed, 'scheme', ''), array('http', 'https'))) {
		Q_Response::redirect(Q_Request::baseUrl());
		return;
	}

	if ($messageId) {
		Communications::recordClick($messageId, $url);
	}

	Q_Response::redirect($url);
}
