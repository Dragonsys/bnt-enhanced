<?php

declare(strict_types=1);

namespace BNT\Core;

/**
 * The game's timed tasks, in one place for both ways of running them: page loads (public/index.php) and the cron
 * runner (bin/scheduler.php). Also decides whether a page load should run them, see runOnPageLoad().
 */
final class GameSchedule
{
    /** npc_settings key the cron runner stamps after every run. */
    public const CRON_KEY = 'scheduler.cron_last_run';

    /**
     * @param array $services what Services::create() returned
     * @param bool $fromCron true for webcron and bin/scheduler.php: they also run the LLM worker (llm_worker), which page
     *                       loads never do because each run spends up to npc.webcron_seconds on model calls
     */
    public static function build(Database $db, array $config, array $services, bool $fromCron = false): Scheduler
    {
        $config = $services['config'] ?? $config;   // with the admin's changes from /admin/settings
        $scheduler = new Scheduler($db, $config);
        $tasks = new SchedulerTasks($db, $config);
        $tasks->setEvents($services['eventService']);
        if (isset($services['ironmanService'])) {
            $tasks->setIronman($services['ironmanService']);
        }
        if (isset($services['salvageService'])) {
            $tasks->setSalvage($services['salvageService']);
        }
        if (isset($services['pressService'])) {
            $tasks->setPress($services['pressService']);
        }
        if (isset($services['shipClassCaps'])) {
            $tasks->setClassCaps($services['shipClassCaps']);
        }
        $npc = $services['npcTasks'];
        $content = $services['contentTasks'];
        $milestones = $services['milestoneService'];

        $scheduler->registerTask('turn_generation', [$tasks, 'generateTurns'], 2);
        if (isset($services['turnCap'])) {
            $scheduler->registerTask('turns_full_reminder', [$services['turnCap'], 'remind'], 2);
        }
        if (isset($services['alertEmail'])) {
            $scheduler->registerTask('alert_email', [$services['alertEmail'], 'send'], 2);   // emails the alerts a captain missed while away (issue #317)
        }
        $scheduler->registerTask('port_production', [$tasks, 'portProduction'], 2);
        $scheduler->registerTask('planet_production', [$tasks, 'planetProduction'], $config['scheduler']['planets']);
        $scheduler->registerTask('igb_interest', [$tasks, 'igbInterest'], 2);
        $scheduler->registerTask('ranking_update', [$tasks, 'updateRankings'], 30);
        $scheduler->registerTask('news_generation', [$tasks, 'generateNews'], $config['scheduler']['news']);
        $scheduler->registerTask('fighter_degradation', [$tasks, 'degradeFighters'], 6);
        $scheduler->registerTask('tow_large_ships', [$tasks, 'towLargeShips'], 2);
        if (isset($services['repairService'])) {
            $scheduler->registerTask('planet_repair', [$services['repairService'], 'planetTick'], 2);   // ships at their own planets repair (issue #140)
        }
        $scheduler->registerTask('cleanup', [$tasks, 'cleanup'], 60);
        if (isset($services['performanceMetrics'])) {
            $scheduler->registerTask('metrics_prune', [$services['performanceMetrics'], 'prune'], 1440);
        }
        // Automatic backups (Admin -> Backups), every backup.auto_hours (0 = off); they go on after the round is over.
        $autoHours = (int)($config['backup']['auto_hours'] ?? 24);
        if (isset($services['backupService']) && $autoHours > 0) {
            $scheduler->registerTask('backup', [$services['backupService'], 'autoBackup'], $autoHours * 60);
        }
        // Once a day, ask GitHub for the latest release (Admin -> Dashboard shows a notice when it is newer).
        if (isset($services['updateCheck'])) {
            $scheduler->registerTask('update_check', [$services['updateCheck'], 'run'], 1440);
        }
        $scheduler->registerTask('npc_population', [$npc, 'population'], 10);
        $scheduler->registerTask('npc_scripted_tick', [$npc, 'scriptedTick'], 2);
        $scheduler->registerTask('police_dispatch', [$npc, 'policeDispatch'], 2);
        $scheduler->registerTask('alignment_drift', [$npc, 'alignmentDrift'], 1440);
        if ($fromCron && isset($services['npcService'], $services['pressService'])) {
            $llm = new \BNT\NpcAgent\LlmWorkerTask($db, $config, $services['npcService'], $services['pressService']);
            $scheduler->registerTask('llm_worker', [$llm, 'run'], 1);
        }
        $scheduler->registerTask('protection_tick', [$content, 'protectionTick'], 10);
        $scheduler->registerTask('news_candidates', [$content, 'newsCandidates'], 30);
        $scheduler->registerTask('rumour_seeds', [$content, 'rumourSeeds'], 60);
        $scheduler->registerTask('random_events', [$services['eventService'], 'tick'], 60);
        if (isset($services['planetIndependence'])) {
            $scheduler->registerTask('planet_independence', [$services['planetIndependence'], 'tick'], 60);   // held when the round is over (not in the list below)
        }
        if (isset($services['lotteryService'])) {
            $scheduler->registerTask('lottery_draw', [$services['lotteryService'], 'drawTask'], 10);   // weekly and mega lottery draws (issue #137)
        }
        $badges = $services['badgeService'] ?? null;
        $scheduler->registerTask('milestone_news', function () use ($milestones, $badges) {
            $backfilled = $badges !== null ? $badges->backfill() : 0;   // badges for what captains had done before the update (issue #267), once
            $r = $milestones->scan();
            $text = $milestones->enabled() ? "Milestones reached {$r['reached']}, announced {$r['announced']}" . ($r['baseline'] ? ' (baseline)' : '') : 'milestones disabled';
            return $text . ($backfilled > 0 ? ", badges backfilled $backfilled" : '');
        }, 30);

        // Game modes: after everything else, see whether the round is won. Once it is over the galaxy stands still:
        // the other tasks are held (their clocks keep moving, so the next round does not get a burst of catch-up).
        if (isset($services['winConditions'])) {
            $win = $services['winConditions'];
            $scheduler->registerTask('round_check', [$win, 'check'], 1);
            if ($win->isOver()) {
                $scheduler->hold(['round_check', 'cleanup', 'metrics_prune', 'backup', 'update_check']);
            }
        }

        return $scheduler;
    }

    /**
     * Should this page load run the scheduler? Always, unless scheduler.run_on_page_load is off; then only while the
     * cron runner has been silent for longer than scheduler.cron_fallback_minutes (0 = never), so a stopped cron job
     * does not freeze the galaxy.
     */
    public static function runOnPageLoad(Database $db, array $config): bool
    {
        if ($config['scheduler']['run_on_page_load'] ?? true) {
            return true;
        }
        $fallback = (int)($config['scheduler']['cron_fallback_minutes'] ?? 10);
        if ($fallback <= 0) {
            return false;
        }
        $age = self::cronAge($db);
        return $age === null || $age > $fallback * 60;
    }

    /** Seconds since the cron runner last ran, or null if it never has. */
    public static function cronAge(Database $db): ?int
    {
        try {
            $row = $db->fetchOne('SELECT EXTRACT(EPOCH FROM now() - updated_at) AS age FROM npc_settings WHERE key = :k', ['k' => self::CRON_KEY]);
        } catch (\Throwable) {
            return null;
        }
        return $row ? max(0, (int)$row['age']) : null;
    }

    public static function markCronRun(Database $db): void
    {
        $db->execute(
            'INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
            ['k' => self::CRON_KEY, 'v' => date('c')]
        );
    }
}
