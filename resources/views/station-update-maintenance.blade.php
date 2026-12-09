<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="8; url=/settings?tab=updates">
    <title>Station update in progress</title>
    <style>
        :root { color-scheme: light dark; }
        body { max-width: 35rem; margin: 12vh auto; padding: 0 1.25rem; font: 1rem/1.6 system-ui, sans-serif; }
        h1 { font-size: 1.6rem; line-height: 1.25; }
        p:empty { display: none; }
    </style>
</head>
<body>
    <main>
        <h1>Station update in progress</h1>
        <!--# block name="no_snapshot_phase" --><!--# endblock -->
        <p role="status"><!--# include virtual="/_cmprovision_update_snapshot_phase" stub="no_snapshot_phase" --></p>
        <p>Updates will reopen automatically when the station is ready.</p>
        <p><a href="/settings?tab=updates">Check again</a></p>
        <p>If maintenance persists, check the updater from SSH or the local console.</p>
    </main>
</body>
</html>
