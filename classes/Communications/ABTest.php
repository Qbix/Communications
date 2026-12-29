<?php
/**
 * @module Communications
 */

/**
 * A/B testing engine for Communications templates.
 *
 * Creates split tests with 2+ template variants, deterministically
 * assigns recipients to variants using Q_Utils::variant(), tracks
 * performance, and auto-declares a winner when statistical significance
 * is reached. The scheduler (Qbix webserver cron) calls evaluate()
 * periodically to check running tests.
 *
 * Usage:
 *
 *   // Create a test with two subject line variants
 *   $test = Communications_ABTest::create($publisherId, 'subject-test', array(
 *       array('templateId' => 'Communications/template/welcome-a',
 *             'label' => 'Friendly subject'),
 *       array('templateId' => 'Communications/template/welcome-b',
 *             'label' => 'Urgent subject')
 *   ));
 *
 *   // During broadcast, pick the right variant for each user
 *   $variant = Communications_ABTest::assign($test['testId'], $userId);
 *   // $variant is the templateId to use for this recipient
 *
 *   // The cron evaluator checks all running tests
 *   Communications_ABTest::evaluateAll();
 *
 * @class Communications_ABTest
 */
class Communications_ABTest
{
	/**
	 * Create a new A/B test.
	 *
	 * @method create
	 * @static
	 * @param {string} $publisherId Owner of the test
	 * @param {string} $name Human-readable test name
	 * @param {array} $variants Array of variant definitions, each with:
	 *   templateId (string) — Communications/template stream name
	 *   label (string, optional) — human label for this variant
	 * @param {array} [$options]
	 *   @param {string} [$options.metric='clickRate'] 'openRate' or 'clickRate'
	 *   @param {float}  [$options.confidence=0.95] Required confidence level
	 *   @param {int}    [$options.minSendsPerVariant=50] Min sends before evaluation
	 *   @param {int}    [$options.maxDurationHours=168] Auto-conclude after this (1 week default)
	 * @return {array} {testId, variants}
	 */
	static function create($publisherId, $name, $variants, $options = array())
	{
		if (count($variants) < 2) {
			throw new Q_Exception("A/B test requires at least 2 variants");
		}

		$metric = Q::ifset($options, 'metric', 'clickRate');
		$confidence = Q::ifset($options, 'confidence', 0.95);
		$minSends = (int) Q::ifset($options, 'minSendsPerVariant', 50);
		$maxHours = (int) Q::ifset($options, 'maxDurationHours', 168);

		$db = Db::connect('Communications');
		$prefix = $db->prefix();

		$testId = uniqid('ab-', true);

		$db->rawQuery(
			"INSERT INTO {$prefix}communications_ab_test
			 (testId, publisherId, name, metric, confidence,
			  minSendsPerVariant, variantCount, status, insertedTime, expiresTime)
			 VALUES (
			   " . $db->quote($testId) . ",
			   " . $db->quote($publisherId) . ",
			   " . $db->quote($name) . ",
			   " . $db->quote($metric) . ",
			   {$confidence},
			   {$minSends},
			   " . count($variants) . ",
			   'running',
			   NOW(),
			   DATE_ADD(NOW(), INTERVAL {$maxHours} HOUR)
			 )"
		)->execute();

		$variantResults = array();
		foreach ($variants as $i => $v) {
			$templateId = $v['templateId'];
			$label = Q::ifset($v, 'label', 'Variant ' . chr(65 + $i));

			$db->rawQuery(
				"INSERT INTO {$prefix}communications_ab_variant
				 (testId, variantIndex, templateId, label)
				 VALUES (
				   " . $db->quote($testId) . ",
				   {$i},
				   " . $db->quote($templateId) . ",
				   " . $db->quote($label) . "
				 )"
			)->execute();

			$variantResults[] = array(
				'variantIndex' => $i,
				'templateId' => $templateId,
				'label' => $label
			);
		}

		return array(
			'testId' => $testId,
			'variants' => $variantResults
		);
	}

	/**
	 * Assign a user to a variant in an A/B test.
	 *
	 * Uses Q_Utils::variant() for deterministic, consistent assignment.
	 * If the test has concluded, returns the winning variant for everyone.
	 *
	 * @method assign
	 * @static
	 * @param {string} $testId
	 * @param {string} $userId Recipient user ID (used as session ID for hashing)
	 * @return {array} {variantIndex, templateId, label}
	 */
	static function assign($testId, $userId)
	{
		$db = Db::connect('Communications');
		$prefix = $db->prefix();

		// Load test
		$test = $db->rawQuery(
			"SELECT * FROM {$prefix}communications_ab_test
			 WHERE testId = " . $db->quote($testId)
		)->fetch(PDO::FETCH_ASSOC);

		if (!$test) {
			throw new Q_Exception("A/B test not found: $testId");
		}

		// If test has a winner, always return the winner
		if ($test['status'] === 'concluded' && $test['winnerIndex'] !== null) {
			$winner = $db->rawQuery(
				"SELECT * FROM {$prefix}communications_ab_variant
				 WHERE testId = " . $db->quote($testId) . "
				 AND variantIndex = " . (int) $test['winnerIndex']
			)->fetch(PDO::FETCH_ASSOC);

			return array(
				'variantIndex' => (int) $winner['variantIndex'],
				'templateId' => $winner['templateId'],
				'label' => $winner['label']
			);
		}

		// Deterministic assignment using Q_Utils::variant()
		$variantCount = (int) $test['variantCount'];

		// Q_Utils::variant returns bool for 2 segments. For N segments,
		// we need to hash into N buckets manually using the same algo.
		$seed = crc32($testId); // test-specific seed
		$mixedStr = $userId . ":" . 0 . ":" . $seed;
		$hash = 0x811c9dc5;
		$length = strlen($mixedStr);
		for ($i = 0; $i < $length; $i++) {
			$hash ^= ord($mixedStr[$i]);
			$hash = (int) (($hash * 0x01000193) & 0xFFFFFFFF);
		}
		// Finalizer (same as Q_Utils::variant)
		$hash ^= Q_Utils::unsigned_right_shift($hash, 16);
		$hash = (int) (($hash * 0x85ebca6b) & 0xFFFFFFFF);
		$hash ^= Q_Utils::unsigned_right_shift($hash, 13);
		$hash = (int) (($hash * 0xc2b2ae35) & 0xFFFFFFFF);
		$hash = Q_Utils::unsigned_right_shift(
			$hash ^ Q_Utils::unsigned_right_shift($hash, 16), 0
		);
		$hash = $hash & 0xFFFFFFFF;
		$variantIndex = $hash % $variantCount;

		// Load the variant
		$variant = $db->rawQuery(
			"SELECT * FROM {$prefix}communications_ab_variant
			 WHERE testId = " . $db->quote($testId) . "
			 AND variantIndex = " . $variantIndex
		)->fetch(PDO::FETCH_ASSOC);

		if (!$variant) {
			throw new Q_Exception("Variant $variantIndex not found in test $testId");
		}

		// Record the assignment (increment sentCount)
		$db->rawQuery(
			"UPDATE {$prefix}communications_ab_variant
			 SET sentCount = sentCount + 1
			 WHERE testId = " . $db->quote($testId) . "
			 AND variantIndex = " . $variantIndex
		)->execute();

		return array(
			'variantIndex' => $variantIndex,
			'templateId' => $variant['templateId'],
			'label' => $variant['label']
		);
	}

	/**
	 * Record an event (open or click) for a variant.
	 * Called from Communications::recordOpen() and recordClick().
	 *
	 * @method recordEvent
	 * @static
	 * @param {string} $testId
	 * @param {int} $variantIndex
	 * @param {string} $event 'open' or 'click'
	 */
	static function recordEvent($testId, $variantIndex, $event)
	{
		$db = Db::connect('Communications');
		$prefix = $db->prefix();

		$col = ($event === 'click') ? 'clickCount' : 'openCount';

		$db->rawQuery(
			"UPDATE {$prefix}communications_ab_variant
			 SET {$col} = {$col} + 1
			 WHERE testId = " . $db->quote($testId) . "
			 AND variantIndex = " . (int) $variantIndex
		)->execute();
	}

	/**
	 * Evaluate a single test for statistical significance.
	 *
	 * Uses a two-proportion z-test: compares the best-performing variant
	 * against each other variant. If the best beats all others at the
	 * configured confidence level, declares a winner.
	 *
	 * @method evaluate
	 * @static
	 * @param {string} $testId
	 * @return {array|null} {winner, confidence} or null if no conclusion yet
	 */
	static function evaluate($testId)
	{
		$db = Db::connect('Communications');
		$prefix = $db->prefix();

		$test = $db->rawQuery(
			"SELECT * FROM {$prefix}communications_ab_test
			 WHERE testId = " . $db->quote($testId)
		)->fetch(PDO::FETCH_ASSOC);

		if (!$test || $test['status'] !== 'running') {
			return null;
		}

		$variants = $db->rawQuery(
			"SELECT * FROM {$prefix}communications_ab_variant
			 WHERE testId = " . $db->quote($testId) . "
			 ORDER BY variantIndex"
		)->fetchAll(PDO::FETCH_ASSOC);

		$minSends = (int) $test['minSendsPerVariant'];
		$requiredConfidence = (float) $test['confidence'];
		$metric = $test['metric']; // 'openRate' or 'clickRate'

		// Check if all variants have enough sends
		foreach ($variants as $v) {
			if ((int) $v['sentCount'] < $minSends) {
				// Check if expired
				if (strtotime($test['expiresTime']) < time()) {
					return self::_conclude($testId, $variants, $metric, 'expired');
				}
				return null; // Not enough data yet
			}
		}

		// Compute rates
		$rates = array();
		foreach ($variants as $v) {
			$sent = (int) $v['sentCount'];
			if ($metric === 'clickRate') {
				$rates[] = $sent > 0 ? (int) $v['clickCount'] / $sent : 0;
			} else {
				$rates[] = $sent > 0 ? (int) $v['openCount'] / $sent : 0;
			}
		}

		// Find the best variant
		$bestIdx = 0;
		$bestRate = $rates[0];
		for ($i = 1; $i < count($rates); $i++) {
			if ($rates[$i] > $bestRate) {
				$bestRate = $rates[$i];
				$bestIdx = $i;
			}
		}

		// Two-proportion z-test: best vs each other
		$allSignificant = true;
		$lowestConfidence = 1.0;

		for ($i = 0; $i < count($variants); $i++) {
			if ($i === $bestIdx) continue;

			$n1 = (int) $variants[$bestIdx]['sentCount'];
			$n2 = (int) $variants[$i]['sentCount'];
			$p1 = $rates[$bestIdx];
			$p2 = $rates[$i];

			if ($p1 <= $p2) {
				$allSignificant = false;
				break;
			}

			// Pooled proportion
			$pooled = ($p1 * $n1 + $p2 * $n2) / ($n1 + $n2);
			if ($pooled <= 0 || $pooled >= 1) {
				$allSignificant = false;
				break;
			}

			$se = sqrt($pooled * (1 - $pooled) * (1/$n1 + 1/$n2));
			if ($se <= 0) {
				$allSignificant = false;
				break;
			}

			$z = ($p1 - $p2) / $se;

			// Convert z-score to confidence (one-tailed)
			// Using approximation: Φ(z) ≈ 1 - φ(z)/z for large z
			// For practical values, use a lookup
			$conf = self::_zToConfidence($z);

			if ($conf < $requiredConfidence) {
				$allSignificant = false;
			}
			$lowestConfidence = min($lowestConfidence, $conf);
		}

		if ($allSignificant) {
			return self::_conclude($testId, $variants, $metric, 'significant', $bestIdx, $lowestConfidence);
		}

		// Check expiration
		if (strtotime($test['expiresTime']) < time()) {
			return self::_conclude($testId, $variants, $metric, 'expired', $bestIdx, $lowestConfidence);
		}

		return null;
	}

	/**
	 * Evaluate all running A/B tests. Called by cron.
	 *
	 * @method evaluateAll
	 * @static
	 * @return {array} [{testId, result}]
	 */
	static function evaluateAll()
	{
		$db = Db::connect('Communications');
		$prefix = $db->prefix();

		$tests = $db->rawQuery(
			"SELECT testId FROM {$prefix}communications_ab_test
			 WHERE status = 'running'"
		)->fetchAll(PDO::FETCH_COLUMN);

		$results = array();
		foreach ($tests as $testId) {
			$result = self::evaluate($testId);
			if ($result) {
				$results[] = array(
					'testId' => $testId,
					'result' => $result
				);
			}
		}
		return $results;
	}

	/**
	 * Get the status of a test, including per-variant performance.
	 *
	 * @method status
	 * @static
	 * @param {string} $testId
	 * @return {array}
	 */
	static function status($testId)
	{
		$db = Db::connect('Communications');
		$prefix = $db->prefix();

		$test = $db->rawQuery(
			"SELECT * FROM {$prefix}communications_ab_test
			 WHERE testId = " . $db->quote($testId)
		)->fetch(PDO::FETCH_ASSOC);

		if (!$test) {
			return null;
		}

		$variants = $db->rawQuery(
			"SELECT * FROM {$prefix}communications_ab_variant
			 WHERE testId = " . $db->quote($testId) . "
			 ORDER BY variantIndex"
		)->fetchAll(PDO::FETCH_ASSOC);

		$variantData = array();
		foreach ($variants as $v) {
			$sent = (int) $v['sentCount'];
			$variantData[] = array(
				'variantIndex' => (int) $v['variantIndex'],
				'templateId' => $v['templateId'],
				'label' => $v['label'],
				'sentCount' => $sent,
				'openCount' => (int) $v['openCount'],
				'clickCount' => (int) $v['clickCount'],
				'openRate' => $sent > 0 ? round((int) $v['openCount'] / $sent, 4) : 0,
				'clickRate' => $sent > 0 ? round((int) $v['clickCount'] / $sent, 4) : 0
			);
		}

		return array(
			'testId' => $test['testId'],
			'name' => $test['name'],
			'status' => $test['status'],
			'metric' => $test['metric'],
			'winnerIndex' => $test['winnerIndex'] !== null ? (int) $test['winnerIndex'] : null,
			'concludedReason' => $test['concludedReason'],
			'variants' => $variantData
		);
	}

	// ── Private helpers ──────────────────────────────────────────

	/**
	 * Conclude a test by declaring a winner (or no winner).
	 */
	private static function _conclude($testId, $variants, $metric, $reason, $winnerIdx = null, $confidence = null)
	{
		$db = Db::connect('Communications');
		$prefix = $db->prefix();

		// If expired without significance, pick the best-performing anyway
		if ($reason === 'expired' && $winnerIdx === null) {
			$bestRate = -1;
			$col = ($metric === 'clickRate') ? 'clickCount' : 'openCount';
			foreach ($variants as $i => $v) {
				$sent = (int) $v['sentCount'];
				$rate = $sent > 0 ? (int) $v[$col] / $sent : 0;
				if ($rate > $bestRate) {
					$bestRate = $rate;
					$winnerIdx = $i;
				}
			}
		}

		$db->rawQuery(
			"UPDATE {$prefix}communications_ab_test
			 SET status = 'concluded',
			     winnerIndex = " . ($winnerIdx !== null ? (int) $winnerIdx : 'NULL') . ",
			     concludedReason = " . $db->quote($reason) . ",
			     concludedTime = NOW()
			 WHERE testId = " . $db->quote($testId)
		)->execute();

		$winnerLabel = null;
		$winnerTemplateId = null;
		if ($winnerIdx !== null && isset($variants[$winnerIdx])) {
			$winnerLabel = $variants[$winnerIdx]['label'];
			$winnerTemplateId = $variants[$winnerIdx]['templateId'];
		}

		return array(
			'winner' => $winnerIdx,
			'winnerLabel' => $winnerLabel,
			'winnerTemplateId' => $winnerTemplateId,
			'reason' => $reason,
			'confidence' => $confidence
		);
	}

	/**
	 * Approximate z-score to one-tailed confidence level.
	 * Uses a rational approximation of the normal CDF.
	 *
	 * @param float $z
	 * @return float confidence (0 to 1)
	 */
	private static function _zToConfidence($z)
	{
		if ($z < 0) return 0.5;

		// Abramowitz and Stegun approximation 7.1.26
		$p = 0.3275911;
		$a1 = 0.254829592;
		$a2 = -0.284496736;
		$a3 = 1.421413741;
		$a4 = -1.453152027;
		$a5 = 1.061405429;

		$t = 1.0 / (1.0 + $p * $z / sqrt(2));
		$erf = 1 - ($a1*$t + $a2*$t*$t + $a3*pow($t,3) + $a4*pow($t,4) + $a5*pow($t,5))
			   * exp(-$z*$z/2);

		return 0.5 * (1 + $erf);
	}
}
