<?php
/**
 * GET Communications/track/open/{messageId}
 *
 * Open-tracking pixel endpoint. Records the open event and returns
 * a 1×1 transparent GIF so email clients that load images trigger it.
 */
function Communications_track_open_get($params = array())
{
	$messageId = Q::ifset($params, 'messageId', Q_Request::get('messageId', ''));

	if ($messageId) {
		Communications::recordOpen($messageId);
	}

	// 1×1 transparent GIF
	$gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');

	header('Content-Type: image/gif');
	header('Content-Length: ' . strlen($gif));
	header('Cache-Control: no-cache, no-store, must-revalidate');
	header('Pragma: no-cache');
	header('Expires: 0');

	echo $gif;
	exit;
}
