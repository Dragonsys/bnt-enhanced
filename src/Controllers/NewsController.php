<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\News;
use BNT\Models\Ship;

class NewsController
{
    public function __construct(private News $news, private Ship $ships, private Session $session) {}

    /**
     * Galactic News is public, like the rankings: it lists published stories only, and nothing on it depends on who
     * is reading. A signed-in player also gets the game menu; a visitor gets links to the front page instead.
     */
    public function index(): void
    {
        $ship = null;
        if ($this->session->isLoggedIn() && ($id = $this->session->getUserId())) {
            $ship = $this->ships->find($id) ?: null;
        }
        $source = in_array($_GET['source'] ?? '', ['journalist', 'system'], true) ? $_GET['source'] : null;
        $category = isset(News::CATEGORIES[$_GET['type'] ?? '']) ? $_GET['type'] : null;
        $items = $this->news->recent(100, $source, $category);
        $session = $this->session;
        include __DIR__ . '/../Views/news.php';
    }
}
