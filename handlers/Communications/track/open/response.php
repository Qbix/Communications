<?php
/**
 * GET Communications/track/open/{messageId}
 *
 * Open-tracking pixel endpoint. Records the open event and returns
 * a 1×1 transparent GIF so email clients that load images trigger it.
 */
function Communications_track_open_response($params = array())
{
	$messageId = (string) Q_Dispatcher::uri()->messageId;

	if ($messageId) {
		Communications::recordOpen($messageId);
	}

	// 1×1 transparent GIF
	$gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');

	Q_Response::header('Content-Type: image/gif');
	Q_Response::header('Content-Length: ' . strlen($gif));
	Q_Response::header('Cache-Control: no-cache, no-store, must-revalidate');
	Q_Response::header('Pragma: no-cache');
	Q_Response::header('Expires: 0');

	echo $gif;
	return false; // the response was handled
}
