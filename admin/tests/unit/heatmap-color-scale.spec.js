import { describe, it, expect, beforeEach, vi } from 'vitest';
import { setActivePinia, createPinia } from 'pinia';
import { mount } from '@vue/test-utils';
import { createVuetify } from 'vuetify';
import * as components from 'vuetify/components';
import * as directives from 'vuetify/directives';

vi.mock('../../src/utils/axios.js', () => ({
  default: {
    dataset: { data: vi.fn().mockResolvedValue({ data: { data: [] } }) },
    chart: { create: vi.fn(), update: vi.fn(), query: vi.fn().mockResolvedValue({ data: { data: [] } }) }
  }
}));

import VpressChartContainer from '../../src/components/vpress-chart-container.vue';
import VpressConfigColorScale from '../../src/components/vpress-config-color-scale.vue';
import ChartPreset from '../../src/presets/Chart.js';
import { useEditorStore } from '../../src/store/editor.js';
import { useWorkspaceStore } from '../../src/store/workspace.js';

/**
 * G10: how a heatmap maps values to colour is the author's choice. A
 * continuous scale is the default; a diverging one centres on a value the
 * author sets (0 for anomalies, 50 for a split); rank classes stay
 * available. Needs the restyled dbox (dboxjs/core#75); dbox 0.1.9 keeps its
 * rank classes whatever is chosen.
 */

const { methods } = VpressChartContainer;
const PALETTE = ['#d7191c', '#fdae61', '#ffffbf', '#abd9e9', '#2c7bb6'];

function fakeVm(chartConfig, overrides = {}) {
  const vm = {
    chartConfig: {
      chart: 'heatmap',
      xAxis: { slug: 'decade' },
      yAxis: { slug: 'yr' },
      collapseBy: { slug: 'anomaly' },
      labels: false,
      colors: PALETTE,
      ...chartConfig
    },
    legendDisplay: { title: '°C' },
    groupByOptions: [],
    editorialDbox: true,
    ...overrides
  };
  Object.entries(methods).forEach(([name, fn]) => {
    vm[name] = fn.bind(vm);
  });
  return vm;
}

/** A stand-in for dbox's heatmap layer that records what Vpress asks of it. */
function fakeLayer() {
  const calls = {};
  const layer = new Proxy(
    {},
    {
      get(_, name) {
        return (...args) => {
          calls[name] = args;
          return layer;
        };
      }
    }
  );
  return { layer, calls };
}

describe('heatmapColorScale()', () => {
  it('is continuous over the chart\'s colours when nothing was chosen', () => {
    expect(fakeVm({}).heatmapColorScale()).toEqual({ type: 'sequential', midpoint: 0, colors: PALETTE });
  });

  it('keeps a diverging choice and reads its midpoint as a number', () => {
    const scale = fakeVm({ colorScale: { type: 'diverging', midpoint: '0.5' } }).heatmapColorScale();
    expect(scale.type).toBe('diverging');
    expect(scale.midpoint).toBe(0.5);
  });

  it('falls back to continuous for a type it does not know', () => {
    expect(fakeVm({ colorScale: { type: 'rainbow' } }).heatmapColorScale().type).toBe('sequential');
  });

  it('falls back to a midpoint of 0 when the saved one is not a number', () => {
    expect(fakeVm({ colorScale: { type: 'diverging', midpoint: 'abc' } }).heatmapColorScale().midpoint).toBe(0);
  });

  it('reverses the colours on request without touching the saved palette', () => {
    const vm = fakeVm({ colorScale: { type: 'diverging', midpoint: 0, reverse: true } });
    expect(vm.heatmapColorScale().colors).toEqual([...PALETTE].reverse());
    expect(vm.chartConfig.colors).toEqual(PALETTE);
  });
});

describe('drawHeatmap()', () => {
  it('hands the restyled dbox the scale, its midpoint and the colours', () => {
    const { layer, calls } = fakeLayer();
    const vm = fakeVm({ colorScale: { type: 'diverging', midpoint: 0, reverse: true } });
    vm.chart = { layer: () => layer };
    vm.drawHeatmap();
    expect(calls.colorScale).toEqual(['diverging', { midpoint: 0 }]);
    expect(calls.colors).toEqual([[...PALETTE].reverse()]);
  });

  it('with dbox 0.1.9 keeps its rank classes from the first five colours', () => {
    const { layer, calls } = fakeLayer();
    const vm = fakeVm({ colorScale: { type: 'diverging', midpoint: 0 } }, { editorialDbox: false });
    vm.chart = { layer: () => layer };
    vm.drawHeatmap();
    expect(calls.colorScale).toBeUndefined();
    expect(calls.borderRadius).toEqual([2]);
    expect(calls.colors).toEqual([PALETTE.slice(0, 5)]);
  });
});

describe('the saved chart', () => {
  it('carries a colour-scale setting, continuous by default', () => {
    expect(ChartPreset.colorScale).toEqual({ type: 'sequential', midpoint: 0, reverse: false });
  });
});

describe('the "Escala de color" panel', () => {
  let pinia;
  beforeEach(() => {
    pinia = createPinia();
    setActivePinia(pinia);
  });

  async function editorWith(values) {
    const workspace = useWorkspaceStore();
    const dataset = await workspace.ADD_DATASET({
      id: 1, name: 'Temperaturas', slug: 'temps', description: '', owner_id: 1,
      permissions: 'public', source: 'csv', tag: '', rows: 0, size: 0
    });
    workspace.UPDATE_ACTIVE_DATASET(dataset.slug);
    const editor = useEditorStore();
    editor.LOAD_VIZZES({ vizValues: [] });
    editor.UPDATE_VIZ({ values: { ...editor.chart, ...values } });
    return editor;
  }

  function mountPanel() {
    return mount(VpressConfigColorScale, {
      global: { plugins: [pinia, createVuetify({ components, directives })] }
    });
  }

  it('saves a diverging scale with the midpoint the author types', async () => {
    const editor = await editorWith({ chart: 'heatmap' });
    const wrapper = mountPanel();
    await wrapper.find('[data-scale="diverging"] input[type="radio"]').setChecked();
    await wrapper.find('input[name="midpoint"]').setValue('15');
    await wrapper.find('input[name="midpoint"]').trigger('change');
    await new Promise((r) => setTimeout(r, 0));
    expect(editor.viz.getValues().colorScale).toEqual({ type: 'diverging', midpoint: 15, reverse: false });
  });

  it('asks for a midpoint only on a diverging scale', async () => {
    await editorWith({ chart: 'heatmap', colorScale: { type: 'sequential', midpoint: 0, reverse: false } });
    const wrapper = mountPanel();
    expect(wrapper.find('input[name="midpoint"]').exists()).toBe(false);
  });
});
