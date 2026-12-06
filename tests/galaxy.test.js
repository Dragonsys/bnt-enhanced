const test = require('node:test');
const assert = require('node:assert/strict');
const {buildGraph, realspaceJump} = require('../public/assets/js/galaxy.js');

test('preserves directed navigation, isolated sectors, and non-contiguous IDs', () => {
    const graph = buildGraph({sectors: [{id: 2}, {id: 9}, {id: 100}], links: [[2, 9], [9, 777]]});
    assert.deepEqual(graph.outgoing.get(2), [9]);
    assert.deepEqual(graph.outgoing.get(9), []);
    assert.deepEqual(graph.outgoing.get(100), []);
    assert.deepEqual(graph.links, [[2, 9]]);
});

test('empty and single-sector maps have finite coordinates', () => {
    assert.equal(buildGraph({sectors: [], links: []}).nodes.length, 0);
    const node = buildGraph({sectors: [{id: 17}], links: []}).nodes[0];
    assert.equal(node.x, 0);
    assert.equal(node.y, 0);
});

test('5000 sectors produce deterministic bounded positions without modifying input', () => {
    const data = {sectors: Array.from({length: 5000}, (_, i) => ({id: i + 1, name: `Sector ${i + 1}`})), links: []};
    const first = buildGraph(data), second = buildGraph(data);
    assert.deepEqual(first.nodes, second.nodes);
    assert.equal(data.sectors[0].x, undefined);
    for (const node of first.nodes) {
        assert.ok(Number.isFinite(node.x) && Number.isFinite(node.y));
        assert.ok(Math.abs(node.x) <= 1000 && Math.abs(node.y) <= 800);
    }
});

test('sectors with realspace positions are drawn there, scaled to a 1000 radius', () => {
    const graph = buildGraph({sectors: [{id: 1, x: 0, y: 0, z: 0}, {id: 2, x: 250, y: 0, z: 10}, {id: 3, x: 0, y: -500, z: 0}], links: [[1, 2]]});
    assert.deepEqual([graph.byId.get(2).x, graph.byId.get(2).y], [500, 0]);
    assert.deepEqual([graph.byId.get(3).x, graph.byId.get(3).y], [0, -1000]);
    assert.deepEqual(graph.byId.get(2).ly, [250, 0, 10]);
    assert.equal(graph.spanY, 2100);
    // One sector without a position: the whole map stays schematic.
    assert.equal(buildGraph({sectors: [{id: 1, x: 0, y: 0}, {id: 2}], links: []}).spanY, 1700);
});

test('realspace jump cost matches RealspaceService', () => {
    const graph = buildGraph({sectors: [{id: 1, x: 0, y: 0, z: 0}, {id: 2, x: 300, y: 400, z: 0}], links: []});
    const rs = {speed: 10, cost_multiplier: 1, type_multiplier: 1, turns: 100};
    assert.deepEqual(realspaceJump(graph.byId.get(1), graph.byId.get(2), rs), {distance: 500, turns: 50});
    assert.equal(realspaceJump(graph.byId.get(1), graph.byId.get(2), {...rs, speed: 1000}).turns, 1);
    assert.equal(realspaceJump(graph.byId.get(1), graph.byId.get(2), {...rs, type_multiplier: 0.5}).turns, 25);
    assert.equal(realspaceJump(graph.byId.get(1), graph.byId.get(2), null), null);
});
