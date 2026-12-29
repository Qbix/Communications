<?php
/**
 * POST Communications/send
 *
 * Trigger a broadcast to a mailing list.
 *
 * Required:
 *   publisherId  - owner of the list
 *   streamName   - Communications/list stream name
 *   templateId   - Communications/template stream name
 *
 * Optional:
 *   fields       - JSON merge fields
 *   channel      - 'email' (default) or 'sms'
 *   digest       - 1 to queue in digest instead of sending now
 */
function Communications_send_post($params = array())
{
	Q_Request::requireFields(array('publisherId', 'streamName', 'templateId'), true);
	$publisherId = $_REQUEST['publisherId'];
	$streamName  = $_REQUEST['streamName'];
	$templateId  = $_REQUEST['templateId'];
	$fieldsJson  = Q_Request::get('fields', '{}');
	$channel     = Q_Request::get('channel', 'email');
	$digest      = (bool) Q_Request::get('digest', false);

	$fields = Q::json_decode($fieldsJson, true) ?: array();

	$loggedInUser = Users::loggedInUser(true);

	// Only the list publisher (or admin) may trigger a broadcast
	$list = Streams::fetchOne($publisherId, $publisherId, $streamName, true);
	if ($list->publisherId !== $loggedInUser->id) {
		Users::canManageContacts($loggedInUser->id, $publisherId, true);
	}

	$result = Communications::broadcast(
		$publisherId, $streamName, $templateId, $fields,
		array('channel' => $channel, 'digest' => $digest)
	);

	Q_Response::setSlot('result', $result);
}
