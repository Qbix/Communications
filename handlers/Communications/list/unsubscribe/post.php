<?php
function Communications_list_unsubscribe_post($params = array())
{
	$loggedInUser = Users::loggedInUser(true);
	Q_Request::requireFields(array('publisherId', 'streamName'), true);
	$publisherId  = $_REQUEST['publisherId'];
	$streamName   = $_REQUEST['streamName'];
	$channel      = Q_Request::get('channel', 'all');

	Communications_List::unsubscribe($publisherId, $streamName, $loggedInUser->id, $channel);

	Q_Response::setSlot('result', array('unsubscribed' => true));
}
