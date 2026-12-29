<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<style>
  body { margin: 0; padding: 0; background: #f5f5f5; font-family: -apple-system, sans-serif; color: #222; }
  .wrapper { max-width: 600px; margin: 0 auto; background: #fff; }
  .header { padding: 24px 32px; border-bottom: 2px solid #2563eb; }
  .item { padding: 24px 32px; border-bottom: 1px solid #eee; font-size: 15px; line-height: 1.6; }
  .item:last-child { border-bottom: none; }
  .item h2 { margin: 0 0 8px; font-size: 17px; }
  .footer { padding: 24px 32px; font-size: 12px; color: #888; }
</style>
</head>
<body>
<div class="wrapper">
  <div class="header">
    <strong>Your Digest</strong>
  </div>
  <?php foreach ($items as $item): ?>
  <div class="item">
    <?php if (!empty($item['subject'])): ?>
    <h2><?php echo htmlspecialchars($item['subject']) ?></h2>
    <?php endif; ?>
    <?php echo $item['body'] ?>
  </div>
  <?php endforeach; ?>
  <div class="footer">
    <p>This is your digest. <a href="#">Manage preferences</a></p>
  </div>
</div>
</body>
</html>
