<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Unsubscribed</title>
<style>body{font-family:-apple-system,sans-serif;max-width:480px;margin:80px auto;text-align:center;color:#222}</style>
</head>
<body>
<h1>You've been unsubscribed</h1>
<p>You will no longer receive <?php echo htmlspecialchars($channel) ?> messages from us.</p>
<p>Changed your mind? <a href="<?php echo Q_Request::baseUrl() ?>">Visit our site</a> to re-subscribe.</p>
</body>
</html>
