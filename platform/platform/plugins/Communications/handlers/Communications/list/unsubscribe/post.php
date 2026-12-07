<?php
function Communications_list_unsubscribe_post($params = array())
{
	$loggedInUser = Users::loggedInUser(true);
	$publisherId  = Q_Request::required('publisherId');
	$streamName   = Q_Request::required('streamName');
	$channel      = Q_Request::get('channel', 'all');

	Communications_List::unsubscribe($publisherId, $streamName, $loggedInUser->id, $channel);

	Q_Response::setSlot('result', array('unsubscribed' => true));
}
