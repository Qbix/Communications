<?php
function Communications_list_subscribe_post($params = array())
{
	$loggedInUser = Users::loggedInUser(true);
	Q_Request::requireFields(array('publisherId', 'streamName'), true);
	$publisherId  = $_REQUEST['publisherId'];
	$streamName   = $_REQUEST['streamName'];

	Communications_List::subscribe($publisherId, $streamName, $loggedInUser->id);

	Q_Response::setSlot('result', array('subscribed' => true));
}
