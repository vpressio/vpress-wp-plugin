import { rollup } from 'd3';

/**
 * One reduced value per group, in the order each group's key first appears.
 *
 * Stands in for d3 v5's
 *   nest().key(key).rollup(reduce).entries(data).map((entry) => entry.value)
 * which d3 v6 removed with d3-collection. nest compared keys as strings
 * (1 and '1' were one group, so were undefined and 'undefined'); d3's
 * rollup compares them as values, so the key is passed through String() to
 * group rows exactly as the chart did before.
 *
 * @param {Array} data Rows to group.
 * @param {(leaves: Array) => *} reduce Reduces one group's rows to a value.
 * @param {(row: *) => *} key Group key of a row.
 * @returns {Array} The reduced values, one per group.
 */
export function rollupValues(data, reduce, key) {
  return Array.from(rollup(data, reduce, (row) => String(key(row))).values());
}
