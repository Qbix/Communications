<?php
/**
 * GET Communications/relay/status
 *
 * Returns the status of the configured relay channels (email, mobile/SMS).
 * Mirrors the webserver panel's /Q/api/relay/status endpoint.
 *
 * Requires admin or panel token authentication.
 *
 * Response:
 *   email    array  Email relay config summary (provider, from, enabled)
 *   mobile   array  Mobile/SMS relay config summary (provider, enabled)
 *   digest   array  Digest batch config (enabled, schedule)
 *   tracking array  Tracking config (opens, clicks, baseUrl)
 */
function Communications_relay_response($params = array())
{
	$user = Users::loggedInUser();
	if (!$user || !$user->hasRole('Users/admin')) {
		$token = Q_Request::get('token', Q::ifset($_SERVER, 'HTTP_X_PANEL_TOKEN', ''));
		$validTokens = Q_Config::get('Q', 'webserver', 'panel', 'tokens', array());
		if (!$token || !in_array($token, $validTokens)) {
			Q_Response::code(403);
			Q_Response::header('Content-Type: application/json');
			echo Q::json_encode(array('error' => 'Forbidden'));
			return false;
		}
	}

	// Email relay
	$emailRelay    = Q_Config::get('Communications', 'relay', 'email', array());
	$emailProvider = isset($emailRelay['provider']) ? $emailRelay['provider'] : 'smtp';
	$emailEnabled  = !empty($emailRelay['enabled']);

	$emailStatus = array(
		'provider' => $emailProvider,
		'enabled'  => $emailEnabled,
		'from'     => isset($emailRelay['from']) ? $emailRelay['from'] : null,
	);

	// Mobile/SMS relay
	$mobileRelay    = Q_Config::get('Communications', 'relay', 'mobile', array());
	$mobileProvider = isset($mobileRelay['provider']) ? $mobileRelay['provider'] : null;
	$mobileEnabled  = !empty($mobileRelay['enabled']);

	$mobileStatus = array(
		'provider' => $mobileProvider,
		'enabled'  => $mobileEnabled,
	);

	// Digest
	$digestCfg = Q_Config::get('Communications', 'digest', array());
	$digestStatus = array(
		'enabled'  => !empty($digestCfg['enabled']),
		'schedule' => isset($digestCfg['schedule']) ? $digestCfg['schedule'] : null,
	);

	// Tracking
	$trackingCfg = Q_Config::get('Communications', 'tracking', array());
	$trackingStatus = array(
		'opens'   => !empty($trackingCfg['opens']),
		'clicks'  => !empty($trackingCfg['clicks']),
		'baseUrl' => isset($trackingCfg['baseUrl']) ? $trackingCfg['baseUrl'] : null,
	);

	/**
	 * @event Communications/relay/status
	 */
	Q::event('Communications/relay/status', array(), 'after');

	Q_Response::header('Content-Type: application/json');
	echo Q::json_encode(array(
		'email'    => $emailStatus,
		'mobile'   => $mobileStatus,
		'digest'   => $digestStatus,
		'tracking' => $trackingStatus,
	));
	return false;
}
