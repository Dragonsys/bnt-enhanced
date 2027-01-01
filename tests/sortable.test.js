const test = require('node:test');
const assert = require('node:assert/strict');
const {parseNumber, parseAge, parseDate, detectType, orderRows} = require('../public/assets/js/sortable.js');

const sorted = (raws, type, direction) => orderRows(raws.map((raw, row) => ({row, raw})), type, direction);

test('numbers are read as players write them', () => {
    assert.equal(parseNumber('1,234,567'), 1234567);
    assert.equal(parseNumber('$5'), 5);
    assert.equal(parseNumber('12%'), 12);
    assert.equal(parseNumber('-3'), -3);
    assert.equal(parseNumber('+7'), 7);
    assert.equal(parseNumber('450 cr'), 450);
    assert.equal(parseNumber('0.0125'), 0.0125);
    assert.equal(parseNumber('Selling costs 450 cr'), null);
    assert.equal(parseNumber('-'), null);
    assert.equal(parseNumber(''), null);
});

test('ages become seconds', () => {
    assert.equal(parseAge('just now'), 0);
    assert.equal(parseAge('14m ago'), 840);
    assert.equal(parseAge('3h ago'), 10800);
    assert.equal(parseAge('2d ago'), 172800);
    assert.equal(parseAge('2 mo ago'), 5184000);
    assert.equal(parseAge('sometime'), null);
});

test('dates are ISO-style or spelled out, and nothing else', () => {
    assert.equal(parseDate('2027-01-05 14:30') - parseDate('2027-01-05 14:00'), 30 * 60 * 1000);
    assert.ok(parseDate('2027-01-06') > parseDate('2027-01-05'));
    assert.ok(parseDate('Jan 5, 2027 3:45 PM') > parseDate('Jan 5, 2027 3:15 PM'));
    assert.equal(parseDate('Sector 5'), null);
    assert.equal(parseDate('12'), null);
});

test('a column is typed by every filled cell, and blanks do not spoil it', () => {
    assert.equal(detectType(['1,000', '25', '-']), 'number');
    assert.equal(detectType(['14m ago', 'just now', 'never']), 'age');
    assert.equal(detectType(['2027-01-05 14:30', 'Never']), 'date');
    assert.equal(detectType(['Alpha', '12']), 'text');
    assert.equal(detectType(['-', '']), 'text');
});

test('numbers sort by value, not as text', () => {
    assert.deepEqual(sorted(['9', '10', '1,000', '2'], 'number', 1), [3, 0, 1, 2]);
    assert.deepEqual(sorted(['9', '10', '1,000', '2'], 'number', -1), [2, 1, 0, 3]);
});

test('empty cells go last whichever way the column runs', () => {
    assert.deepEqual(sorted(['5', '-', '7', ''], 'number', 1), [0, 2, 1, 3]);
    assert.deepEqual(sorted(['5', '-', '7', ''], 'number', -1), [2, 0, 1, 3]);
});

test('ages sort from the newest to the oldest', () => {
    assert.deepEqual(sorted(['3h ago', '14m ago', 'just now', '2d ago'], 'age', 1), [2, 1, 0, 3]);
});

test('dates sort by time', () => {
    assert.deepEqual(sorted(['2027-01-05 09:00', '2026-12-31 23:59', '2027-01-05 08:00'], 'date', 1), [1, 2, 0]);
});

test('text sorts by locale and equal values keep their order', () => {
    assert.deepEqual(sorted(['beta', 'Alpha', 'beta', 'alpha'], 'text', 1), [1, 3, 0, 2]);
    assert.deepEqual(sorted(['beta', 'Alpha', 'beta', 'alpha'], 'text', -1), [0, 2, 1, 3]);
    assert.deepEqual(sorted(['item 10', 'item 9'], 'text', 1), [1, 0]);
});
