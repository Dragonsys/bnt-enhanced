<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\News;
use BNT\Models\Ship;
use BNT\Services\GameRules;
use BNT\Services\NewsFront;

class NewsController
{
    private ?GameRules $rules = null;

    public function __construct(private News $news, private Ship $ships, private Session $session) {}

    /** The running round gives the paper's strip its game date. */
    public function setGameRules(GameRules $rules): void
    {
        $this->rules = $rules;
    }

    /**
     * Galactic News is public, like the rankings: it lists published stories only, and nothing on it depends on who
     * is reading. A signed-in player also gets the game menu; a visitor gets links to the front page instead.
     * One paper is one day's news: today's by default, an earlier day with ?day=N (days back, validated and capped).
     */
    public function index(): void
    {
        $ship = null;
        if ($this->session->isLoggedIn() && ($id = $this->session->getUserId())) {
            $ship = $this->ships->find($id) ?: null;
        }
        $source = in_array($_GET['source'] ?? '', ['journalist', 'system'], true) ? $_GET['source'] : null;
        $category = isset(News::CATEGORIES[$_GET['type'] ?? '']) ? $_GET['type'] : null;
        $dayOffset = NewsFront::day($_GET['day'] ?? null);
        $day = $this->news->day($dayOffset);
        $items = $this->news->forDay($day, $source, $category);
        $paper = NewsFront::paper($items);
        $columns = NewsFront::columns($paper['sections']);
        // The links skip days without news: "Previous news" is the nearest older day that has some, "Newer news" the
        // nearest newer one, or today when there is none.
        $older = $this->news->neighbour($day, true, $source, $category);
        $newer = $dayOffset > 0 ? ($this->news->neighbour($day, false, $source, $category) ?? 0) : null;
        $current = NewsFront::filterKey($source, $category);
        $dateLine = NewsFront::dateLine($day, $paper['total']);
        $edition = NewsFront::edition($dayOffset);
        $roundLine = NewsFront::roundLine($this->runningRound(), $day);
        $session = $this->session;
        include __DIR__ . '/../Views/news.php';
    }

    /** The round that is running, for the strip: null between rounds, after the last one ended, or without rules. */
    private function runningRound(): ?array
    {
        $round = $this->rules?->summary();
        if (!$round || $round['round_id'] === null || $round['over']) {
            return null;
        }
        return ['id' => $round['round_id'], 'label' => $round['label'], 'started' => $round['started_at']];
    }
}
