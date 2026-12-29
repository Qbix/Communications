<?php
/**
 * POST Communications/abtest
 *
 * A/B test management.
 *
 * Actions: create, status, evaluate, cancel
 */
function Communications_abtest_post($params = array())
{
	$loggedInUser = Users::loggedInUser(true);
	$action = Q_Request::get('action', 'status');

	switch ($action) {

	case 'create':
		Q_Request::requireFields(array('name', 'variants'), true);
		$name = $_REQUEST['name'];
		$variants = $_REQUEST['variants'];
		if (is_string($variants)) {
			$variants = Q::json_decode($variants, true);
		}
		if (!is_array($variants) || count($variants) < 2) {
			throw new Q_Exception("variants must be an array of at least 2 items");
		}

		$options = array();
		$metric = Q_Request::get('metric', null);
		if ($metric) $options['metric'] = $metric;
		$confidence = Q_Request::get('confidence', null);
		if ($confidence) $options['confidence'] = (float) $confidence;
		$minSends = Q_Request::get('minSendsPerVariant', null);
		if ($minSends) $options['minSendsPerVariant'] = (int) $minSends;
		$maxHours = Q_Request::get('maxDurationHours', null);
		if ($maxHours) $options['maxDurationHours'] = (int) $maxHours;

		$result = Communications_ABTest::create(
			$loggedInUser->id, $name, $variants, $options
		);

		Q_Response::setSlot('result', $result);
		return;

	case 'status':
		Q_Request::requireFields(array('testId'), true);
		$testId = $_REQUEST['testId'];
		$result = Communications_ABTest::status($testId);
		if (!$result) {
			throw new Q_Exception("Test not found");
		}
		Q_Response::setSlot('result', $result);
		return;

	case 'evaluate':
		$testId = Q_Request::get('testId', null);
		if ($testId) {
			$result = Communications_ABTest::evaluate($testId);
			Q_Response::setSlot('result', array(
				'testId' => $testId,
				'concluded' => $result !== null,
				'result' => $result
			));
		} else {
			// Evaluate all running tests
			$results = Communications_ABTest::evaluateAll();
			Q_Response::setSlot('result', array(
				'evaluated' => count($results),
				'results' => $results
			));
		}
		return;

	case 'cancel':
		Q_Request::requireFields(array('testId'), true);
		$testId = $_REQUEST['testId'];
		$db = Db::connect('Communications');
		$prefix = $db->prefix();
		$db->rawQuery(
			"UPDATE {$prefix}communications_ab_test
			 SET status = 'cancelled', concludedTime = NOW(),
			     concludedReason = 'manual'
			 WHERE testId = " . $db->quote($testId) . "
			 AND publisherId = " . $db->quote($loggedInUser->id)
		)->execute();
		Q_Response::setSlot('result', array('cancelled' => true));
		return;
	}

	throw new Q_Exception("Unknown action: {$action}");
}
