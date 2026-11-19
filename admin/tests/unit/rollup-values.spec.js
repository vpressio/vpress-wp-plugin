import { describe, it, expect } from 'vitest';
import { rollupValues } from '../../src/utils/rollupValues.js';

// The expected values are what d3 v5's nest().key().rollup().entries()
// returned for the same rows, recorded before the d3 7 update.
describe('rollupValues (the d3 nest replacement)', () => {
  const values = (leaves) => leaves.map((row) => row.v);

  it('keeps groups in the order their key first appears', () => {
    const rows = [
      { k: 'b', v: 1 },
      { k: 'a', v: 2 },
      { k: 'b', v: 3 },
      { k: 'c', v: 4 }
    ];
    expect(rollupValues(rows, values, (row) => row.k)).toEqual([[1, 3], [2], [4]]);
  });

  it('compares keys as strings, as nest did', () => {
    const rows = [
      { k: 1, v: 1 },
      { k: '1', v: 2 },
      { k: undefined, v: 3 },
      { k: 'undefined', v: 4 },
      { k: null, v: 5 }
    ];
    expect(rollupValues(rows, values, (row) => row.k)).toEqual([[1, 2], [3, 4], [5]]);
  });

  it('returns an empty array for no rows', () => {
    expect(rollupValues([], (leaves) => leaves.length, (row) => row.k)).toEqual([]);
  });
});
