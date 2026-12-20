import { Controller } from '@hotwired/stimulus';
import { base, colors, mount, valueAxis } from '../lib/charts.js';

const volAxis = (extra = {}) => valueAxis({ axisLabel: { formatter: (v) => (v * 100).toFixed(0) } , ...extra });
const volTooltip = (v) => (v === null || v === undefined ? '–' : (v * 100).toFixed(1));

/* Static charts built from data rendered by the server. */
export default class extends Controller {
    static values = { kind: String, data: Object };

    connect() {
        this.mounted = mount(this.element);
        this.mounted.chart.setOption(this[this.kindValue](this.dataValue));
    }

    disconnect() {
        this.mounted?.dispose();
    }

    price(data) {
        const start = data.gameStart;
        const earnings = data.earnings.map((flag, i) => (flag ? { coord: [i, data.ohlc[i][3]], value: 'E' } : null)).filter(Boolean);

        return base({
            grid: [{ left: 56, right: 56, top: 28, height: '62%' }, { left: 56, right: 56, top: '78%', bottom: 24 }],
            axisPointer: { link: [{ xAxisIndex: 'all' }] },
            tooltip: { trigger: 'axis', axisPointer: { type: 'cross' } },
            legend: { top: 0, left: 0, data: ['Price', 'IV30', 'HV20'] },
            xAxis: [
                { type: 'category', data: data.dates, boundaryGap: true, axisLine: { lineStyle: { color: colors.rule } }, axisLabel: { show: false } },
                { type: 'category', gridIndex: 1, data: data.dates, boundaryGap: true, axisLine: { lineStyle: { color: colors.rule } } },
            ],
            yAxis: [
                valueAxis({ position: 'left' }),
                volAxis({ gridIndex: 1, splitNumber: 2 }),
            ],
            dataZoom: [
                { type: 'inside', xAxisIndex: [0, 1], startValue: Math.max(0, data.dates.length - 130), endValue: data.dates.length - 1 },
            ],
            series: [
                {
                    name: 'Price', type: 'candlestick', data: data.ohlc,
                    itemStyle: { color: colors.up, color0: colors.down, borderColor: colors.up, borderColor0: colors.down },
                    markPoint: { symbol: 'pin', symbolSize: 26, itemStyle: { color: colors.violet }, label: { color: '#fff', fontSize: 10 }, data: earnings },
                    markLine: start > 0 ? { symbol: 'none', silent: true, data: [{ xAxis: start }], lineStyle: { color: colors.ink, type: 'dashed' }, label: { formatter: 'Game start', color: colors.ink } } : undefined,
                },
                { name: 'IV30', type: 'line', xAxisIndex: 1, yAxisIndex: 1, data: data.iv30, showSymbol: false, lineStyle: { color: colors.buy, width: 1.5 }, itemStyle: { color: colors.buy }, tooltip: { valueFormatter: volTooltip } },
                { name: 'HV20', type: 'line', xAxisIndex: 1, yAxisIndex: 1, data: data.hv20, showSymbol: false, lineStyle: { color: colors.faint, width: 1.2 }, itemStyle: { color: colors.faint }, tooltip: { valueFormatter: volTooltip } },
            ],
        });
    }

    term(data) {
        return base({
            grid: { left: 52, right: 24, top: 30, bottom: 34 },
            tooltip: { trigger: 'item', valueFormatter: volTooltip, formatter: (p) => `${p.seriesName}<br>${p.value[0]} days: ${(p.value[1] * 100).toFixed(1)}` },
            xAxis: valueAxis({ name: 'Days to expiry', nameLocation: 'middle', nameGap: 22, scale: false, min: 0, splitLine: { show: false } }),
            yAxis: volAxis(),
            series: [
                { name: 'Today', type: 'line', data: data.today, symbolSize: 6, lineStyle: { color: colors.ink, width: 2 }, itemStyle: { color: colors.ink } },
                { name: 'Yesterday', type: 'line', data: data.yesterday, showSymbol: false, lineStyle: { color: colors.buy, type: 'dashed', width: 1.5 }, itemStyle: { color: colors.buy } },
                { name: 'A month ago', type: 'line', data: data.monthAgo, showSymbol: false, lineStyle: { color: colors.faint, type: 'dotted', width: 1.5 }, itemStyle: { color: colors.faint } },
            ],
        });
    }

    smile(data) {
        const today = data.points.map((p) => [p[0], p[1]]);
        const yesterday = data.points.filter((p) => p[2] !== null).map((p) => [p[0], p[2]]);

        return base({
            grid: { left: 40, right: 12, top: 24, bottom: 22 },
            tooltip: { trigger: 'axis', valueFormatter: volTooltip },
            xAxis: valueAxis({ min: data.points[0][0], max: data.points[data.points.length - 1][0], splitLine: { show: false } }),
            yAxis: volAxis({ splitNumber: 3 }),
            series: [
                {
                    name: 'Implied vol', type: 'line', data: today, showSymbol: false, lineStyle: { color: colors.ink, width: 2 }, itemStyle: { color: colors.ink },
                    markLine: { symbol: 'none', silent: true, label: { show: false }, data: [{ xAxis: data.spot, lineStyle: { color: colors.sell, type: 'dotted' } }] },
                },
                { name: 'Yesterday', type: 'line', data: yesterday, showSymbol: false, lineStyle: { color: colors.buy, type: 'dashed', width: 1.2 }, itemStyle: { color: colors.buy } },
            ],
        });
    }

    account(data) {
        return base({
            grid: { left: 64, right: 56, top: 30, bottom: 30 },
            legend: { top: 0, left: 0, selected: { 'Theta per day': false, 'Vega per vol pt': false } },
            xAxis: { type: 'category', data: data.dates, axisLine: { lineStyle: { color: colors.rule } } },
            yAxis: [valueAxis(), valueAxis({ splitLine: { show: false } })],
            series: [
                {
                    name: 'Net liquidation', type: 'line', data: data.netLiq, showSymbol: data.dates.length < 40, lineStyle: { color: colors.ink, width: 2 }, itemStyle: { color: colors.ink },
                    markLine: { symbol: 'none', silent: true, label: { show: false }, data: [{ yAxis: data.start, lineStyle: { color: colors.faint, type: 'dashed' } }] },
                },
                { name: 'Delta (shares)', type: 'line', yAxisIndex: 1, data: data.delta, showSymbol: false, lineStyle: { color: colors.buy, width: 1.2 }, itemStyle: { color: colors.buy } },
                { name: 'Theta per day', type: 'line', yAxisIndex: 1, data: data.theta, showSymbol: false, lineStyle: { color: colors.up, width: 1.2 }, itemStyle: { color: colors.up } },
                { name: 'Vega per vol pt', type: 'line', yAxisIndex: 1, data: data.vega, showSymbol: false, lineStyle: { color: colors.violet, width: 1.2 }, itemStyle: { color: colors.violet } },
            ],
        });
    }
}
