import test from 'node:test';
import assert from 'node:assert/strict';
import {
    orderedTableBlocks, spansFullRow, moveTo, toggleOrdered, canonicalBlockOrder,
} from '../frontend/src/utils/dashboardLayout.js';

// Dashboard settings: the user's order of blocks and columns, and the grid
// rule that leaves no hole next to an odd table.

test('tables follow the saved order, without the link-checks strip', () => {
    assert.deepEqual(orderedTableBlocks(['sources', 'link_checks', 'campaigns']), ['sources', 'campaigns']);
    assert.deepEqual(orderedTableBlocks(undefined), ['campaigns', 'offers', 'landings', 'sources', 'countries']);
    assert.deepEqual(orderedTableBlocks([]), []);
    assert.deepEqual(orderedTableBlocks(['offers', 'offers', 'bogus']), ['offers']);
});

test('an odd last table takes the whole row', () => {
    assert.equal(spansFullRow(1, 0), true);
    assert.equal(spansFullRow(2, 1), false);
    assert.deepEqual([0, 1, 2].map(i => spansFullRow(3, i)), [false, false, true]);
    assert.deepEqual([0, 1, 2, 3].map(i => spansFullRow(4, i)), [false, false, false, false]);
});

test('moving an item keeps the others in order', () => {
    assert.deepEqual(moveTo(['a', 'b', 'c', 'd'], 'a', 2), ['b', 'c', 'a', 'd']);
    assert.deepEqual(moveTo(['a', 'b', 'c', 'd'], 'd', 0), ['d', 'a', 'b', 'c']);
    assert.deepEqual(moveTo(['a', 'b'], 'a', 9), ['b', 'a']);
    const same = ['a', 'b'];
    assert.equal(moveTo(same, 'a', 0), same);
    assert.equal(moveTo(same, 'x', 1), same);
});

test('a ticked item joins the end; the minimum stays ticked', () => {
    assert.deepEqual(toggleOrdered(['b', 'a'], 'c'), ['b', 'a', 'c']);
    assert.deepEqual(toggleOrdered(['b', 'a'], 'b'), ['a']);
    assert.deepEqual(toggleOrdered(['a'], 'a', 1), ['a']);
});

test('a list saved in tick order starts from the old on-screen order', () => {
    assert.deepEqual(canonicalBlockOrder(['link_checks', 'sources', 'campaigns']), ['campaigns', 'sources', 'link_checks']);
    assert.deepEqual(canonicalBlockOrder(null), ['campaigns', 'offers', 'landings', 'sources', 'countries', 'link_checks']);
});
