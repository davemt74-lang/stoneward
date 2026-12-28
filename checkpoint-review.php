<?php
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Checkpoint review</title>
<link rel="stylesheet" href="assets/css/canvas-projects.css?v=1.3.394"></head>
<body class="sf-checkpoint-review"><main><h1>Checkpoint review</h1><p role="status" id="reviewStatus">Opening checkpoint…</p>
<section id="visual" aria-label="Checkpoint preview"></section>
<form hidden id="feedback"><label id="trackLabel">Song <select id="song"></select></label>
<button type="button" id="playSong">Play song</button><audio id="reviewAudio" controls hidden></audio>
<label>Playback time (minutes:seconds) <input id="moment" value="0:00" required pattern="[0-9]{1,4}:[0-5][0-9]"></label>
<button type="button" id="useTime">Use current playback time</button>
<label>Feedback <textarea id="comment" maxlength="1000" required></textarea></label>
<button type="submit">Send feedback</button></form></main>
<?php foreach(['vp3-music-player','canvas-gallery','vendor/acorn','canvas-preview-guard','canvas-audio-sdk','canvas-library-runtime','public-agent-canvas','checkpoint-review'] as $script): ?>
<script src="assets/js/<?=$script?>.js?v=1.3.394-hosted1"></script><?php endforeach; ?></body></html>
