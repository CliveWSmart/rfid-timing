<?php /* Events: details, gun time, timing points. Data comes from api.php via events.js. */ ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Events - RFID Timing</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<?php require __DIR__ . '/nav.php'; ?>
<header>
  <h1>RFID Timing</h1>
  <?php nav('events.php'); ?>
</header>
<main>
  <div class="toolbar">
    <label for="event-select">Event</label>
    <select id="event-select"></select>
    <button id="new-event" type="button">New event</button>
  </div>
  <div id="flash" class="flash" hidden></div>
  <div id="editor"><p class="muted">Loading…</p></div>
</main>
<script src="common.js"></script>
<script src="events.js"></script>
</body>
</html>
