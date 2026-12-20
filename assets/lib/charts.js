import * as echarts from 'echarts/dist/echarts.esm.min.js';

export const colors = {
    ink: '#14213d',
    inkSoft: '#4a5874',
    faint: '#7b879c',
    rule: '#c7d0da',
    ruleSoft: '#dde3ea',
    buy: '#2343d0',
    sell: '#b03f2c',
    up: '#13795b',
    down: '#c23a2b',
    violet: '#8a5cd0',
};

const font = { fontFamily: 'Archivo, system-ui, sans-serif', fontSize: 11, color: colors.inkSoft };

export function base(extra = {}) {
    return {
        animation: false,
        textStyle: font,
        grid: { left: 52, right: 52, top: 28, bottom: 30, containLabel: false },
        tooltip: { trigger: 'axis', textStyle: { ...font, color: colors.ink }, borderColor: colors.rule, backgroundColor: '#f6f8fa' },
        legend: { top: 0, left: 0, textStyle: font, itemWidth: 18, itemHeight: 8, icon: 'roundRect' },
        ...extra,
    };
}

export function valueAxis(extra = {}) {
    return {
        type: 'value',
        scale: true,
        axisLine: { show: false },
        axisTick: { show: false },
        splitLine: { lineStyle: { color: colors.ruleSoft } },
        axisLabel: font,
        ...extra,
    };
}

/** An ECharts instance that follows the size of its element, also when it starts hidden. */
export function mount(element) {
    const chart = echarts.init(element, null, { renderer: 'canvas' });
    const observer = new ResizeObserver(() => chart.resize());
    observer.observe(element);

    return {
        chart,
        dispose() {
            observer.disconnect();
            chart.dispose();
        },
    };
}

export function payoffOption(curve, title = '') {
    const series = [];
    const pairs = (values) => curve.spots.map((spot, i) => [spot, values[i]]);
    if (curve.expiry) {
        series.push({ name: `At expiry ${curve.expiryDate}`, type: 'line', data: pairs(curve.expiry), showSymbol: false, lineStyle: { width: 2.5, color: colors.ink }, itemStyle: { color: colors.ink },
            areaStyle: { origin: 0, color: 'rgba(20,33,61,0.06)' } });
    }
    series.push({ name: 'Today', type: 'line', data: pairs(curve.today), showSymbol: false, lineStyle: { width: 1.5, color: colors.buy }, itemStyle: { color: colors.buy } });
    if (curve.forward) {
        series.push({ name: curve.forwardDate, type: 'line', data: pairs(curve.forward), showSymbol: false, lineStyle: { width: 1.5, type: 'dashed', color: colors.violet }, itemStyle: { color: colors.violet } });
    }
    series[0].markLine = {
        symbol: 'none', silent: true, label: { show: false },
        data: [
            { yAxis: 0, lineStyle: { color: colors.faint, type: 'solid', width: 1 } },
            { xAxis: curve.spot, lineStyle: { color: colors.sell, type: 'dotted', width: 1 } },
        ],
    };

    return base({
        title: title ? { text: title } : undefined,
        grid: { left: 58, right: 16, top: 30, bottom: 26 },
        tooltip: {
            trigger: 'axis',
            valueFormatter: (v) => (v < 0 ? '\u2212$' : '$') + Math.abs(v).toLocaleString('en-US', { maximumFractionDigits: 0 }),
        },
        xAxis: valueAxis({ min: curve.spots[0], max: curve.spots[curve.spots.length - 1], splitLine: { show: false }, axisLabel: { ...font, showMinLabel: false, showMaxLabel: false, formatter: (v) => v.toFixed(0) } }),
        yAxis: valueAxis({ scale: false, axisLabel: { ...font, formatter: (v) => (Math.abs(v) >= 1000 ? (v / 1000).toFixed(1) + 'k' : v.toFixed(0)) } }),
        series,
    });
}
