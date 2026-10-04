<?php /* Phase 2 admin portal: one page. All data comes from api.php via app.js. */ ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>RFID Timing</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<?php require __DIR__ . '/nav.php'; ?>
<header>
  <h1>RFID Timing</h1>
  <?php nav('index.php'); ?>
  <span id="collector-pill" class="pill">connecting…</span>
</header>

<div id="banner" class="banner" hidden></div>
<div id="clock-warning" class="banner warn" hidden></div>

<main>
  <section>
    <h2>Readers</h2>
    <div id="readers" class="readers"><p class="muted">Waiting for the collector…</p></div>
  </section>

  <section>
    <h2>Live passes</h2>
    <p class="muted small">Latest 50 passes, newest first. A pass is one run of reads of a tag at one reader. Names come from the tags linked in <strong id="event-name">the current event</strong>; a tag that is not linked shows only its EPC. Times are Africa/Johannesburg.</p>
    <div class="table-wrap">
      <table id="passes">
        <thead><tr><th>Time</th><th>Reader</th><th class="num">Bib</th><th>Name</th><th>EPC</th><th class="num">Reads</th><th class="num">Span</th></tr></thead>
        <tbody><tr><td colspan="7" class="muted">No passes yet.</td></tr></tbody>
      </table>
    </div>
  </section>
</main>
<script src="common.js"></script>
<script src="app.js"></script>
</body>
</html>
