-- Damaged ship components (issue #140): the levels a component has lost until it is repaired at a starbase or on its
-- captain's own planet. A component's working level is its upgrade level minus its damage, never below 0.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_component_damage.sql
-- Safe to re-run. Until it is applied nothing is damaged and every component works at its upgrade level.
CREATE TABLE IF NOT EXISTS ship_component_damage (
  ship_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  component  TEXT NOT NULL CHECK (component IN ('hull', 'engines', 'power', 'computer', 'sensors', 'beams', 'torp_launchers', 'shields', 'armor', 'cloak')),
  levels     INTEGER NOT NULL CHECK (levels > 0),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (ship_id, component)
);

COMMENT ON TABLE ship_component_damage IS 'Levels each damaged ship component has lost until repaired (starbase repair, or slowly on its captain''s own planet); no row = undamaged';
COMMENT ON COLUMN ship_component_damage.updated_at IS 'When the component was last damaged or repaired: the own-planet repair takes one level back per repairs.planet_component_hours after this';
