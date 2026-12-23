import { afterEach, expect, it, vi } from 'vitest';
import cookChart from './cook-chart.js';

vi.mock('hammerjs', () => ({ default: {} }));
vi.mock('chartjs-plugin-zoom', () => ({ default: {} }));
vi.mock('chart.js/auto', () => ({
    default: class {
        static register() {}

        constructor(canvas, { data, options }) {
            canvas.chart = this;
            this.data = data;
            this.options = options;
            this.update();
        }

        isDatasetVisible() { return true; }
        setDatasetVisibility() {}

        update() {
            this.scales = { x: { min: 0, max: this.data.datasets[0].data.at(-1).x } };
        }

        zoomScale(axis, bounds) {
            this.scales[axis] = bounds;
            this.options.plugins.zoom.zoom.onZoom();
        }

        resetZoom() {
            this.update();
            this.options.plugins.zoom.zoom.onZoomComplete();
        }
    },
}));

afterEach(() => vi.unstubAllGlobals());

it('follows new readings again after resetting a zoomed live chart', () => {
    vi.stubGlobal('window', { matchMedia: () => ({ matches: false }) });
    vi.stubGlobal('document', {
        createElement: () => ({ style: {}, remove() {} }),
        documentElement: { appendChild() {} },
    });
    vi.stubGlobal('getComputedStyle', () => ({ color: 'rgb(0, 0, 0)' }));

    const series = (x) => ({ food: [{ x: 0 }, { x }], bbq: [] });
    const component = cookChart(series(1200), false, true);
    const canvas = { addEventListener() {} };
    component.$refs = { canvas };
    component.renderChart();

    canvas.chart.zoomScale('x', { min: 300, max: 900 });
    component.refreshChart(series(1500));
    expect(component.isZoomed).toBe(true);
    expect(canvas.chart.scales.x.max).toBe(900);

    component.resetZoom();
    expect(component.isZoomed).toBe(false);
    expect(canvas.chart.scales.x.max).toBe(1500);

    component.refreshChart(series(1800));
    expect(component.isZoomed).toBe(false);
    expect(canvas.chart.scales.x.max).toBe(1800);
});
