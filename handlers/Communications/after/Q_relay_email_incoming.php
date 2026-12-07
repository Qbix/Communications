<?php
/**
 * Communications/after/Q_relay_email_incoming
 *
 * Handles inbound email delivered directly by Q_WebServer_Smtp
 * (the SafeServer's native SMTP server). Delegates to the existing
 * Safespace_email_received handler, which does the actual threading
 * and routing.
 *
 * This handler exists so that Communications works without the
 * Safespace plugin installed. The SafeServer fires
 * Q::event('Q/relay/email/incoming') on receipt; this handler
 * normalizes the params and calls the same routing logic.
 *
 * If the Safespace plugin IS installed, it will also fire
 * Safespace/email/received for the same message. The routing
 * handler is idempotent on messageId, so double-firing is safe
 * (the second post attempt will be a no-op if the message was
 * already posted to the stream).
 */
function Communications_after_Q_relay_email_incoming($params, &$result)
{
    // The params from Q_WebServer_Smtp are already in the right shape.
    // The only difference from the Safespace relay is that attachments
    // may carry raw 'data' bytes. Strip them to avoid memory spikes,
    // same as the old Safespace handler did.
    $attachments = array();
    foreach ((array) Q::ifset($params, 'attachments', array()) as $att) {
        $attachments[] = array(
            'filename'    => Q::ifset($att, 'filename', ''),
            'contentType' => Q::ifset($att, 'contentType', 'application/octet-stream'),
            'size'        => Q::ifset($att, 'size', 0),
        );
    }

    $cleaned = array(
        'from'        => Q::ifset($params, 'from', ''),
        'to'          => (array) Q::ifset($params, 'to', array()),
        'subject'     => Q::ifset($params, 'subject', ''),
        'text'        => Q::ifset($params, 'text', ''),
        'html'        => Q::ifset($params, 'html', ''),
        'headers'     => (array) Q::ifset($params, 'headers', array()),
        'attachments' => $attachments,
        'messageId'   => Q::ifset($params, 'messageId', ''),
        'inReplyTo'   => Q::ifset($params, 'inReplyTo', ''),
        'references'  => (array) Q::ifset($params, 'references', array()),
        'raw'         => Q::ifset($params, 'raw', ''),
        'domain'      => Q::ifset($params, 'domain', ''),
        'timestamp'   => Q::ifset($params, 'timestamp', time()),
        'remoteAddr'  => Q::ifset($params, 'remoteAddr', ''),
    );

    // Call the existing routing logic directly
    Communications_after_Safespace_email_received($cleaned, $result);
}
