<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="csrf" content="<?= htmlspecialchars($csrf, ENT_QUOTES) ?>">
  <meta name="theme-color" content="#193a32"><title>Atelier personnel</title>
  <link rel="stylesheet" href="/app.css"><script defer src="/app.js"></script>
</head>
<body>
  <a class="skip" href="#main">Aller au contenu</a>
  <div class="shell">
    <aside class="sidebar">
      <a class="brand" href="#today"><span class="mark" aria-hidden="true">a.</span><span>Atelier<small>Personnel</small></span></a>
      <nav aria-label="Navigation principale" id="nav">
        <a href="#today"><i>◐</i>Aujourd’hui</a><a href="#rooms"><i>◧</i>Salons</a>
        <a href="#telegram"><i>↗</i>Telegram</a>
        <a href="#projects"><i>▤</i>Projets</a><a href="#agenda"><i>▦</i>Agenda</a>
        <a href="#agents"><i>◎</i>Assistants</a><a href="#activity"><i>≋</i>Activité</a>
        <a href="#settings"><i>⚙</i>Réglages</a>
      </nav>
      <div class="identity"><b aria-hidden="true">●</b><span>Mon espace<small>Profil personnel</small></span></div>
    </aside>
    <main id="main" tabindex="-1">
      <div class="topline"><span>Atelier personnel <span aria-hidden="true">/</span> <b id="crumb">Aujourd’hui</b></span><time id="today-date"></time></div>
      <header class="pagehead"><h1 id="title">Aujourd’hui</h1><div id="actions"></div></header>
      <div id="content" aria-busy="true"><p>Ouverture de l’atelier…</p></div>
    </main>
  </div>
  <dialog id="dialog"><form id="form"><header><h2 id="form-title"></h2><button type="button" class="icon" data-close aria-label="Fermer">×</button></header><div id="fields"></div><p class="form-error" role="alert"></p><footer><button type="button" class="secondary" data-close>Annuler</button><button type="submit">Enregistrer</button></footer></form></dialog>
  <div id="notice" role="status" aria-live="polite"></div>
</body></html>
