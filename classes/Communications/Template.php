<?php
/**
 * @module Communications
 */

/**
 * Manages Communications/template streams — reusable email/SMS templates
 * rendered via Q::view with merge fields. Also provides performance
 * ranking based on open/click tracking data.
 *
 * @class Communications_Template
 */
class Communications_Template
{
	/**
	 * Create a message template stream.
	 *
	 * @method create
	 * @static
	 * @param {string} $publisherId
	 * @param {string} $title        Display name of the template
	 * @param {string} $channel      'email' or 'sms'
	 * @param {string} $subject      Email subject line (ignored for SMS); supports {{merge}} tags
	 * @param {string} $body         Template body (HTML for email, plain text for SMS)
	 * @param {string} [$viewName]   Q::view path override; defaults to Communications/email/default.php
	 * @return {Streams_Stream}
	 */
	static function create(
		$publisherId, $title, $channel, $subject, $body, $viewName = null
	) {
		if (!$viewName) {
			$viewName = ($channel === 'email')
				? 'Communications/email/default'
				: 'Communications/sms/default';
		}

		$stream = Streams::create($publisherId, $publisherId, 'Communications/template', array(
			'title'   => $title,
			'content' => $subject,
			'attributes' => Q::json_encode(array(
				'channel'      => $channel,
				'body'         => $body,
				'templateName' => $viewName
			))
		));
		return $stream;
	}

	/**
	 * Render a template for a single recipient.
	 *
	 * @method render
	 * @static
	 * @param {Streams_Stream} $template  A Communications/template stream
	 * @param {array}          $fields    Merge fields
	 * @return {array} ['subject'=>string, 'body'=>string, 'channel'=>string]
	 */
	static function render(Streams_Stream $template, $fields = array())
	{
		$attrs   = $template->getAllAttributes();
		$channel = Q::ifset($attrs, 'channel', 'email');
		$rawBody = Q::ifset($attrs, 'body', '');
		$viewName = Q::ifset($attrs, 'templateName', 'Communications/email/default');

		// Subject: simple {{variable}} replacement
		$subject = self::interpolate($template->content, $fields);

		// Body: rendered through Q::view if template file exists, else plain interpolation
		$body = Q::canView($viewName . '.php')
			? Q::view($viewName . '.php', array_merge($fields, array(
				'body' => self::interpolate($rawBody, $fields)
			)))
			: self::interpolate($rawBody, $fields);

		return array(
			'subject' => $subject,
			'body'    => $body,
			'channel' => $channel
		);
	}

	/**
	 * Rank templates by performance (open rate, click rate) from
	 * the communications_send tracking table.
	 *
	 * Returns templates ordered by the chosen metric, with enough
	 * sends to be statistically meaningful ($minSends).
	 *
	 * @method rankByPerformance
	 * @static
	 * @param {string} $publisherId Owner whose templates to rank
	 * @param {array} [$options]
	 *   @param {string} [$options.metric='openRate'] 'openRate' or 'clickRate'
	 *   @param {string} [$options.channel='email'] 'email' or 'sms'
	 *   @param {int}    [$options.minSends=5] Minimum sends to include
	 *   @param {int}    [$options.limit=20] Max results
	 * @return {array} [{trackerId, sentCount, openCount, clickCount, openRate, clickRate}]
	 */
	static function rankByPerformance($publisherId, $options = array())
	{
		$metric = Q::ifset($options, 'metric', 'openRate');
		$channel = Q::ifset($options, 'channel', 'email');
		$minSends = (int) Q::ifset($options, 'minSends', 5);
		$limit = (int) Q::ifset($options, 'limit', 20);

		$orderCol = ($metric === 'clickRate')
			? '(clickCount / sentCount)' : '(openCount / sentCount)';

		$db = Db::connect('Communications');
		$prefix = $db->prefix();

		$rows = $db->rawQuery(
			"SELECT trackerId, sentCount, openCount, clickCount,
			        bounceCount, unsubCount
			 FROM {$prefix}communications_send
			 WHERE publisherId = " . $db->quote($publisherId) . "
			 AND channel = " . $db->quote($channel) . "
			 AND sentCount >= " . $minSends . "
			 ORDER BY {$orderCol} DESC
			 LIMIT " . $limit
		)->fetchAll(PDO::FETCH_ASSOC);

		$results = array();
		foreach ($rows as $row) {
			$sentCount = (int) $row['sentCount'];
			$openCount = (int) $row['openCount'];
			$clickCount = (int) $row['clickCount'];
			$results[] = array(
				'trackerId' => $row['trackerId'],
				'sentCount' => $sentCount,
				'openCount' => $openCount,
				'clickCount' => $clickCount,
				'bounceCount' => (int) $row['bounceCount'],
				'unsubCount' => (int) $row['unsubCount'],
				'openRate' => $sentCount > 0 ? round($openCount / $sentCount, 4) : 0,
				'clickRate' => $sentCount > 0 ? round($clickCount / $sentCount, 4) : 0
			);
		}

		return $results;
	}

	/**
	 * Get the best-performing template for a given publisher and channel.
	 *
	 * @method bestPerforming
	 * @static
	 * @param {string} $publisherId
	 * @param {string} [$metric='clickRate'] 'openRate' or 'clickRate'
	 * @param {string} [$channel='email']
	 * @param {int}    [$minSends=10]
	 * @return {array|null} The top-performing tracker row, or null
	 */
	static function bestPerforming($publisherId, $metric = 'clickRate', $channel = 'email', $minSends = 10)
	{
		$ranked = self::rankByPerformance($publisherId, array(
			'metric' => $metric,
			'channel' => $channel,
			'minSends' => $minSends,
			'limit' => 1
		));
		return $ranked ? $ranked[0] : null;
	}

	/**
	 * Simple {{variable}} merge-field interpolation.
	 *
	 * @method interpolate
	 * @static
	 * @param {string} $template
	 * @param {array}  $fields
	 * @return {string}
	 */
	static function interpolate($template, $fields)
	{
		return preg_replace_callback('/\{\{(\w+)\}\}/', function($m) use ($fields) {
			return array_key_exists($m[1], $fields)
				? htmlspecialchars($fields[$m[1]], ENT_QUOTES, 'UTF-8')
				: $m[0];
		}, $template);
	}
}
