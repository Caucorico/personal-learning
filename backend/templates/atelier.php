<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="csrf" content="<?= htmlspecialchars($csrf, ENT_QUOTES) ?>">
  <meta name="theme-color" content="#193a32"><title>Atelier personnel</title>
  <link rel="stylesheet" href="/app.css"><script defer src="/app.js"></script>
</head>
<body>
  <div id="atelier-root" data-username="<?= htmlspecialchars($username ?? '', ENT_QUOTES) ?>"><p>Ouverture de l’atelier…</p></div>
  <noscript>Active JavaScript pour ouvrir l’atelier.</noscript>
</body>
</html>
