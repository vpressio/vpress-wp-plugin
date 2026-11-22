import { describe, it, expect } from 'vitest';
import VpressChartContainer from '../../src/components/vpress-chart-container.vue';

/**
 * What Vpress asks of dbox now that dbox's own defaults are the look
 * (dboxjs/core#75): which charts get a legend, where lines are labelled, and
 * which value axes start at zero.
 */

const { methods } = VpressChartContainer;

const base = {
  chart: 'timeline',
  labels: false,
  xAxis: { title: 'Year', type: 'date', slug: 'date' },
  yAxis: { title: 'Age', type: 'linear', slug: 'age', func: 'avg' },
  groupBy: { title: 'Chamber', type: 'ordinal', slug: 'chamber' }
};

function fakeVm(overrides = {}) {
  const vm = {
    chartConfig: base,
    groupByOptions: ['Senate', 'House'],
    iframe: true,
    editorialDbox: true,
    data: [{ age: 48.4 }, { age: 65.3 }],
    ...overrides
  };
  Object.entries(methods).forEach(([name, fn]) => {
    vm[name] = fn.bind(vm);
  });
  return vm;
}

describe('with dbox 0.1.9', () => {
  it('keeps today\'s labels, legend and zero-based axes, which that build needs', () => {
    const vm = fakeVm({ editorialDbox: false });
    expect(vm.labelsOn()).toBe(true);
    expect(vm.publicLegend()).toBe(true);
    expect(vm.currentMinZero(base.yAxis)).toBe(true);
  });
});

describe('the legend on a published chart', () => {
  it('is left out for a single series: the title already names it', () => {
    expect(fakeVm({ groupByOptions: [] }).publicLegend()).toBe(false);
    expect(fakeVm({ chartConfig: { ...base, chart: 'bars' }, groupByOptions: ['Total'] }).publicLegend()).toBe(false);
  });

  it('is left out for up to four lines, which are named at their ends', () => {
    expect(fakeVm().publicLegend()).toBe(false);
    expect(fakeVm({ groupByOptions: ['a', 'b', 'c', 'd'] }).publicLegend()).toBe(false);
    expect(fakeVm({ groupByOptions: ['a', 'b', 'c', 'd', 'e'] }).publicLegend()).toBe(true);
  });

  it('is kept for grouped or stacked bars, where colour is the only key', () => {
    expect(fakeVm({ chartConfig: { ...base, chart: 'bars' }, groupByOptions: ['Web', 'Directo'] }).publicLegend()).toBe(true);
  });

  it('keeps its checkboxes in the editor, where they filter series while authoring', () => {
    expect(fakeVm({ iframe: false }).publicLegend()).toBe(true);
  });
});

describe('value labels', () => {
  it('follow the author alone: more than one series no longer forces them (G17)', () => {
    expect(fakeVm().labelsOn()).toBe(false);
    expect(fakeVm({ chartConfig: { ...base, labels: true } }).labelsOn()).toBe(true);
  });
});

describe('line labels', () => {
  it('name each line at its end, unless the author asked for every value', () => {
    expect(fakeVm().timelineLabels()).toBe('last');
    expect(fakeVm({ chartConfig: { ...base, labels: true } }).timelineLabels()).toBe('all');
  });

  it('give way to the checkbox legend in the editor, where both would share the right margin', () => {
    expect(fakeVm({ iframe: false }).timelineLabels()).toBe('none');
    expect(fakeVm({ iframe: false, chartConfig: { ...base, labels: true } }).timelineLabels()).toBe('all');
  });
});

describe('value axes', () => {
  it('start at zero for bars, whose length is the value', () => {
    expect(fakeVm({ chartConfig: { ...base, chart: 'bars' } }).currentMinZero(base.yAxis)).toBe(true);
  });

  it('fit the data for lines and scatters', () => {
    expect(fakeVm().currentMinZero(base.yAxis)).toBe(false);
    expect(fakeVm({ chartConfig: { ...base, chart: 'scatter' } }).currentMinZero(base.yAxis)).toBe(false);
  });
});

describe('notes on an axis that fits the data', () => {
  const notes = [
    { id: 'lows', type: 'text', x: '1983-01-03', y: 44, label: 'Lows' },
    { id: 'senate', type: 'line', axis: 'y', value: 60, label: 'Senate' },
    { id: 'since', type: 'range', axis: 'x', from: '2001-01-03', to: '2023-01-03' },
    { id: 'band', type: 'range', axis: 'y', from: 30, to: 35 },
    { id: 'low', type: 'point', x: '1981-01-03', y: 51.7 }
  ];

  it('keep the value axis wide enough to show each note where its author put it', () => {
    const vm = fakeVm({ chartConfig: { ...base, annotations: notes } });
    expect(vm.axisIncludes('y').sort((a, b) => a - b)).toEqual([30, 35, 44, 60]);
  });

  it('leave out point notes: a point marks data, and one off the data belongs to another view', () => {
    // R04: "Colombia: 85.9 in 1991" marks the step that adds Colombia; on the
    // Mexico-and-world chart it would stretch the axis to 90.
    const colombia = { id: 'co', type: 'point', x: '1991-01-01', y: 85.9 };
    expect(fakeVm({ chartConfig: { ...base, annotations: [colombia] } }).axisIncludes('y')).toEqual([]);
  });

  it('leave out notes kept off the chart page', () => {
    const storyOnly = { id: 's', type: 'text', x: '1950-01-01', y: 12, storyOnly: true };
    expect(fakeVm({ chartConfig: { ...base, annotations: [storyOnly] } }).axisIncludes('y')).toEqual([]);
  });

  it('leave a date or category axis alone', () => {
    expect(fakeVm({ chartConfig: { ...base, annotations: notes } }).axisIncludes('x')).toEqual([]);
  });

  it('count a scatter note on both value axes', () => {
    const scatter = {
      ...base,
      chart: 'scatter',
      xAxis: { title: 'GDP', type: 'linear', slug: 'gdp' },
      annotations: [{ id: 'lo', type: 'text', x: '2000', y: '12' }, { id: 'v', type: 'line', axis: 'x', value: 40000 }]
    };
    expect(fakeVm({ chartConfig: scatter }).axisIncludes('x')).toEqual([2000, 40000]);
    expect(fakeVm({ chartConfig: scatter }).axisIncludes('y')).toEqual([12]);
  });

  it('are nothing to include on a chart without notes', () => {
    expect(fakeVm().axisIncludes('y')).toEqual([]);
  });
});

describe('dbox 0.1.9 workarounds', () => {
  function twoCharts() {
    document.body.innerHTML =
      '<div id="a"><svg><g class="x axis"><g class="tick"><text>1990</text></g></g><text class="dbox-label">1</text></svg></div>' +
      '<div id="b"><svg><g class="x axis"><g class="tick"><text>2000</text></g></g><text class="dbox-label">2</text></svg></div>';
  }

  it('touch only their own chart, not every chart on the page', () => {
    twoCharts();
    const vm = fakeVm({ editorialDbox: false, id: 'a', chartConfig: { ...base, chart: 'heatmap' } });
    vm.legacyDomTweaks();
    expect(document.querySelector('#a .dbox-label').style.fill).toBe('white');
    expect(document.querySelector('#b .dbox-label').style.fill).toBe('');
  });

  it('shift only their own timeline\'s ticks', () => {
    twoCharts();
    const vm = fakeVm({ editorialDbox: false, id: 'a' });
    vm.legacyDomTweaks();
    expect(document.querySelector('#a .tick text').getAttribute('dy')).toBe('20');
    expect(document.querySelector('#b .tick text').getAttribute('dy')).toBeNull();
  });

  it('do nothing with the restyled dbox, which draws these itself', () => {
    twoCharts();
    const vm = fakeVm({ editorialDbox: true, id: 'a', chartConfig: { ...base, chart: 'heatmap' } });
    vm.legacyDomTweaks();
    expect(document.querySelector('#a .dbox-label').style.fill).toBe('');
    expect(document.querySelector('#a .tick text').getAttribute('dy')).toBeNull();
  });
});
