<?php /* Participants: CSV import, list, and tag overrides. Data comes from api.php via participants.js. */ ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Participants - RFID Timing</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<?php require __DIR__ . '/nav.php'; ?>
<header>
  <h1>RFID Timing</h1>
  <?php nav('participants.php'); ?>
</header>
<main>
  <div class="toolbar">
    <label for="event-select">Event</label>
    <select id="event-select"></select>
  </div>
  <div id="flash" class="flash" hidden></div>
  <div id="content"><p class="muted">Loading…</p></div>
</main>
<script src="common.js"></script>
<script src="participants.js"></script>
</body>
</html>
