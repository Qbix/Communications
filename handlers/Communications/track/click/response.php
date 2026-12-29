<?php
/**
 * GET Communications/track/click/{messageId}
 *
 * Click-tracking redirect endpoint.
 * Records the click event then redirects to the target URL.
 *
 * Required query params: url (the destination, URL-encoded)
 * and sig (from Communications::signLink)
 */
function Communications_track_click_response($params = array())
{
	$messageId = (string) Q_Dispatcher::uri()->messageId;
	$url       = Q_Request::get('url', '');

	if (!$url) {
		Q_Response::redirect(Q_Request::baseUrl());
		return false;
	}

	// Validate URL to prevent open redirect abuse
	$parsed = parse_url($url);
	if (!$parsed || !in_array(Q::ifset($parsed, 'scheme', ''), array('http', 'https'))) {
		Q_Response::redirect(Q_Request::baseUrl());
		return false;
	}

	// Only follow links that we put in a message ourselves
	if (!hash_equals(Communications::signLink($messageId, $url), (string) Q_Request::get('sig', ''))) {
		Q_Response::redirect(Q_Request::baseUrl());
		return false;
	}

	if ($messageId) {
		Communications::recordClick($messageId, $url);
	}

	Q_Response::redirect($url);
	return false; // the response was handled
}
