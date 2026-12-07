<?php
function Communications_list_subscribe_post($params = array())
{
	$loggedInUser = Users::loggedInUser(true);
	$publisherId  = Q_Request::required('publisherId');
	$streamName   = Q_Request::required('streamName');

	Communications_List::subscribe($publisherId, $streamName, $loggedInUser->id);

	Q_Response::setSlot('result', array('subscribed' => true));
}
