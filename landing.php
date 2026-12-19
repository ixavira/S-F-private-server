<?php
declare(strict_types=1);

// The public entry point loads the game settings and database before this template.
if (PHP_SAPI !== 'cli' && !defined('SF_LANDING_REQUEST')) {
    header('Location: /');
    exit;
}
require_once __DIR__ . '/sf/announcements.php';
$e = static fn(?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

$sites          = (array) ($GLOBALS['sites'] ?? []);
$apkDownloadUrl = trim((string) ($GLOBALS['apkDownloadUrl'] ?? ''));

$clientDownloadUrl = trim((string) ($GLOBALS['clientDownloadUrl'] ?? ''));
if ($clientDownloadUrl === '') {
    $lpKok = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? __DIR__), '/\\');
    if (is_file($lpKok . '/download/RoadPvP.exe')) {
        $clientDownloadUrl = '/download/RoadPvP.exe';
    }
}
$brandFull = (string) ($GLOBALS['gameName'] ?? 'ElpisSF');

function lp_rank_filter(string $alias): string
{
    $a = $alias === '' ? '' : rtrim($alias, '.') . '.';
    return "{$a}banned = 0 AND {$a}name NOT LIKE 'AUTO BOT%'";
}

function lp_db(array $cfg): ?PDO
{
    $h = (string) ($cfg['host'] ?? '');
    $n = (string) ($cfg['name'] ?? '');
    if ($h === '' || $n === '') { return null; }
    try {
        $db = new PDO(
            "mysql:host={$h};dbname={$n};charset=utf8",
            (string) ($cfg['user'] ?? ''),
            (string) ($cfg['pass'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
        );
        $db->exec("SET sql_mode=''");
        return $db;
    } catch (Throwable $x) {
        return null;
    }
}

function lp_rows(?PDO $db, string $sql, array $args = []): array
{
    if (!$db instanceof PDO) { return []; }
    try {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $x) {
        return [];
    }
}

function lp_num(?PDO $db, string $sql, array $args = []): ?int
{
    $r = lp_rows($db, $sql, $args);
    return $r ? (int) ($r[0]['v'] ?? 0) : null;
}

function lp_managed_online_filter(?PDO $db, string $playerAlias): string
{
    if (!$db instanceof PDO) { return ''; }
    static $available = [];
    $key = spl_object_id($db);
    if (!array_key_exists($key, $available)) {
        try {
            $db->query('SELECT 1 FROM sf_autoplayer_accounts LIMIT 1');
            $available[$key] = true;
        } catch (Throwable $x) {
            $available[$key] = false;
        }
    }
    if (!$available[$key]) { return ''; }
    $alias = rtrim($playerAlias, '.');
    if (!preg_match('/^[a-z][a-z0-9_]*$/i', $alias)) { return ''; }
    return " AND NOT EXISTS (SELECT 1 FROM sf_autoplayer_accounts ap"
        . " WHERE ap.player_id={$alias}.ID AND ap.state<>'active')";
}

$now = time();

const LP_NEW_DAYS = 7;
function lp_is_new(array $s, int $now): bool
{
    $t = strtotime((string) ($s['opened'] ?? ''));
    return $t !== false && $t > 0 && ($now - $t) < LP_NEW_DAYS * 86400 && $t <= $now;
}

$sharedDb  = ($GLOBALS['db'] ?? null) instanceof PDO ? $GLOBALS['db'] : null;

$contribOk = is_file(__DIR__ . '/sf/contributions.php');
if ($contribOk) { require_once __DIR__ . '/sf/contributions.php'; }

$srv = [];

foreach ($sites as $key => $s) {

    $cfg = (array) ($s['db'] ?? []);
    $worldDb = $cfg ? lp_db($cfg) : $sharedDb;

    $srv[$key] = [
        'key'      => (string) $key,
        'label'    => (string) ($s['label'] ?? strtoupper((string) $key)),
        'note'     => (string) ($s['note'] ?? ''),
        'url'      => trim((string) ($s['url'] ?? '')),
        'up'       => $worldDb instanceof PDO,
        'news'     => $worldDb instanceof PDO && sf_ann_table_exists($worldDb) ? sf_ann_active($worldDb, 6, false) : [],
        'new'      => lp_is_new((array) $s, $now),

        'online'   => lp_num($worldDb, "SELECT COUNT(*) AS v FROM players p WHERE " . lp_rank_filter('p')
            . " AND p.poll > :t" . lp_managed_online_filter($worldDb, 'p'), [':t' => $now - 900]),
        'accounts' => lp_num($worldDb, "SELECT COUNT(*) AS v FROM players WHERE " . lp_rank_filter('')),
        'players'  => lp_rows($worldDb, "SELECT p.name, p.lvl, p.honor, p.class, g.name AS gname
            FROM players p LEFT JOIN guilds g ON g.ID = p.guild
            WHERE " . lp_rank_filter('p') . "
            ORDER BY p.honor DESC, p.lvl DESC LIMIT 10"),
        'guilds'   => lp_rows($worldDb, "SELECT g.name, g.honor, (SELECT COUNT(*) FROM players m WHERE m.guild = g.ID) AS members
            FROM guilds g ORDER BY g.honor DESC LIMIT 10"),

        'donors'   => ($contribOk && $worldDb instanceof PDO)
            ? sf_contrib_top($worldDb, 10, lp_rank_filter('p')) : [],
    ];
}

if (!$srv) {

    $srv['s1'] = ['key' => 's1', 'label' => 'Server1', 'note' => '', 'url' => '',
        'up' => $sharedDb instanceof PDO, 'new' => false,
        'online' => null, 'accounts' => null,
        'players' => [], 'guilds' => [], 'donors' => [], 'news' => []];
}

$first    = reset($srv);
$firstKey = (string) $first['key'];

$sfBase   = (string) preg_replace('/^s\d+\./', '', (string) ($GLOBALS['clientWeb'] ?? ''));
$heroPlay = $sfBase !== '' ? 'https://' . $sfBase . '/?play=1' : (string) $first['url'];

if (!str_contains($sfBase, '.')) {
    $heroPlay = (string) ($first['url'] ?: '/?play=1');
}

$classNames = [1 => 'Warrior', 2 => 'Mage', 3 => 'Scout', 4 => 'Assassin', 5 => 'Battle Mage',
               6 => 'Berserker', 7 => 'Demon Hunter', 8 => 'Druid', 9 => 'Bard'];

// The selected world drives the status, game link, public announcements and all three lists.
$selected = $firstKey;
foreach ($srv as $world) {
    if (!$srv[$selected]['up'] && $world['up']) $selected = $world['key'];
}
if (is_string($_GET['world'] ?? null) && isset($srv[$_GET['world']])) $selected = $_GET['world'];
foreach ($srv as $key => $world) {
    $srv[$key]['label'] = preg_replace('/^(World|Server)(\d+)$/i', '$1 $2', $world['label']);
    $url = count($srv) > 1 ? $world['url'] : $heroPlay;
    $srv[$key]['play'] = $url ?: $heroPlay;
}
$current = $srv[$selected];
$base = '/res/landing/eclipse/';
$asset = static fn(string $name): string => $base.$name.'?v='.filemtime(__DIR__.$base.$name);
$icon = static fn(string $key): string => '<svg class="icon" aria-hidden="true"><use href="#icon-'.$key.'"/></svg>';
$groups = ['players'=>'Players', 'guilds'=>'Guilds', 'donors'=>'Supporters'];
$platforms = ['Windows'=>$clientDownloadUrl, 'Android'=>$apkDownloadUrl];
$nav = ['home'=>'Home', 'news'=>'News', 'hall-of-fame'=>'Rankings', 'downloads'=>'Downloads', 'faq'=>'FAQ', 'rules'=>'Rules'];
$kinds = sf_ann_kinds();
$levelCap = (int)($GLOBALS['levelLimit'] ?? 999);
$updates = [
    ['Tavern', 'More XP every 100 levels', 'Tavern quests now award double XP from level 100, triple from 200, and up to 10× from level 900. At level '.$levelCap.', quests still earn Mystic XP.'],
    ['Arena Manager', 'Every rune counts', 'Arena Manager now uses your full rune balance for production. You can buy one upgrade, buy in bulk, or choose MAX to spend what you can afford.'],
    ['Combat', 'Full damage on the final hit', 'When a hit deals 1,000 damage to an enemy with 100 HP, the battle shows all 1,000 damage. The health bar stops at zero.'],
];
$faq = [
    'How do I create my first hero?' => 'Choose a world and select Enter World. In the game, pick a class, customize your hero and complete registration. Returning players can sign in on the same world.',
    'Do I need to download the game?' => 'No. You can play for free in your browser. The Windows and Android versions are optional.',
    'Where is my character?' => 'Characters and rankings belong to a specific world. Check the world name before signing in. If you have lost your password, use a recovery code you saved in the Settings menu.',
    'What happens at level '.$levelCap.'?' => 'Your character stays at level '.$levelCap.'. You can keep earning Mystic XP from quests and spend your points in the Mystic Level menu.',
    'How do I get help or report a bug?' => 'Open the in-game menu and select Account, then Support. Include your world, character name and what happened. Never include your password or a recovery code.',
];
$rules = [
    'Protect your account' => 'Keep your password and recovery codes private. Only use accounts you have permission to access.',
    'Play fairly' => 'Use only the automation tools provided by the game. Report bugs through Support and avoid using them for an advantage.',
    'Respect other players' => 'Keep names, guild descriptions and chat free of harassment, hate speech and illegal content.',
    'Keep trading in the game' => 'Do not buy or sell accounts or items for real money outside the game.',
    'Respect the server' => 'Do not disrupt the service or try to access other players’ data or restricted areas.',
];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($brandFull) ?> — Enter the world</title>
<meta name="description" content="Play ElpisSF for free in your browser. Create a hero, join a guild, check the latest world news and see who leads the Hall of Fame.">
<meta name="theme-color" content="#101012">
<link rel="icon" href="<?= $base ?>mark.svg" type="image/svg+xml">
<link rel="preload" as="image" href="<?= $asset('crossing.webp') ?>">
<link rel="preload" as="font" type="font/woff2" crossorigin href="/res/ui/fonts/manrope-latin-wght-normal.woff2">
<link rel="stylesheet" href="<?= $asset('landing.css') ?>">
<script src="<?= $asset('landing.js') ?>" defer></script>
</head>
<body>
<svg xmlns="http://www.w3.org/2000/svg" style="position:absolute;width:0;height:0" aria-hidden="true">
<defs>
<symbol id="icon-next" viewBox="0 0 32 24"><path d="M2 12h27m-9-9 9 9-9 9"/></symbol>
<symbol id="icon-chevron" viewBox="0 0 24 24"><path d="m4 8 8 8 8-8"/></symbol>
<symbol id="icon-windows" viewBox="0 0 24 24"><path stroke="none" fill="currentColor" d="M1 4.2 10.4 3v8.25H1zM12 2.8 23 1.2v10.05H12zM1 12.75h9.4V21L1 19.8zm11 0h11V23l-11-1.6z"/></symbol>
<symbol id="icon-android" viewBox="0 0 24 24"><g fill="currentColor" stroke="none"><rect x="5" y="9" width="14" height="10" rx="1"/><path fill-rule="evenodd" d="M5 8C5 0 19 0 19 8ZM8 5a.8.8 0 1 0 1.6 0A.8.8 0 1 0 8 5m6.4 0a.8.8 0 1 0 1.6 0 .8.8 0 1 0-1.6 0"/></g><path stroke-width="2.8" d="M2.5 10v6m19-6v6M9 18v4m6-4v4"/><path d="m8 4-2-3m10 3 2-3"/></symbol>
<symbol id="icon-compass" viewBox="0 0 40 40"><circle cx="20" cy="20" r="13"/><path d="M20 0v40M0 20h40M20 2l2 16 16 2-16 2-2 16-2-16-16-2 16-2z" fill="currentColor" stroke="none"/></symbol>
<symbol id="icon-guilds" viewBox="0 0 60 60"><path d="M7 7h46M13 8l2 31 15 13 15-13 2-31M17 8l2 29 11 9 11-9 2-29M30 7V2M30 52v6M10 8 8 37l-4 8 4-2 2 4-2-10M50 8l2 29 4 8-4-2-2 4 2-10"/><path fill="currentColor" stroke="none" d="m30 11 2.6 11 8 2-8 2L30 40l-2.6-14-8-2 8-2zM5 4l4 3-4 3-4-3zm50 0 4 3-4 3-4-3z"/></symbol>
<symbol id="icon-players" viewBox="0 0 60 60"><g id="leaves"><path d="M40 56C1 46 3 20 17 6"/><path fill="currentColor" stroke="none" d="M12 13Q13 4 22 2Q19 10 12 13M10 19Q4 14 9 7L10 19M10 20Q11 13 20 11Q16 18 10 20M9 29Q2 24 3 17Q9 21 9 29M9 30Q9 22 17 19Q15 27 9 30M13 38Q4 35 2 28Q10 30 13 38M14 39Q10 31 18 28Q17 35 14 39M20 46Q10 47 7 39Q14 39 20 46M21 45Q14 40 20 34Q22 40 21 45M29 51Q22 55 15 49Q24 47 29 51M30 51Q21 47 24 41Q29 44 30 51"/></g><use href="#leaves" transform="translate(60 0) scale(-1 1)"/></symbol>
<symbol id="icon-donors" viewBox="0 0 60 60"><path d="M30 55C27 45 9 41 9 27c0-10 13-16 21-4 12-14 25-2 20 10-4 10-17 13-20 22Z"/><path d="M30 50C26 43 11 37 13 26c1-8 11-9 17 2 7-11 17-11 17 0 0 9-13 15-17 22Z"/><path d="M21 15Q19 10 25 6q-1 7 2 7Q33 6 30 1q9 5 5 14l6-6-2 6M7 33Q1 28 5 17q0 7 4 5m43 11q6-5 3-15-1 5-5 5" fill="currentColor"/></symbol>
</defs></svg>
<a href="#launch" class="skip">Skip to game</a>
<header class="top">
  <div class="wrap mast">
    <a class="brand" href="#home"><img src="<?= $base ?>mark.svg" width="48" height="48" alt=""><?= $e($brandFull) ?></a>
    <button class="toggle" type="button" aria-controls="navigation" aria-expanded="false" aria-label="Toggle navigation"><span></span></button>
    <nav id="navigation" aria-label="Main">
      <?php foreach ($nav as $id=>$text): ?>
      <a href="#<?= $id ?>" <?= $id==='home' ? 'aria-current="location"' : '' ?>><?= $text ?></a>
      <?php endforeach; ?>
    </nav>
    <div class="server" aria-live="polite"><i class="dot" data-up="<?= (int)$current['up'] ?>"></i>Server <span data-state><?= $current['up']?'online':'offline' ?></span></div>
  </div>
</header>
<main>
  <section id="home" aria-label="Play ElpisSF">
    <div class="hero">
      <div class="landscape" aria-hidden="true">
        <img src="<?= $asset('crossing.webp') ?>" width="1254" height="1254" fetchpriority="high" alt="">
        <div class="embers"></div>
      </div>
      <div class="intro">
        <div class="ornament" aria-hidden="true"></div>
        <h1><?= $e($brandFull) ?></h1>
        <p class="tagline">One life to spend. A thousand ways to return.</p>
        <div id="launch" tabindex="-1">
          <details class="picker">
            <summary><?= $icon('compass') ?><i class="dot" data-up="<?= (int)$current['up'] ?>"></i><span data-world-name><?= $e($current['label']) ?></span><?= $icon('chevron') ?></summary>
            <div class="choices">
              <?php foreach ($srv as $s): ?>
              <a href="?world=<?= rawurlencode($s['key']) ?>#home" data-choice="<?= $e($s['key']) ?>" data-name="<?= $e($s['label']) ?>" data-up="<?= (int)$s['up'] ?>" data-play="<?= $e($s['play']) ?>" aria-current="<?= $s['key']===$selected?'true':'false' ?>">
                <i class="dot" data-up="<?= (int)$s['up'] ?>"></i>
                <span><?= $e($s['label']) ?><?= $s['new']?' · New':'' ?></span>
                <small><?= $s['up'] ? ($s['online']===null?'Online':number_format($s['online']).' online') : 'Offline' ?></small>
              </a>
              <?php endforeach; ?>
            </div>
          </details>
          <a class="launch" <?= $current['up'] ? 'href="'.$e($current['play']).'"' : 'aria-disabled="true"' ?>><span><b data-action><?= $current['up'] ? 'Enter World' : 'World offline' ?></b> <?= $icon('next') ?></span></a>
        </div>
        <p class="browser">Free to play in your browser</p>
        <div class="platforms">
          <?php foreach ($platforms as $platform=>$url): ?>
          <a href="<?= $url!==''?$e($url):'#downloads' ?>" rel="noopener"><?= $icon(strtolower($platform)) ?><span><?= $platform ?></span></a>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <div class="wrap shortcuts">
      <div class="ruleline"><i></i></div>
      <h2>Hall of Fame</h2>
      <?php foreach ($groups as $key=>$title): ?>
        <a href="#<?= $key ?>"><?= $icon($key) ?><span><?= $title ?></span><?= $icon('next') ?></a>
      <?php endforeach; ?>
    </div>
  </section>
  <section id="news" class="section wrap">
    <div class="heading"><h2>News</h2><span data-world-name><?= $e($current['label']) ?></span></div>
    <?php foreach ($srv as $s): ?>
    <div data-world="<?= $e($s['key']) ?>" <?= $s['key']===$selected?'':'hidden' ?>>
      <?php foreach ($s['news'] as $entry): ?>
      <article class="notice">
        <div class="eyebrow"><?= $e($kinds[$entry['kind']][0] ?? 'News') ?><?= $entry['pinned']?' · Pinned':'' ?> &nbsp; / &nbsp; <?= date('j M Y', (int)($entry['starts_at'] ?: $entry['created_at'])) ?></div>
        <?php if ($entry['title']!==''): ?><h3><?= $e($entry['title']) ?></h3><?php endif; ?>
        <p><?= sf_ann_body_html($entry['body']) ?></p>
      </article>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
    <div class="updates">
      <?php foreach ($updates as [$label,$title,$text]): ?>
        <article><div class="storyart" aria-hidden="true"></div><span class="eyebrow"><?= $e($label) ?></span><h3><?= $e($title) ?></h3><p><?= $e($text) ?></p></article>
      <?php endforeach; ?>
    </div>
  </section>
  <section id="hall-of-fame" class="section wrap">
    <div class="heading"><h2>Hall of Fame</h2>
      <form class="switch" action="#hall-of-fame" method="get">
        <label for="ranking-world">Rankings</label>
        <select id="ranking-world" name="world">
          <?php foreach ($srv as $s): ?>
            <option value="<?= $e($s['key']) ?>" <?= $s['key']===$selected?'selected':'' ?>><?= $e($s['label']) ?></option>
          <?php endforeach; ?>
        </select>
        <noscript><button>Show</button></noscript>
      </form>
    </div>
    <?php foreach ($srv as $s): ?>
    <div class="counts" data-world="<?= $e($s['key']) ?>" <?= $s['key']===$selected?'':'hidden' ?>>
      <?php if ($s['up']): ?>
        <span><b><?= $s['online']===null?'—':number_format($s['online']) ?></b> online in the last 15 min</span>
        <span><b><?= $s['accounts']===null?'—':number_format($s['accounts']) ?></b> total <?= $s['accounts'] === 1 ? 'account' : 'accounts' ?></span>
      <?php else: ?>Rankings are temporarily unavailable.<?php endif; ?>
    </div>
    <?php endforeach; ?>
    <div class="boards">
      <?php foreach ($groups as $key=>$title): ?>
        <section id="<?= $key ?>" class="board">
          <h3><?= $icon($key) ?><?= $title ?></h3>
          <?php foreach ($srv as $s): ?>
          <div data-world="<?= $e($s['key']) ?>" <?= $s['key']===$selected?'':'hidden' ?>>
            <?php if (!$s[$key]): ?>
              <p><?= !$s['up']?'World offline':($key==='donors'?'No supporters yet.':'No rankings yet.') ?></p>
            <?php else: ?>
              <table aria-label="<?= $e($title.' · '.$s['label']) ?>">
                <thead><tr><th>#</th><th><?= $key==='guilds'?'Guild':'Player' ?></th>
                  <?php if ($key!=='donors'): ?><th><?= $key==='guilds'?'Members':'Level' ?></th><th>Honor</th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($s[$key] as $i=>$row): ?>
                  <tr><td><?= $i+1 ?></td><td><?= $e($row['name']) ?>
                  <?php if ($key==='players'): ?>
                    <small><?= $e(implode(' · ', array_filter([$classNames[(int)$row['class']] ?? '', $row['gname'] ?? '']))) ?></small>
                  <?php endif; ?></td>
                  <?php if ($key!=='donors'): ?>
                    <td><?= number_format((int)($key==='players'?$row['lvl']:$row['members'])) ?></td><td><?= number_format((int)$row['honor']) ?></td>
                  <?php endif; ?></tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </section>
      <?php endforeach; ?>
    </div>
  </section>
  <section class="section wrap" id="downloads">
    <div class="heading"><h2>Downloads</h2><span>Game version <?= $e($webClientVersion) ?></span></div>
    <div class="install">
      <div>
        <h3>Play on your device</h3>
        <p>Install the game or <a href="#home">play in your browser</a>. Choose the same world to return to your hero.</p>
      </div>
      <?php foreach ($platforms as $platform=>$url): ?>
        <a class="device" <?= $url!==''?'href="'.$e($url).'"':'aria-disabled="true"' ?> rel="noopener">
          <?= $icon(strtolower($platform)) ?><span><?= $platform ?><small><?= $url===''?'Coming soon':($platform==='Windows'?'Download for PC':'Download APK') ?></small></span>
          <?= $icon('next') ?>
        </a>
      <?php endforeach; ?>
    </div>
  </section>
  <div class="wrap guide">
    <section class="section" id="faq">
      <div class="heading"><h2>FAQ</h2></div>
      <?php foreach ($faq as $question=>$answer): ?>
        <details class="question"><summary><?= $e($question) ?></summary><p><?= $e($answer) ?>
          <?php if ($question==='Where is my character?'): ?><a href="/recover.php">Recover account</a><?php endif; ?></p>
        </details>
      <?php endforeach; ?>
    </section>
    <section class="section" id="rules">
      <div class="heading"><h2>Rules</h2></div>
      <ol>
      <?php foreach ($rules as $title=>$text): ?>
        <li><strong><?= $e($title) ?></strong><p><?= $e($text) ?></p></li>
      <?php endforeach; ?>
      </ol>
    </section>
  </div>
</main>
<footer class="wrap">
  <div class="foot">
    <a class="brand" href="#home"><img src="<?= $base ?>mark.svg" width="38" height="38" alt=""><?= $e($brandFull) ?></a>
    <div class="versions">WebGL <?= $e($webClientVersion) ?> <span>·</span> Server <?= (int)$gameVersion ?></div>
    <a href="/recover.php">Recover account</a>
    <a href="#home">Back to top ↑</a>
  </div>
  <p class="fine">© <?= date('Y') ?> <?= $e($brandFull) ?> · Independently operated fantasy RPG</p>
</footer>
</body>
</html>
