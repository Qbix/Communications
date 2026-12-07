<?php
/**
 * Communications/after/Safespace_email_received
 *
 * Handles inbound email delivered by Safespace/smtp/post.php.
 * When someone replies to an email the app sent them, this handler:
 *
 *   1. Extracts the In-Reply-To / References message-id from the raw headers
 *      and looks up the original outgoing message in Streams_Message (or a
 *      custom table if Communications_Outbound is configured).
 *   2. Identifies which stream the original message belonged to.
 *   3. Posts the reply as a new Streams_Message of type "Communications/email/reply"
 *      on that stream, so the thread stays together.
 *   4. If no stream match is found but the sender's email matches a known user,
 *      falls back to posting to the user's "Communications/inbox" stream.
 *   5. Fires Q::event('Communications/email/routed', ..., 'after') so the app
 *      can run its own logic (send a notification, trigger a workflow, etc.).
 *
 * Parameters passed by Safespace/smtp/post.php (via Q::event):
 *   from        string   Sender address (RFC 5321 MAIL FROM)
 *   to          string   Recipient address (RCPT TO) — may be an inbound catch-all
 *   subject     string   Subject header
 *   text        string   Plain-text body (decoded)
 *   html        string   HTML body (decoded), may be empty
 *   headers     array    All MIME headers, keyed by lowercase name
 *   attachments array    [{filename, contentType, content (base64)}]
 *   messageId   string   Message-ID of the incoming email
 *   raw         string   Full RFC 5322 message (for debugging)
 *   domain      string   Domain the inbound MX received on
 *
 * Configuration (all optional):
 *   Q/Communications/email/reply/streamType   (default "Streams/text")
 *     — type to use when creating a reply message on the matched stream
 *   Q/Communications/email/reply/fallbackStream  (default "Communications/inbox")
 *     — stream name to use when no thread match is found but the user is known
 *   Q/Communications/email/reply/ignore
 *     — array of from-address patterns (glob) to silently drop (e.g. no-reply@*)
 */

function Communications_after_Safespace_email_received($params, &$result)
{
    $from      = trim($params['from'] ?? '');
    $to        = trim($params['to'] ?? '');
    $subject   = $params['subject'] ?? '';
    $text      = $params['text'] ?? '';
    $html      = $params['html'] ?? '';
    $headers   = $params['headers'] ?? array();
    $messageId = $params['messageId'] ?? '';

    if (!$from) return;

    // ── Ignored senders ───────────────────────────────────────────────────────

    $ignorePatterns = Q_Config::get('Q', 'Communications', 'email', 'reply', 'ignore', array());
    foreach ($ignorePatterns as $pattern) {
        if (fnmatch($pattern, $from)) {
            return;
        }
    }

    // ── Extract threading headers ─────────────────────────────────────────────

    $inReplyTo = Communications_after_Safespace_email_received_parseMessageId(
        $headers['in-reply-to'] ?? ''
    );
    $references = Communications_after_Safespace_email_received_parseReferences(
        $headers['references'] ?? ''
    );
    // Prefer In-Reply-To; fall back to the last References entry
    $threadId = $inReplyTo ?: (count($references) ? end($references) : '');

    // ── Identify sender as a Users_User ───────────────────────────────────────

    $senderUser = null;
    try {
        $rows = Users_User::select('*')
            ->where(array('emailAddress' => $from))
            ->limit(1)
            ->fetchDbRows();
        $senderUser = $rows ? $rows[0] : null;
    } catch (Exception $e) {
        // user not found — fine, we may still route by thread
    }

    // ── Look up original stream via threadId ──────────────────────────────────

    $streamName   = null;
    $publisherId  = null;

    if ($threadId) {
        // Communications stores outgoing messages in Streams with the outgoing
        // Message-ID recorded in the 'instructions' JSON of the stream message.
        // Query for it:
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
        } catch (Exception $e) {
            // table may not exist yet — fall through
        }
    }

    // ── Fall back: sender's inbox stream ─────────────────────────────────────

    if (!$streamName && $senderUser) {
        $fallbackType = Q_Config::get('Q', 'Communications', 'email', 'reply', 'fallbackStream', 'Communications/inbox');
        $publisherId  = $senderUser->id;
        $streamName   = $fallbackType . '/' . $senderUser->id;
    }

    // ── Post reply message to the stream ─────────────────────────────────────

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
            ));
        } catch (Exception $e) {
            Q::log('Communications/after/Safespace_email_received: post failed: ' . $e->getMessage(), 'warning');
        }
    }

    // ── Notify app code ───────────────────────────────────────────────────────

    Q::event('Communications/email/routed', array(
        'from'        => $from,
        'to'          => $to,
        'subject'     => $subject,
        'messageId'   => $messageId,
        'inReplyTo'   => $inReplyTo,
        'threadId'    => $threadId,
        'senderUser'  => $senderUser,
        'streamName'  => $streamName,
        'publisherId' => $publisherId,
        'posted'      => $posted,
    ), 'after');

    $result = array(
        'ok'          => true,
        'from'        => $from,
        'streamName'  => $streamName,
        'publisherId' => $publisherId,
        'threadId'    => $threadId,
    );
}

// ── Helpers ───────────────────────────────────────────────────────────────────

/**
 * Extract the first message-id angle-bracket value from an In-Reply-To header.
 * Returns the bare id without < > or empty string.
 */
function Communications_after_Safespace_email_received_parseMessageId($header)
{
    if (preg_match('/<([^>]+)>/', $header, $m)) {
        return trim($m[1]);
    }
    return trim(trim($header), '<>');
}

/**
 * Extract all message-id values from a References header.
 * Returns an array of bare ids (no angle brackets).
 */
function Communications_after_Safespace_email_received_parseReferences($header)
{
    if (!$header) return array();
    preg_match_all('/<([^>]+)>/', $header, $m);
    return $m[1] ?? array();
}
