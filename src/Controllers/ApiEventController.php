<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;
use BNT\Services\EventService;

/** Galactic events over REST. */
class ApiEventController extends ApiBaseController
{
    public function __construct(
        private EventService $events,
        ApiMiddleware $middleware
    ) {
        $this->middleware = $middleware;
    }

    /** GET /game/events  - the server-wide event in effect (or null), recent events and the kinds that exist */
    public function index(): void
    {
        $this->requireAuth();
        $enabled = $this->events->enabled();
        ApiResponse::success([
            'enabled' => $enabled,
            'active' => $this->events->active(),
            'recent' => $enabled ? $this->events->recent(30) : [],
            'kinds' => $this->events->catalogue(),
        ]);
    }
}
