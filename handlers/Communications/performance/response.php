<?php
/**
 * GET Communications/performance
 *
 * Returns template performance rankings based on open/click tracking data.
 * Requires admin or the publisher to be the logged-in user.
 *
 * Query params:
 *   publisherId (optional, defaults to logged-in user)
 *   metric      (optional, 'openRate' or 'clickRate', default 'clickRate')
 *   channel     (optional, 'email' or 'sms', default 'email')
 *   minSends    (optional, default 5)
 *   limit       (optional, default 20)
 */
function Communications_performance_response($params = array())
{
	$loggedInUser = Users::loggedInUser(true);
	$publisherId = Q_Request::get('publisherId', $loggedInUser->id);

	// Only the publisher or an admin may view performance data
	if ($publisherId !== $loggedInUser->id
		&& !$loggedInUser->hasRole('Users/admin')
	) {
		throw new Q_Exception("Not authorized to view this publisher's data");
	}

	$options = array(
		'metric'   => Q_Request::get('metric', 'clickRate'),
		'channel'  => Q_Request::get('channel', 'email'),
		'minSends' => (int) Q_Request::get('minSends', 5),
		'limit'    => (int) Q_Request::get('limit', 20)
	);

	$ranked = Communications_Template::rankByPerformance($publisherId, $options);

	// Also get the best-performing template
	$best = Communications_Template::bestPerforming(
		$publisherId, $options['metric'], $options['channel']
	);

	Q_Response::setSlot('result', array(
		'rankings' => $ranked,
		'best' => $best,
		'metric' => $options['metric'],
		'channel' => $options['channel']
	));
}
