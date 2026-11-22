import { chart } from '@dboxjs/core';

/**
 * Whether the dbox build is the restyled one (dboxjs/core#75), which has
 * legendScrollHint(). With dbox 0.1.9 Vpress keeps today's behaviour in full:
 * a partial switch (a fitted axis without notes on it, labels off with no
 * line names) would be worse than either. The editor also hides settings
 * that only the restyled build honours.
 */
export const DBOX_EDITORIAL = (() => {
  try {
    const probe = chart({ size: { width: 0, height: 0, margin: { top: 0, right: 0, bottom: 0, left: 0 } } });
    return typeof probe.legendScrollHint === 'function';
  } catch (e) {
    return false;
  }
})();
