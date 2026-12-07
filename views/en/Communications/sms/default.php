<?php
/**
 * Default SMS template view.
 * Returns plain text (no HTML — SMS bodies must be plain).
 * $body is the interpolated template content.
 * $unsubscribeUrl is included as a short link at the end.
 */
echo strip_tags($body);
if (!empty($unsubscribeUrl)) {
    echo "\n\nUnsubscribe: " . $unsubscribeUrl;
}
