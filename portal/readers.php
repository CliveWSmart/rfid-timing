<?php /* Readers: names, addresses and enabled flags. Data comes from api.php via readers.js. */ ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Readers - RFID Timing</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<?php require __DIR__ . '/nav.php'; ?>
<header>
  <h1>RFID Timing</h1>
  <?php nav('readers.php'); ?>
</header>
<main>
  <div id="flash" class="flash" hidden></div>
  <div id="content"><p class="muted">Loading…</p></div>
</main>
<script src="common.js"></script>
<script src="readers.js"></script>
</body>
</html>
