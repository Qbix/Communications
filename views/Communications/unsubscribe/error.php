<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Unsubscribe Error</title>
<style>body{font-family:-apple-system,sans-serif;max-width:480px;margin:80px auto;text-align:center;color:#222}</style>
</head>
<body>
<h1>Unsubscribe link problem</h1>
<p><?php echo htmlspecialchars($error) ?></p>
<p>Please <a href="<?php echo Q_Request::baseUrl() ?>">visit our site</a> to manage your preferences.</p>
</body>
</html>
