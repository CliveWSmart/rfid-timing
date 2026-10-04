<?php /* Results: finish times per participant. Data comes from api.php via results.js. */ ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Results - RFID Timing</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<?php require __DIR__ . '/nav.php'; ?>
<header>
  <h1>RFID Timing</h1>
  <?php nav('results.php'); ?>
</header>
<main>
  <div class="toolbar">
    <label for="event-select">Event</label>
    <select id="event-select"></select>
    <a id="csv" class="button" href="#" hidden>Export CSV</a>
  </div>
  <div id="flash" class="flash" hidden></div>
  <div id="content"><p class="muted">Loading…</p></div>
</main>
<script src="common.js"></script>
<script src="results.js"></script>
</body>
</html>
