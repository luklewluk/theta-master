import { Controller } from '@hotwired/stimulus';
import { mount, payoffOption } from '../lib/charts.js';
import { errorMessage, money, pct, postJson } from '../lib/format.js';

/* P&L curve of the open positions, with days forward and an IV shift. */
export default class extends Controller {
    static targets = ['chart', 'days', 'vol', 'daysLabel', 'volLabel', 'stats'];
    static values = { url: String, maxDays: Number };

    connect() {
        if (!this.hasChartTarget) {
            return;
        }
        this.mounted = mount(this.chartTarget);
        this.update();
    }

    disconnect() {
        this.mounted?.dispose();
        clearTimeout(this.timer);
    }

    update() {
        this.daysLabelTarget.textContent = this.daysTarget.value;
        this.volLabelTarget.textContent = (this.volTarget.value > 0 ? '+' : '') + this.volTarget.value;
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.fetch(), 150);
    }

    async fetch() {
        const result = await postJson(this.urlValue, {
            legs: [],
            includePortfolio: true,
            daysForward: Number(this.daysTarget.value),
            volShift: Number(this.volTarget.value),
        });
        if (!result.ok) {
            this.statsTarget.textContent = errorMessage(result);
            return;
        }
        const { curve, stats } = result.data;
        if (!curve) {
            return;
        }
        this.mounted.chart.setOption(payoffOption(curve), true);
        const parts = [];
        if (curve.expiryDate) {
            parts.push(`At the first expiry, ${curve.expiryDate}:`);
        }
        parts.push(`max profit ${stats.maxProfit === null ? 'unlimited' : money(stats.maxProfit, 0)},`);
        parts.push(`max loss ${stats.maxLoss === null ? 'unlimited' : money(stats.maxLoss, 0)},`);
        parts.push(`breakevens ${stats.breakevens.length ? stats.breakevens.map((b) => b.toFixed(2)).join(', ') : 'none'},`);
        parts.push(`probability of profit ${pct(stats.probabilityOfProfit, 0)}.`);
        this.statsTarget.textContent = parts.join(' ');
    }
}
