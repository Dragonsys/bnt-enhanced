-- Admin -> Performance: requests per hour and route (count, errors, slow ones, time and memory).
CREATE TABLE IF NOT EXISTS request_metrics (
    bucket TIMESTAMP NOT NULL,          -- the hour (date_trunc)
    method VARCHAR(8) NOT NULL,
    route VARCHAR(200) NOT NULL,        -- the matched route pattern, e.g. /admin/players/:id/edit
    requests INTEGER NOT NULL DEFAULT 0,
    errors INTEGER NOT NULL DEFAULT 0,  -- HTTP 500 and up
    slow INTEGER NOT NULL DEFAULT 0,    -- slower than metrics.slow_ms
    total_ms DOUBLE PRECISION NOT NULL DEFAULT 0,
    max_ms DOUBLE PRECISION NOT NULL DEFAULT 0,
    max_memory BIGINT NOT NULL DEFAULT 0, -- peak memory of one request, bytes
    PRIMARY KEY (bucket, method, route)
);
