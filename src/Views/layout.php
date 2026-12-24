<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title ?? 'BlackNova Traders') ?></title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%);
            color: #e0e0e0;
            min-height: 100vh;
            padding: 20px;
        }

        /* Plain links: a light blue that reads well on the dark panels, the same before and after a visit. :where()
           keeps these at the lowest weight, so buttons, menus and links given their own colour are unchanged. */
        a:where(:link, :visited) {
            color: #5dade2;
        }

        a:where(:hover, :focus-visible) {
            color: #aed6f1;
        }

        /* Full width unless the admin caps it (Admin -> Settings -> Look, issue #165). */
        .container {
            max-width: var(--page-max, none);
            margin: 0 auto;
        }

        /* Long reading text keeps a comfortable line length on wide screens. */
        .content article p, .readable {
            max-width: 80ch;
        }

        @media screen and (min-width: 1600px) {
            body {
                padding: 24px 40px;
            }
        }

        header {
            background: rgba(15, 76, 117, 0.3);
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 20px;
            border: 1px solid rgba(52, 152, 219, 0.3);
        }

        h1 {
            color: #3498db;
            text-shadow: 0 0 10px rgba(52, 152, 219, 0.5);
        }

        .nav {
            display: flex;
            gap: 15px;
            margin-top: 15px;
            flex-wrap: wrap;
        }

        .nav a, .btn {
            background: rgba(52, 152, 219, 0.2);
            color: #3498db;
            padding: 10px 20px;
            text-decoration: none;
            border-radius: 5px;
            border: 1px solid rgba(52, 152, 219, 0.5);
            transition: all 0.3s;
            display: inline-block;
            cursor: pointer;
            font-size: 14px;
        }

        .nav a:hover, .btn:hover {
            background: rgba(52, 152, 219, 0.4);
            box-shadow: 0 0 15px rgba(52, 152, 219, 0.5);
        }

        /* The search box in the menu (issue #263) */
        .nav-search { margin: 0; display: inline-flex; }
        .nav-search input { width: 150px; padding: 9px 10px; font-size: 14px; }

        /* Messages link while there are unread messages */
        .nav a.nav-unread {
            background: rgba(231, 76, 60, 0.35);
            color: #fff;
            border-color: #e74c3c;
            font-weight: bold;
            animation: nav-unread-glow 1.6s ease-in-out infinite;
        }

        .nav a.nav-unread:hover {
            background: rgba(231, 76, 60, 0.55);
        }

        .nav-badge {
            display: inline-block;
            min-width: 1.4em;
            margin-left: 6px;
            padding: 1px 6px;
            border-radius: 999px;
            background: #e74c3c;
            color: #fff;
            font-size: 12px;
            line-height: 1.4;
            text-align: center;
        }

        @keyframes nav-unread-glow {
            0%, 100% { box-shadow: 0 0 4px rgba(231, 76, 60, 0.5); }
            50% { box-shadow: 0 0 16px rgba(231, 76, 60, 0.95); }
        }

        @media (prefers-reduced-motion: reduce) {
            .nav a.nav-unread { animation: none; box-shadow: 0 0 10px rgba(231, 76, 60, 0.8); }
        }

        .content {
            background: rgba(22, 33, 62, 0.6);
            padding: 30px;
            border-radius: 10px;
            border: 1px solid rgba(52, 152, 219, 0.2);
        }

        .alert {
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
            border-left: 4px solid;
        }

        .alert-success {
            background: rgba(46, 204, 113, 0.2);
            border-color: #2ecc71;
            color: #2ecc71;
        }

        .alert-error {
            background: rgba(231, 76, 60, 0.2);
            border-color: #e74c3c;
            color: #e74c3c;
        }

        .alert-info {
            background: rgba(52, 152, 219, 0.2);
            border-color: #3498db;
            color: #3498db;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin: 20px 0;
        }

        th, td {
            padding: 12px;
            text-align: left;
            border-bottom: 1px solid rgba(52, 152, 219, 0.2);
        }

        th {
            background: rgba(52, 152, 219, 0.2);
            color: #3498db;
        }

        /* Row headers (the label column of a two-column details table) look like ordinary cells. */
        th[scope="row"] {
            background: none;
            color: inherit;
            font-weight: normal;
        }

        tr:hover {
            background: rgba(52, 152, 219, 0.1);
        }

        input[type="text"],
        input[type="email"],
        input[type="password"],
        input[type="number"],
        textarea,
        select {
            width: 100%;
            padding: 10px;
            background: rgba(22, 33, 62, 0.8);
            border: 1px solid rgba(52, 152, 219, 0.3);
            border-radius: 5px;
            color: #e0e0e0;
            margin: 5px 0;
        }

        input[type="submit"],
        button[type="submit"] {
            background: rgba(52, 152, 219, 0.3);
            color: #3498db;
            padding: 12px 30px;
            border: 1px solid rgba(52, 152, 219, 0.5);
            border-radius: 5px;
            cursor: pointer;
            font-size: 16px;
            transition: all 0.3s;
        }

        input[type="submit"]:hover,
        button[type="submit"]:hover {
            background: rgba(52, 152, 219, 0.5);
            box-shadow: 0 0 15px rgba(52, 152, 219, 0.5);
        }

        .stat-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin: 20px 0;
        }

        .stat-card {
            background: rgba(15, 76, 117, 0.3);
            padding: 15px;
            border-radius: 8px;
            border: 1px solid rgba(52, 152, 219, 0.3);
        }

        .stat-label {
            color: #7f8c8d;
            font-size: 12px;
            text-transform: uppercase;
        }

        .stat-value {
            color: #3498db;
            font-size: 24px;
            font-weight: bold;
            margin-top: 5px;
        }

        footer {
            text-align: center;
            margin-top: 30px;
            color: #7f8c8d;
            font-size: 12px;
        }

        /* Mobile Responsive Styles */
        @media screen and (max-width: 768px) {
            body {
                padding: 10px;
                font-size: 14px;
            }

            .container {
                max-width: 100%;
            }

            header {
                padding: 15px;
            }

            h1 {
                font-size: 24px;
            }

            .nav {
                flex-direction: column;
                gap: 8px;
            }

            .nav a, .btn {
                padding: 12px 15px;
                font-size: 16px;
                text-align: center;
                min-height: 44px; /* Minimum touch target size */
                display: flex;
                align-items: center;
                justify-content: center;
            }

            .content {
                padding: 15px;
            }

            table {
                display: block;
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
                white-space: nowrap;
            }

            th, td {
                padding: 8px;
                font-size: 13px;
            }

            .stat-grid {
                grid-template-columns: 1fr;
                gap: 10px;
            }

            .stat-value {
                font-size: 20px;
            }

            input[type="text"],
            input[type="email"],
            input[type="password"],
            input[type="number"],
            textarea,
            select {
                padding: 12px;
                font-size: 16px; /* Prevents zoom on iOS */
                min-height: 44px;
            }

            input[type="submit"],
            button[type="submit"],
            button.btn {
                padding: 14px 20px;
                font-size: 16px;
                min-height: 44px;
                width: 100%;
                margin: 5px 0;
            }

            .alert {
                padding: 12px;
                font-size: 14px;
            }

            /* Prevent text selection on buttons for better touch experience */
            .nav a, .btn, button {
                -webkit-tap-highlight-color: rgba(52, 152, 219, 0.3);
                user-select: none;
                -webkit-user-select: none;
            }

            /* Stack form elements vertically on mobile */
            form > div {
                margin-bottom: 15px;
            }

            /* Make sure flex containers stack on mobile */
            .admin-header {
                flex-direction: column;
                align-items: flex-start;
                gap: 15px;
            }

            .admin-header .btn {
                width: auto;
            }
        }

        @media screen and (max-width: 480px) {
            body {
                padding: 5px;
            }

            header {
                padding: 10px;
            }

            h1 {
                font-size: 20px;
            }

            .content {
                padding: 10px;
            }

            th, td {
                padding: 6px;
                font-size: 12px;
            }

            .stat-value {
                font-size: 18px;
            }
        }

        /* Touch-friendly improvements for all devices */
        @media (hover: none) and (pointer: coarse) {
            /* Mobile device with touch */
            .nav a:hover, .btn:hover {
                background: rgba(52, 152, 219, 0.2);
                box-shadow: none;
            }

            .nav a:active, .btn:active {
                background: rgba(52, 152, 219, 0.4);
                transform: scale(0.98);
            }

            input[type="submit"]:hover,
            button[type="submit"]:hover {
                background: rgba(52, 152, 219, 0.3);
                box-shadow: none;
            }

            input[type="submit"]:active,
            button[type="submit"]:active {
                background: rgba(52, 152, 219, 0.5);
                transform: scale(0.98);
            }
        }

        /* Improve form layouts on mobile */
        @media screen and (max-width: 768px) {
            form {
                width: 100%;
            }

            form > div {
                margin-bottom: 15px;
            }

            label {
                display: block;
                margin-bottom: 5px;
                font-weight: 500;
            }

            /* Stack grid layouts on mobile */
            div[style*="grid-template-columns"] {
                grid-template-columns: 1fr !important;
            }

            /* Make navigation link grids stack */
            div[style*="repeat(auto-fill"] {
                grid-template-columns: 1fr !important;
            }
        }

        /* Table wrapper for horizontal scrolling on mobile */
        .table-wrapper {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            margin: 20px 0;
        }

        @media screen and (max-width: 768px) {
            .table-wrapper {
                margin: 15px -15px;
                padding: 0 15px;
            }

            table {
                min-width: 600px; /* Ensure table doesn't shrink too much */
            }
        }
    </style>
    <link rel="stylesheet" href="<?= \BNT\Services\PageStyle::asset('/assets/css/space.css') ?>">
    <?php $deepSpace = \BNT\Services\PageStyle::$deepSpace; ?>
    <?php if ($pageMax = \BNT\Services\PageStyle::maxWidth()): ?>
    <style>:root { --page-max: <?= $pageMax ?>px; }</style>
    <?php endif; ?>
    <?php if ($nebulaUpload = \BNT\Core\GameArtwork::nebula()): ?>
    <style>:root { --art-nebula: url('<?= htmlspecialchars($nebulaUpload) ?>'); }</style>
    <?php endif; ?>
    <?php if ($deepSpace): ?>
    <link rel="stylesheet" href="<?= \BNT\Services\PageStyle::asset('/assets/css/deep-space.css') ?>">
    <?php if ($dsBackground = \BNT\Services\PageStyle::backgroundUrl()): ?>
    <style>body.ds { --ds-bg: url('<?= $dsBackground ?>'); }</style>
    <?php endif; ?>
    <?php endif; ?>
</head>
<?php
// The page's alerts and content, the same in both styles (the classic style, or Deep Space: issue #167).
ob_start();
?>
            <?php
            // Display flash messages
            if (isset($session)) {
                if ($message = $session->get('message')) {
                    echo '<div class="alert alert-success">' . htmlspecialchars($message) . '</div>';
                    $session->remove('message');
                }
                if ($error = $session->get('error')) {
                    echo '<div class="alert alert-error">' . htmlspecialchars($error) . '</div>';
                    $session->remove('error');
                }
            }
            ?>

            <?php if (!empty($showHeader) && ($galacticEvent = \BNT\Services\EventService::$banner)): ?>
                <div class="alert alert-info" style="margin-bottom: 15px;">
                    <strong><?= htmlspecialchars($galacticEvent['label']) ?>:</strong> <?= htmlspecialchars($galacticEvent['description']) ?>
                    Ends <?= htmlspecialchars(date('M j, g:i A', strtotime((string)$galacticEvent['ends_at']))) ?>. <a href="/events">Events</a>
                </div>
            <?php endif; ?>
            <?php $roundBanner = \BNT\Services\WinConditions::$banner; ?>
            <?php if (!empty($showHeader) && $roundBanner && $roundBanner['over']): ?>
                <div class="alert alert-info round-banner" style="margin-bottom: 15px;">
                    <strong>The round is over.</strong>
                    <?= !empty($roundBanner['winner']['name']) ? htmlspecialchars($roundBanner['winner']['name']) . ' won' . ($roundBanner['winner']['members'] ? ' with a score of ' . number_format((int)$roundBanner['winner']['score']) : '') . '.' : 'Nobody won.' ?>
                    No more moves, trades or fights until the next round starts. <a href="/round">Results</a> &middot; <a href="/hall-of-fame">Hall of Fame</a>
                </div>
            <?php elseif (!empty($showHeader) && $roundBanner && $roundBanner['countdown']): ?>
                <div class="alert alert-error round-banner" style="margin-bottom: 15px;">
                    <strong>Countdown:</strong> <?= htmlspecialchars((string)$roundBanner['countdown']['team']) ?> reached the target score
                    and wins in <?= htmlspecialchars($roundBanner['countdown']['time_left']) ?> unless their score drops below it. <a href="/round">Round</a>
                </div>
            <?php endif; ?>
            <?php if (!empty($showHeader)): ?>
                <?php if (\BNT\Services\MaintenanceMode::$on): ?>
                    <div class="alert alert-error" style="margin-bottom: 15px;">Maintenance mode is on: players are locked out; you can play because you are signed in as admin.</div>
                <?php endif; ?>
                <?php foreach (\BNT\Services\AnnouncementService::$banner as $announcement): ?>
                    <div class="alert <?= $announcement['level'] === 'warning' ? 'alert-error' : 'alert-info' ?> announcement" style="margin-bottom: 15px;">
                        <strong><?= $announcement['level'] === 'warning' ? 'Important' : 'Announcement' ?>:</strong> <?= htmlspecialchars($announcement['message']) ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php
            // The round's rules that apply to this page (RuleNotices, issue #95).
            $rulePage = !empty($showHeader) && isset($ship) && is_array($ship) && \BNT\Services\RuleNotices::$current
                ? \BNT\Services\RuleNotices::pageFor($_SERVER['REQUEST_URI'] ?? '/') : null;
            $ruleNotes = $rulePage !== null ? \BNT\Services\RuleNotices::$current->forPage($rulePage, $ship) : [];
            ?>
            <?php if ($ruleNotes): ?>
                <div class="alert alert-info rule-notices" role="note" aria-label="Rules this round" style="margin-bottom: 15px; border-left: 4px solid #f39c12;">
                    <?php foreach ($ruleNotes as $note): ?>
                        <div data-rule="<?= htmlspecialchars($note['key']) ?>" style="margin: 2px 0;">⚖️ <?= htmlspecialchars($note['text']) ?></div>
                    <?php endforeach; ?>
                    <small><a href="/round#rules">All the rules this round</a></small>
                </div>
            <?php endif; ?>
            <?= $content ?? '' ?>
<?php $pageBody = ob_get_clean(); ?>
<?php ob_start(); ?>
            <?php $sourceUrl = $config['game']['source_url'] ?? (getenv('SOURCE_URL') ?: 'https://github.com/Dragonsys/bnt-enhanced'); ?>
            <?php /* The name and version (src/Version.php); "Source code" offers the source: AGPL-3.0 section 13. */ ?>
            <?= htmlspecialchars(\BNT\Version::display()) ?>
            | A Modernized &amp; Enhanced Edition | &copy; <?= date('Y') ?>
            | <a href="<?= htmlspecialchars((string)$sourceUrl) ?>" rel="noopener" style="color: #7f8c8d;">Source code</a> (AGPL-3.0)
            <?php if (\BNT\Services\GameList::$footerLink !== null): ?>
            | <a href="<?= htmlspecialchars(\BNT\Services\GameList::$footerLink) ?>" rel="noopener" class="footer-game-list" style="color: #7f8c8d;">Find other games</a>
            <?php endif; ?>
            <?php if (isset($session)): ?>
            | <a href="/admin/login" class="footer-admin" style="color: #e74c3c; text-decoration: none;">Admin</a>
            <?php endif; ?>
<?php $pageFooter = ob_get_clean(); ?>
<?php if ($deepSpace): ?>
<?php
$menuPath = \BNT\Services\PageStyle::path($_SERVER['REQUEST_URI'] ?? '/');
// The sidebar: the admin menu on admin pages (admin_npc_nav.php sets $adminMenu, issue #171), the game menu for a captain.
$playerMenu = !empty($showHeader) && isset($ship);
$sideMenu = !empty($adminMenu) ? \BNT\Services\PageStyle::ADMIN_MENU : ($playerMenu ? \BNT\Services\PageStyle::playerMenu() : null);
$sideHere = $sideMenu !== null ? \BNT\Services\PageStyle::current($sideMenu, $menuPath) : null;
?>
<body class="ds">
    <div class="ds-frame">
        <header class="ds-top">
            <a class="ds-brand" href="<?= !empty($adminMenu) ? '/admin' : (isset($ship) ? '/main' : '/') ?>">BlackNova Traders<?= !empty($adminMenu) ? ' <span class="ds-admin-tag">Admin</span>' : '' ?></a>
            <?php if (\BNT\Services\UniverseClock::$current !== null): ?>
            <span class="ds-gsd" title="Galactic Standard Date &middot; <?= htmlspecialchars(\BNT\Services\UniverseClock::real()) ?> server time"><span class="gsd-name">Universe Time &middot; </span><?= htmlspecialchars(\BNT\Services\UniverseClock::label()) ?></span>
            <?php endif; ?>
            <?php if ($sideMenu !== null): ?>
            <label class="ds-menu-button" for="ds-menu-toggle">Menu</label>
            <?php endif; ?>
            <?php if ($playerMenu && empty($adminMenu)): ?>
            <div class="ds-chips" aria-label="Your ship">
                <?php if (!empty($ship['character_name'])): ?><span class="ds-chip"><?= htmlspecialchars((string)$ship['character_name']) ?></span><?php endif; ?>
                <?php if (isset($ship['sector'])): ?><span class="ds-chip">Sector <?= (int)$ship['sector'] ?></span><?php endif; ?>
                <?php if (isset($ship['turns'])): ?><span class="ds-chip"><?= number_format((int)$ship['turns']) ?> turns</span><?php endif; ?>
                <?php if (isset($ship['credits'])): ?><span class="ds-chip"><?= number_format((float)$ship['credits']) ?> cr</span><?php endif; ?>
            </div>
            <?php endif; ?>
        </header>
        <div class="ds-body<?= $sideMenu !== null ? ' ds-has-menu' : '' ?><?= !empty($adminMenu) ? ' ds-admin' : '' ?>">
            <?php if ($sideMenu !== null): ?>
            <?php $sideName = !empty($adminMenu) ? 'admin menu' : 'game menu'; ?>
            <input type="checkbox" id="ds-menu-toggle" class="ds-menu-toggle" aria-label="Show the <?= $sideName ?>">
            <nav class="ds-side" aria-label="<?= ucfirst($sideName) ?>">
                <?php $navUnread = empty($adminMenu) ? \BNT\Models\Message::navUnread() : 0; ?>
                <?php if (empty($adminMenu)): ?>
                <form class="ds-search" action="/player/search" method="get" role="search">
                    <input type="text" name="q" aria-label="Search players, planets, sectors and messages" placeholder="Search..." maxlength="50">
                </form>
                <?php endif; ?>
                <?php foreach ($sideMenu as $group => $links): ?>
                <details class="ds-group" open>
                    <summary><?= htmlspecialchars($group) ?></summary>
                    <?php foreach ($links as $href => $label): ?>
                    <?php $here = $href === $sideHere; ?>
                    <?php if ($href === '/messages' && $navUnread > 0): ?>
                    <a href="/messages" class="ds-link nav-unread<?= $here ? ' ds-here' : '' ?>"<?= $here ? ' aria-current="page"' : '' ?> aria-label="Messages, <?= $navUnread ?> unread">Messages<span class="ds-badge" aria-hidden="true"><?= $navUnread > 99 ? '99+' : $navUnread ?></span></a>
                    <?php else: ?>
                    <a href="<?= $href ?>" class="ds-link<?= $here ? ' ds-here' : '' ?>"<?= $here ? ' aria-current="page"' : '' ?>><?= htmlspecialchars($label) ?></a>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </details>
                <?php endforeach; ?>
            </nav>
            <?php endif; ?>
            <main class="ds-main content">
<?= $pageBody ?>
            </main>
        </div>
        <footer class="ds-footer">
<?= $pageFooter ?>
        </footer>
    </div>
</body>
<?php else: ?>
<body>
    <div class="container">
        <?php if (isset($showHeader) && $showHeader): ?>
        <header>
            <h1>BlackNova Traders</h1>
            <?php if (\BNT\Services\UniverseClock::$current !== null): ?>
            <p class="gsd" title="Galactic Standard Date &middot; <?= htmlspecialchars(\BNT\Services\UniverseClock::real()) ?> server time"><span class="gsd-name">Universe Time &middot; </span><?= htmlspecialchars(\BNT\Services\UniverseClock::label()) ?></p>
            <?php endif; ?>
            <?php if (isset($ship)): ?>
            <div class="nav">
                <a href="/main">Main</a>
                <a href="/status">Status</a>
                <a href="/scan">Scan</a>
                <a href="/galaxy">Galaxy</a>
                <a href="/traderoutes">Routes</a>
                <a href="/known-ports">Ports</a>
                <a href="/devices">Devices</a>
                <a href="/combat">Combat</a>
                <a href="/defenses">Defenses</a>
                <a href="/logs">Logs</a>
                <a href="/news">News</a>
                <a href="/events">Events</a>
                <a href="/round">Round</a>
                <a href="/hall-of-fame">Hall of Fame</a>
                <a href="/planets">Planets</a>
                <a href="/teams">Teams</a>
                <?php $navUnread = \BNT\Models\Message::navUnread(); ?>
                <?php if ($navUnread > 0): ?>
                <a href="/messages" class="nav-unread" aria-label="Messages, <?= $navUnread ?> unread" title="<?= $navUnread ?> unread message<?= $navUnread === 1 ? '' : 's' ?>">Messages<span class="nav-badge" aria-hidden="true"><?= $navUnread > 99 ? '99+' : $navUnread ?></span></a>
                <?php else: ?>
                <a href="/messages">Messages</a>
                <?php endif; ?>
                <a href="/upgrades">Upgrades</a>
                <a href="/skills">Skills</a>
                <a href="/missions">Missions</a>
                <a href="/alignment">Alignment</a>
                <a href="/bounties">Bounties</a>
                <a href="/ibank">IGB</a>
                <?php if (\BNT\Services\PageStyle::$lottery): ?>
                <a href="/lottery">Lottery</a>
                <?php endif; ?>
                <a href="/ranking">Rankings</a>
                <a href="/help">Help</a>
                <a href="/logout">Logout</a>
                <form class="nav-search" action="/player/search" method="get" role="search">
                    <input type="text" name="q" aria-label="Search players, planets, sectors and messages" placeholder="Search..." maxlength="50">
                </form>
            </div>
            <?php endif; ?>
        </header>
        <?php endif; ?>

        <div class="content">
<?= $pageBody ?>
        </div>

        <footer>
<?= $pageFooter ?>
        </footer>
    </div>
</body>
<?php endif; ?>
</html>
