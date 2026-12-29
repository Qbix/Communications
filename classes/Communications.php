<?php
/**
 * @module Communications
 */

/**
 * Communications plugin — bulk sends, templates, open/click tracking,
 * delivery log, digest batching, drip sequences, unsubscribe handling,
 * A/B testing, and template performance ranking.
 *
 * Sits above Users::deliver() (transactional single-recipient) and below
 * Streams (room subscriptions). Relies on Metrics for attribution.
 *
 * @class Communications
 */
class Communications
{
	/**
	 * Fan-out a message to all members of a mailing list stream (Communications/list).
	 * Creates a Metrics_Tracker per send, attaches medium/channel traits, then
	 * calls Users::deliver() per recipient with a tracked pixel URL embedded.
	 *
	 * If an A/B test ID is provided in options, each recipient is deterministically
	 * assigned to a variant and receives that variant's template instead.
	 *
	 * @method broadcast
	 * @static
	 * @param {string} $publisherId Publisher of the Communications/list stream
	 * @param {string} $streamName  Name of the Communications/list stream
	 * @param {string} $templateId  Name of the Communications/template stream to render
	 * @param {array}  $fields      Extra merge fields for the template
	 * @param {array}  [$options]
	 *   @param {string} [$options.channel='email'] 'email' or 'mobile'
	 *   @param {bool}   [$options.digest=false] Queue in digest instead of sending now
	 *   @param {string} [$options.abtestId] A/B test ID — overrides templateId per recipient
	 *   @param {bool}   [$options.usePending=false] Also send to addresses not yet verified,
	 *     such as those of people added as contacts who have never signed up
	 * @return {array} ['sent'=>int, 'queued'=>int, 'skipped'=>int]
	 */
	static function broadcast(
		$publisherId, $streamName, $templateId, $fields = array(), $options = array()
	) {
		$channel  = Q::ifset($options, 'channel', 'email');
		$useDigest = Q::ifset($options, 'digest', false);
		$abtestId = Q::ifset($options, 'abtestId', null);

		// Load the list stream
		$list = Streams::fetchOne($publisherId, $publisherId, $streamName, true);
		if (!$list || $list->type !== 'Communications/list') {
			throw new Q_Exception_BadValue(array(
				'internal' => 'streamName',
				'problem'  => 'must be a Communications/list stream'
			));
		}

		// Load the default template (used when no A/B test, or as fallback)
		$tpl = Streams::fetchOne($publisherId, $publisherId, $templateId);
		if (!$tpl || $tpl->type !== 'Communications/template') {
			throw new Q_Exception_BadValue(array(
				'internal' => 'templateId',
				'problem'  => 'must be a Communications/template stream'
			));
		}

		// Fetch subscribers (Streams participants with level >= 10)
		$participants = Streams_Participant::select()
			->where(array(
				'publisherId' => $publisherId,
				'streamName'  => $streamName,
				'state'       => 'participating'
			))
			->fetchDbRows();

		if (empty($participants)) {
			return array('sent' => 0, 'queued' => 0, 'skipped' => 0);
		}

		// Create a Metrics tracker for this broadcast
		$slug = Q_Utils::normalize($tpl->title) . '-' . time();
		$tracker = new Metrics_Tracker();
		$tracker->id          = $publisherId . '/' . $slug;
		$tracker->publisherId = $publisherId;
		$tracker->sentCount   = count($participants);
		$tracker->save(true); // upsert

		// Attach channel trait
		$trait = new Metrics_Trait();
		$trait->id      = 'medium_' . $channel;
		$trait->name    = 'medium';
		$trait->content = $channel;
		$trait->save(true);

		$tt = new Metrics_TrackerTrait();
		$tt->trackerId = $tracker->id;
		$tt->traitId   = $trait->id;
		$tt->save(true);

		$sent = $queued = $skipped = 0;

		foreach ($participants as $participant) {
			$userId = $participant->userId;

			// Check unsubscribe opt-out via Users_Contact label
			if (self::isUnsubscribed($userId, $channel)) {
				$skipped++;
				continue;
			}

			// ── A/B test variant selection ─────────────────────────
			$effectiveTemplate = $tpl;
			$variantIndex = null;
			if ($abtestId) {
				try {
					$assignment = Communications_ABTest::assign($abtestId, $userId);
					$variantIndex = $assignment['variantIndex'];
					$variantTpl = Streams::fetchOne(
						$publisherId, $publisherId, $assignment['templateId']
					);
					if ($variantTpl) {
						$effectiveTemplate = $variantTpl;
					}
				} catch (Exception $e) {
					Q::log("A/B test assignment failed: " . $e->getMessage(), 'warn');
					// Fall back to default template
				}
			}

			if ($useDigest) {
				Communications_Digest::enqueue($userId, $effectiveTemplate->name, $fields, $tracker->id);
				$queued++;
				continue;
			}

			// Build tracked pixel + click URLs
			$messageId  = self::generateMessageId($tracker->id, $userId);
			$mergeFields = array_merge($fields, array(
				'messageId'   => $messageId,
				'trackerId'   => $tracker->id,
				'unsubscribeUrl' => self::unsubscribeUrl($userId, $channel)
			));

			// Store A/B test info in the message ID metadata for event attribution
			if ($abtestId && $variantIndex !== null) {
				$mergeFields['_abtestId'] = $abtestId;
				$mergeFields['_variantIndex'] = $variantIndex;
			}

			$rendered = Communications_Template::render($effectiveTemplate, $mergeFields);
			if ($channel === 'email'
			and Q_Config::get('Communications', 'tracking', 'clicks', true)) {
				$rendered['body'] = self::trackLinks($rendered['body'], $messageId);
			}

			// Let CRM plugins gate delivery (e.g. engagement-based suppression)
			$sendParams = array(
				'userId'    => $userId,
				'channel'   => $channel,
				'trackerId' => $tracker->id,
				'templateId' => $effectiveTemplate->name,
			);
			// Params are passed by value, so a handler says no by setting $result to false
			if (false === Q::event('Communications/send', $sendParams, 'before')) {
				$skipped++;
				continue;
			}

			// Transactional dispatch via Users
			if (!self::dispatch($userId, $channel, $rendered, $options)) {
				$skipped++;
				continue;
			}

			// Log delivery as a stream message on the list stream
			$list->post($publisherId, array(
				'type'    => 'Communications/sent',
				'content' => Q::json_encode(array(
					'userId'    => $userId,
					'messageId' => $messageId,
					'channel'   => $channel,
					'abtestId'  => $abtestId,
					'variantIndex' => $variantIndex
				))
			), true);

			$sent++;
		}

		if ($sent) {
			self::_startSendSummary($tracker->id, $publisherId, $channel, $sent);
		}

		return array('sent' => $sent, 'queued' => $queued, 'skipped' => $skipped);
	}

	/**
	 * Address of one of this plugin's pages, for use inside a message.
	 * Goes through the routes, so the ids end up in the path.
	 *
	 * @method url
	 * @static
	 * @param {string} $action Such as 'track/open'
	 * @param {array} $fields The fields named in the route
	 * @return {string}
	 */
	static function url($action, $fields = array())
	{
		return Q_Uri::url(array_merge(array(
			'module' => 'Communications',
			'action' => $action
		), $fields));
	}

	/**
	 * Point the links of an HTML message at Communications/track/click,
	 * so that following one is recorded. Our own links are left as they are.
	 *
	 * @method trackLinks
	 * @static
	 * @param {string} $html
	 * @param {string} $messageId From generateMessageId()
	 * @return {string}
	 */
	static function trackLinks($html, $messageId)
	{
		return preg_replace_callback(
			'/(<a\b[^>]*?\shref=)(["\'])(https?:\/\/.*?)\2/is',
			function ($m) use ($messageId) {
				$url = html_entity_decode($m[3], ENT_QUOTES, 'UTF-8');
				if (strpos($url, Q_Request::baseUrl() . '/Communications/') === 0) {
					return $m[0];
				}
				$tracked = Communications::url('track/click', compact('messageId'))
					. '?' . http_build_query(array(
						'url' => $url,
						'sig' => Communications::signLink($messageId, $url)
					));
				return $m[1] . $m[2] . htmlspecialchars($tracked) . $m[2];
			},
			$html
		);
	}

	/**
	 * Signature that ties a tracked link to the message it was sent in.
	 *
	 * @method signLink
	 * @static
	 * @param {string} $messageId
	 * @param {string} $url
	 * @return {string}
	 */
	static function signLink($messageId, $url)
	{
		return substr(hash_hmac('sha256', $messageId . ' ' . $url,
			Q_Config::get('Q', 'internal', 'secret', '')), 0, 16);
	}

	/**
	 * Send one rendered message on the channel it was written for.
	 *
	 * @method dispatch
	 * @static
	 * @param {string} $userId
	 * @param {string} $channel 'email', or 'sms' / 'mobile'
	 * @param {array} $rendered What Communications_Template::render() returned
	 * @param {array} [$options]
	 *   @param {bool} [$options.usePending=false] Fall back to the unverified address
	 * @return {bool} False if the user has no address on this channel
	 */
	static function dispatch($userId, $channel, $rendered, $options = array())
	{
		$user = Users_User::fetch($userId, true);
		$usePending = Q::ifset($options, 'usePending', false);
		$fields = array('body' => $rendered['body']);
		if ($channel === 'email') {
			$address = $user->emailAddress
				?: ($usePending ? $user->emailAddressPending : null);
			if (!$address) {
				return false;
			}
			$email = new Users_Email(array('address' => $address));
			$email->sendMessage($rendered['subject'], 'Communications/email/broadcast.php', $fields, array('html' => true));
			return true;
		}
		$number = $user->mobileNumber
			?: ($usePending ? $user->mobileNumberPending : null);
		if (!$number) {
			return false;
		}
		$mobile = new Users_Mobile(array('number' => $number));
		$mobile->sendMessage('Communications/mobile/broadcast.php', $fields);
		return true;
	}

	/**
	 * Record an open event for a tracked message.
	 *
	 * @method recordOpen
	 * @static
	 * @param {string} $messageId Opaque message ID from generateMessageId()
	 * @param {string|null} $abtestId A/B test ID if this message was part of a test
	 * @param {int|null} $variantIndex Variant index within the test
	 */
	static function recordOpen($messageId, $abtestId = null, $variantIndex = null)
	{
		list($trackerId, $userId) = self::parseMessageId($messageId);
		if (!$trackerId) {
			return;
		}
		// Register hit so Metrics knows about it
		Metrics_Hit::register('Communications/open', $trackerId);

		// Post stream message for the delivery log
		self::postDeliveryEvent($trackerId, $userId, 'open');

		// Update A/B test variant stats
		if ($abtestId && $variantIndex !== null) {
			try {
				Communications_ABTest::recordEvent($abtestId, $variantIndex, 'open');
			} catch (Exception $e) {
				Q::log("A/B test open recording failed: " . $e->getMessage(), 'warn');
			}
		}

		// Update denormalized summary
		self::_updateSendSummary($trackerId, 'openCount');

		// Notify CRM and other plugins
		Q::event('Communications/delivery', array(
			'trackerId' => $trackerId,
			'userId'    => $userId,
			'eventType' => 'open',
			'data'      => array(),
			'abtestId'  => $abtestId,
		), 'after');
	}

	/**
	 * Record a click event for a tracked link.
	 *
	 * @method recordClick
	 * @static
	 * @param {string} $messageId
	 * @param {string} $url Destination URL
	 * @param {string|null} $abtestId
	 * @param {int|null} $variantIndex
	 */
	static function recordClick($messageId, $url, $abtestId = null, $variantIndex = null)
	{
		list($trackerId, $userId) = self::parseMessageId($messageId);
		if (!$trackerId) {
			return;
		}
		// Register via registerUrl so Metrics creates/reuses a proper Action row
		// keyed on the destination URL path — lets Metrics aggregate which links
		// got clicked across multiple campaigns.
		Metrics_Hit::registerUrl($url, $trackerId);
		self::postDeliveryEvent($trackerId, $userId, 'click', array('url' => $url));

		// Update A/B test variant stats
		if ($abtestId && $variantIndex !== null) {
			try {
				Communications_ABTest::recordEvent($abtestId, $variantIndex, 'click');
			} catch (Exception $e) {
				Q::log("A/B test click recording failed: " . $e->getMessage(), 'warn');
			}
		}

		// Update denormalized summary
		self::_updateSendSummary($trackerId, 'clickCount');

		// Notify CRM and other plugins
		Q::event('Communications/delivery', array(
			'trackerId' => $trackerId,
			'userId'    => $userId,
			'eventType' => 'click',
			'data'      => array('url' => $url),
			'abtestId'  => $abtestId,
		), 'after');
	}

	/**
	 * Record a bounce or status event posted from the Users plugin's webhook handlers.
	 *
	 * @method recordDeliveryEvent
	 * @static
	 * @param {string} $messageId
	 * @param {string} $eventType  'bounce', 'delivered', 'complaint', 'failed'
	 * @param {array}  $data
	 */
	static function recordDeliveryEvent($messageId, $eventType, $data = array())
	{
		list($trackerId, $userId) = self::parseMessageId($messageId);
		if (!$trackerId) {
			return;
		}
		self::postDeliveryEvent($trackerId, $userId, $eventType, $data);

		// Notify CRM and other plugins
		Q::event('Communications/delivery', array(
			'trackerId' => $trackerId,
			'userId'    => $userId,
			'eventType' => $eventType,
			'data'      => $data,
		), 'after');

		// Auto-unsubscribe on hard bounce or spam complaint
		if (in_array($eventType, array('bounce', 'complaint'))) {
			// Determine which channel this came from based on data
			$channel = !empty($data['to']) && strpos($data['to'], '@') === false
				? 'mobile'
				: 'email';
			self::unsubscribe($userId, $channel, 'auto:' . $eventType);

			// Update denormalized summary
			if ($eventType === 'bounce') {
				self::_updateSendSummary($trackerId, 'bounceCount');
			}
		}
	}

	/**
	 * Check whether a user has unsubscribed from a channel.
	 *
	 * @method isUnsubscribed
	 * @static
	 * @param {string} $userId
	 * @param {string} $channel 'email' or 'mobile'
	 * @return {bool}
	 */
	static function isUnsubscribed($userId, $channel)
	{
		$label = 'Communications/unsubscribed/' . $channel;
		$contact = new Users_Contact();
		$contact->userId  = 'Communications';
		$contact->contactUserId = $userId;
		$contact->label   = $label;
		return (bool) $contact->retrieve();
	}

	/**
	 * Unsubscribe a user from a channel.
	 *
	 * @method unsubscribe
	 * @static
	 * @param {string} $userId
	 * @param {string} $channel 'email' or 'mobile'
	 * @param {string} [$reason] Reason for logging
	 */
	static function unsubscribe($userId, $channel, $reason = 'user')
	{
		$label = 'Communications/unsubscribed/' . $channel;
		$contact = new Users_Contact();
		$contact->userId    = 'Communications';
		$contact->contactUserId = $userId;
		$contact->label     = $label;
		$contact->nickname  = $reason;
		$contact->save(true);

		// Update denormalized summary (find any recent tracker for this user)
		// This is best-effort; the authority is the Users_Contact row
		self::_logUnsubscribe($userId, $channel, $reason);
	}

	/**
	 * Re-subscribe a user to a channel (removes unsubscribe contact).
	 *
	 * @method resubscribe
	 * @static
	 * @param {string} $userId
	 * @param {string} $channel
	 */
	static function resubscribe($userId, $channel)
	{
		$label = 'Communications/unsubscribed/' . $channel;
		$contact = new Users_Contact();
		$contact->userId    = 'Communications';
		$contact->contactUserId = $userId;
		$contact->label     = $label;
		$contact->remove();
	}

	/**
	 * Generate a signed, opaque message ID embedding tracker and user info.
	 *
	 * @method generateMessageId
	 * @static
	 * @param {string} $trackerId
	 * @param {string} $userId
	 * @return {string}
	 */
	static function generateMessageId($trackerId, $userId)
	{
		$payload = base64_encode(Q::json_encode(array(
			't' => $trackerId,
			'u' => $userId,
			'ts' => time()
		)));
		$sig  = substr(hash_hmac('sha256', $payload, Q_Config::get('Q', 'internal', 'secret', '')), 0, 16);
		return $payload . '.' . $sig;
	}

	/**
	 * Parse a message ID generated by generateMessageId().
	 *
	 * @method parseMessageId
	 * @static
	 * @param {string} $messageId
	 * @return {array} [$trackerId, $userId] or [null, null] on invalid
	 */
	static function parseMessageId($messageId)
	{
		$parts = explode('.', $messageId, 2);
		if (count($parts) !== 2) {
			return array(null, null);
		}
		list($payload, $sig) = $parts;
		$expected = substr(hash_hmac('sha256', $payload, Q_Config::get('Q', 'internal', 'secret', '')), 0, 16);
		if (!hash_equals($expected, $sig)) {
			return array(null, null);
		}
		$data = Q::json_decode(base64_decode($payload), true);
		return array($data['t'], $data['u']);
	}

	/**
	 * Build a one-click unsubscribe URL for a user/channel.
	 *
	 * @method unsubscribeUrl
	 * @static
	 * @param {string} $userId
	 * @param {string} $channel
	 * @return {string}
	 */
	static function unsubscribeUrl($userId, $channel)
	{
		$expiry  = time() + Q_Config::get('Communications', 'unsubscribe', 'tokenExpiry', 2592000);
		$payload = base64_encode(Q::json_encode(array(
			'u' => $userId,
			'c' => $channel,
			'exp' => $expiry
		)));
		$sig   = substr(hash_hmac('sha256', $payload, Q_Config::get('Q', 'internal', 'secret', '')), 0, 16);
		$token = $payload . '.' . $sig;
		return self::url('unsubscribe', array('token' => $token));
	}

	/**
	 * Post a delivery event to the Communications/list stream for the tracker.
	 *
	 * @method postDeliveryEvent
	 * @static
	 * @param {string} $trackerId
	 * @param {string} $userId
	 * @param {string} $eventType
	 * @param {array}  [$data]
	 */
	static function postDeliveryEvent($trackerId, $userId, $eventType, $data = array())
	{
		// Derive stream from trackerId: "publisherId/slug"
		$slash = strpos($trackerId, '/');
		if ($slash === false) {
			return;
		}
		$publisherId = substr($trackerId, 0, $slash);

		// Post to a per-campaign delivery log stream
		$streamName = 'Communications/log/' . $trackerId;
		try {
			$stream = Streams::fetchOne($publisherId, $publisherId, $streamName);
			if (!$stream) {
				$stream = Streams::create($publisherId, $publisherId, 'Communications/log', array(
					'name' => $streamName
				));
			}
			$stream->post($publisherId, array(
				'type'    => 'Communications/' . $eventType,
				'content' => Q::json_encode(array_merge($data, array(
					'userId'    => $userId,
					'trackerId' => $trackerId,
					'time'      => time()
				)))
			), true);
		} catch (Exception $e) {
			Q::log($e, 'Communications');
		}
	}

	// ── Inbound email routing ───────────────────────────────────

	/**
	 * Route an inbound email to the correct stream thread.
	 *
	 * Extracts In-Reply-To / References headers, looks up the original
	 * outgoing message in Streams_Message, posts the reply to that stream,
	 * and fires Q::event('Communications/email/routed') so app plugins
	 * (Safespace CRM, Groups, etc.) can react.
	 *
	 * Called by Communications/after/Q_relay_email_incoming (the handler
	 * for SafeServer's native SMTP).
	 *
	 * @method routeInboundEmail
	 * @static
	 * @param {array} $params  Normalized email params (from, to, subject, text, html, headers, messageId, etc.)
	 * @return {array} {ok, from, streamName, publisherId, threadId}
	 */
	static function routeInboundEmail($params)
	{
		$from      = trim($params['from'] ?? '');
		$to        = $params['to'] ?? '';
		if (is_array($to)) $to = reset($to);
		$to        = trim($to);
		$subject   = $params['subject'] ?? '';
		$text      = $params['text'] ?? '';
		$html      = $params['html'] ?? '';
		$headers   = $params['headers'] ?? array();
		$messageId = $params['messageId'] ?? '';

		if (!$from) return array('ok' => false, 'reason' => 'no sender');

		// Ignored senders
		$ignorePatterns = Q_Config::get('Q', 'Communications', 'email', 'reply', 'ignore', array());
		foreach ($ignorePatterns as $pattern) {
			if (fnmatch($pattern, $from)) {
				return array('ok' => false, 'reason' => 'ignored');
			}
		}

		// Extract threading headers
		$inReplyTo = self::_parseMessageIdHeader($headers['in-reply-to'] ?? '');
		$references = self::_parseReferencesHeader($headers['references'] ?? '');
		$threadId = $inReplyTo ?: (count($references) ? end($references) : '');

		// Identify sender
		$senderUser = null;
		try {
			$senderUser = Users::userFromContactInfo('email', $from);
		} catch (Exception $e) {}

		// Look up original stream via threadId
		$streamName  = null;
		$publisherId = null;

		if ($threadId) {
			try {
				$escaped = str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $threadId);
				$rows = Streams_Message::select('*')
					->where(array('type' => 'Communications/email/sent'))
					->andWhere("instructions LIKE '%\"messageId\":\"%{$escaped}%\"%'")
					->limit(1)
					->fetchDbRows();
				if ($rows) {
					$streamName  = $rows[0]->streamName;
					$publisherId = $rows[0]->publisherId;
				}
			} catch (Exception $e) {}
		}

		// Fall back: sender's inbox stream
		if (!$streamName && $senderUser) {
			$fallback = Q_Config::get('Q', 'Communications', 'email', 'reply', 'fallbackStream', 'Communications/inbox');
			$publisherId = $senderUser->id;
			$streamName  = $fallback . '/' . $senderUser->id;
			$_unused = null;
			Streams_Stream::fetchOrCreate($publisherId, $publisherId, $streamName, array(
				'type'  => 'Streams/chat',
				'title' => 'Inbox'
			), $_unused, array('skipAccess' => true));
		}

		// Post reply message
		$posted = null;
		if ($streamName && $publisherId) {
			$msgType = Q_Config::get('Q', 'Communications', 'email', 'reply', 'streamType', 'Streams/text');
			$content = $text ?: strip_tags($html);
			try {
				$posted = Streams_Message::post($publisherId, $publisherId, $streamName, array(
					'type'         => $msgType,
					'content'      => $content,
					'instructions' => Q::json_encode(array(
						'source'      => 'email',
						'from'        => $from,
						'to'          => $to,
						'subject'     => $subject,
						'messageId'   => $messageId,
						'inReplyTo'   => $inReplyTo,
						'references'  => $references,
						'html'        => $html ?: null,
						'attachments' => !empty($params['attachments']) ? count($params['attachments']) : 0,
					)),
				), true);
			} catch (Exception $e) {
				Q::log('Communications::routeInboundEmail: post failed: ' . $e->getMessage(), 'warning');
			}
		}

		// Notify app plugins
		Q::event('Communications/email/routed', array(
			'from'        => $from,
			'to'          => $to,
			'subject'     => $subject,
			'text'        => $text,
			'html'        => $html,
			'messageId'   => $messageId,
			'inReplyTo'   => $inReplyTo,
			'threadId'    => $threadId,
			'senderUser'  => $senderUser,
			'streamName'  => $streamName,
			'publisherId' => $publisherId,
			'posted'      => $posted,
		), 'after');

		return array(
			'ok'          => true,
			'from'        => $from,
			'streamName'  => $streamName,
			'publisherId' => $publisherId,
			'threadId'    => $threadId,
		);
	}

	// ── Private helpers ──────────────────────────────────────────

	private static function _parseMessageIdHeader($header)
	{
		if (preg_match('/<([^>]+)>/', $header, $m)) {
			return trim($m[1]);
		}
		return trim(trim($header), '<>');
	}

	private static function _parseReferencesHeader($header)
	{
		if (!$header) return array();
		preg_match_all('/<([^>]+)>/', $header, $m);
		return $m[1] ?? array();
	}

	/**
	 * Add the row of the denormalized summary that opens and clicks are counted on.
	 */
	private static function _startSendSummary($trackerId, $publisherId, $channel, $sentCount)
	{
		try {
			$db = Db::connect('Communications');
			$prefix = $db->prefix;
			$db->rawQuery(
				"INSERT INTO {$prefix}send
				 (trackerId, publisherId, channel, sentCount)
				 VALUES (
				   " . $db->quote($trackerId) . ",
				   " . $db->quote($publisherId) . ",
				   " . $db->quote($channel === 'email' ? 'email' : 'sms') . ",
				   " . intval($sentCount) . "
				 )"
			)->execute();
		} catch (Exception $e) {
			// Summary table is best-effort
			Q::log($e, 'Communications');
		}
	}

	/**
	 * Increment a counter on the denormalized communications_send summary.
	 */
	private static function _updateSendSummary($trackerId, $column)
	{
		try {
			$db = Db::connect('Communications');
			$prefix = $db->prefix;
			$db->rawQuery(
				"UPDATE {$prefix}send
				 SET {$column} = {$column} + 1,
				     updatedTime = CURRENT_TIMESTAMP
				 WHERE trackerId = " . $db->quote($trackerId)
			)->execute();
		} catch (Exception $e) {
			// Summary table is best-effort
		}
	}

	/**
	 * Log an unsubscribe to the audit trail table.
	 */
	private static function _logUnsubscribe($userId, $channel, $reason)
	{
		try {
			$db = Db::connect('Communications');
			$prefix = $db->prefix;
			$db->rawQuery(
				"REPLACE INTO {$prefix}unsubscribe
				 (userId, channel, reason, insertedTime)
				 VALUES (
				   " . $db->quote($userId) . ",
				   " . $db->quote($channel) . ",
				   " . $db->quote($reason) . ",
				   CURRENT_TIMESTAMP
				 )"
			)->execute();
		} catch (Exception $e) {
			// Audit log is best-effort
		}
	}
}
