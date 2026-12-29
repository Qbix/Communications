<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
  body { margin: 0; padding: 0; background: #f5f5f5; font-family: -apple-system, sans-serif; color: #222; }
  .wrapper { max-width: 600px; margin: 0 auto; background: #fff; }
  .header { padding: 32px 32px 24px; border-bottom: 1px solid #eee; }
  .body { padding: 32px; font-size: 15px; line-height: 1.6; }
  .footer { padding: 24px 32px; border-top: 1px solid #eee; font-size: 12px; color: #888; }
  a { color: #2563eb; }
  .btn { display: inline-block; padding: 10px 22px; background: #2563eb; color: #fff !important;
         text-decoration: none; border-radius: 6px; font-weight: 600; }
</style>
</head>
<body>
<div class="wrapper">
  <div class="header">
    <?php if (!empty($logoUrl)): ?>
    <img src="<?php echo htmlspecialchars($logoUrl) ?>" alt="" height="40">
    <?php endif; ?>
  </div>
  <div class="body">
    <?php echo $body /* rendered HTML from template content */ ?>
    <?php if (!empty($messageId) && Q_Config::get('Communications', 'tracking', 'pixel', true)): ?>
    <img src="<?php echo htmlspecialchars(Communications::url('track/open', array('messageId' => $messageId))) ?>"
         width="1" height="1" alt="" style="display:block;width:1px;height:1px;">
    <?php endif; ?>
  </div>
  <div class="footer">
    <p>You're receiving this because you subscribed.</p>
    <?php if (!empty($unsubscribeUrl)): ?>
    <p><a href="<?php echo htmlspecialchars($unsubscribeUrl) ?>">Unsubscribe</a></p>
    <?php endif; ?>
  </div>
</div>
</body>
</html>
