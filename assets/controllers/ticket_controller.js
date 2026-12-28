import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { mount, payoffOption } from '../lib/charts.js';
import { contractKey, errorMessage, money, num, parseContract, pct, postJson, strikeText, vol } from '../lib/format.js';

const ANALYSIS_DELAY = 200;
/* Short, so the numbers follow a drag in the chain after a brief pause on a strike. */
const PREVIEW_DELAY = 80;
const CACHE_SIZE = 50;
const UNCONFIRMED = 'The server did not confirm the order. It may have been filled: reload the page before you send another one.';

/*
 * Multi-leg order ticket. Legs are { contract, quantity } with a signed quantity.
 * Every change asks the server for quotes, greeks, margin and the P&L curve.
 */
export default class extends Controller {
    static targets = ['legs', 'empty', 'clear', 'result', 'figures', 'greeks', 'chart', 'withPortfolio', 'error', 'submit', 'previewLabel',
        'builder', 'strategy', 'frontExpiry', 'backExpiry', 'backExpiryField', 'center', 'width', 'quantity'];

    static values = { analyzeUrl: String, orderUrl: String, strategyUrl: String, expiries: Array, ticker: String, spot: Number, round: String, active: Boolean };

    connect() {
        this.legs = [];
        // Legs shown while a leg is dragged in the chain, before the release commits them. Null otherwise.
        this.previewLegs = null;
        // Analyses of this page's market, by legs. A sent order or a new day reloads the page and empties it.
        this.cache = new Map();
        this.quotes = {};
        // The order of the analysis on screen, and the legs it belongs to.
        this.order = null;
        this.orderLegs = null;
        this.sending = false;
        this.unconfirmed = false;
        this.fillCenterStrikes();
        this.strategyChanged();
        this.render();
    }

    disconnect() {
        this.mounted?.dispose();
        clearTimeout(this.timer);
    }

    // Events from the chain and the positions table

    add(event) {
        const { contract, quantity } = event.detail;
        const leg = this.legs.find((l) => l.contract === contract);
        if (leg) {
            leg.quantity += quantity;
            this.legs = this.legs.filter((l) => l.quantity !== 0);
        } else {
            this.legs.push({ contract, quantity });
        }
        this.changed();
    }

    move(event) {
        this.legs = this.applyMoves(this.legs, event.detail.moves);
        this.changed();
    }

    /* Shows the legs as they would be after a drag in the chain, without changing the order. No moves: back to the order. */
    preview(event) {
        const { moves } = event.detail;
        this.previewLegs = moves.length > 0 ? this.applyMoves(this.legs, moves) : null;
        this.render();
        this.scheduleAnalysis(PREVIEW_DELAY);
    }

    /* Legs moved to other contracts. Legs that land on the same contract add up. */
    applyMoves(legs, moves) {
        const targets = new Map(moves.map(({ from, to }) => [from, to]));
        const merged = new Map();
        legs.forEach((leg) => {
            const contract = targets.get(leg.contract) ?? leg.contract;
            merged.set(contract, (merged.get(contract) ?? 0) + leg.quantity);
        });

        return [...merged].filter(([, quantity]) => quantity !== 0).map(([contract, quantity]) => ({ contract, quantity }));
    }

    shown() {
        return this.previewLegs ?? this.legs;
    }

    /* Tells the chain which legs to draw. */
    broadcast() {
        window.dispatchEvent(new CustomEvent('ticket:legs', { detail: { legs: this.legs.map((l) => ({ ...l })) } }));
    }

    load(event) {
        this.legs = event.detail.legs.map((l) => ({ ...l }));
        this.withPortfolioTarget.checked = Boolean(event.detail.withPortfolio);
        this.changed();
    }

    clear() {
        this.legs = [];
        this.changed();
    }

    addOption() {
        const expiry = this.frontExpiryTarget.value;
        this.legs.push({ contract: contractKey('C', expiry, this.atmStrike(expiry)), quantity: 1 });
        this.changed();
    }

    addStock() {
        this.legs.push({ contract: 'STK', quantity: 100 });
        this.changed();
    }

    // Strategy builder

    strategyChanged() {
        const option = this.strategyTarget.selectedOptions[0];
        this.backExpiryFieldTarget.hidden = option?.dataset.backExpiry !== '1';
        this.defaultBackExpiry();
    }

    expiryChanged() {
        this.fillCenterStrikes();
        this.defaultBackExpiry();
    }

    async build() {
        const result = await postJson(this.strategyUrlValue, {
            strategy: this.strategyTarget.value,
            expiry: this.frontExpiryTarget.value,
            backExpiry: this.backExpiryFieldTarget.hidden ? null : this.backExpiryTarget.value,
            center: Number(this.centerTarget.value),
            width: Number(this.widthTarget.value) || 1,
            quantity: Number(this.quantityTarget.value) || 1,
        });
        if (!result.ok) {
            this.showError(errorMessage(result));
            return;
        }
        this.legs = result.data.legs;
        this.changed();
    }

    fillCenterStrikes() {
        const expiry = this.frontExpiryTarget.value;
        const atm = this.atmStrike(expiry);
        this.centerTarget.replaceChildren(...this.strikes(expiry).map((strike) => new Option(strikeText(strike), strike, false, strike === atm)));
    }

    defaultBackExpiry() {
        const front = new Date(this.frontExpiryTarget.value);
        const back = this.expiriesValue.find((e) => (new Date(e.date) - front) / 86400000 >= 28) ?? this.expiriesValue[this.expiriesValue.length - 1];
        this.backExpiryTarget.value = back.date;
    }

    // Leg editing

    changed() {
        this.previewLegs = null;
        this.render();
        this.analyze();
    }

    render() {
        const preview = this.previewLegs !== null;
        this.element.classList.toggle('is-preview', preview);
        this.previewLabelTarget.hidden = !preview;
        this.legsTarget.replaceChildren(...this.shown().map((leg, index) => this.legRow(leg, index)));
        const empty = this.legs.length === 0;
        this.emptyTarget.hidden = !empty;
        this.clearTarget.hidden = empty;
        if (empty) {
            this.resultTarget.hidden = true;
            this.errorTarget.hidden = true;
            this.submitTarget.textContent = 'Send order';
            this.submitTarget.classList.remove('credit');
        }
        this.updateSubmit();
        this.broadcast();
    }

    /* An order can only be sent with the price on screen: the analysis must belong to the current legs. */
    updateSubmit() {
        this.submitTarget.disabled = !this.activeValue || this.sending || this.unconfirmed || this.previewLegs !== null
            || !this.order || Boolean(this.order.rejection) || this.orderLegs !== JSON.stringify(this.legs);
    }

    legRow(leg, index) {
        const parsed = parseContract(leg.contract);
        const row = document.createElement('div');
        row.className = 'leg';

        const side = document.createElement('button');
        side.type = 'button';
        side.className = `leg-side ${leg.quantity > 0 ? 'buy' : 'sell'}`;
        side.textContent = leg.quantity > 0 ? 'Buy' : 'Sell';
        side.title = 'Switch between buy and sell';
        side.addEventListener('click', () => {
            leg.quantity = -leg.quantity;
            this.changed();
        });

        const quantity = document.createElement('input');
        quantity.type = 'number';
        quantity.min = '1';
        quantity.value = String(Math.abs(leg.quantity));
        quantity.setAttribute('aria-label', 'Quantity');
        quantity.addEventListener('change', () => {
            const value = Math.max(1, Math.round(Number(quantity.value) || 1));
            leg.quantity = Math.sign(leg.quantity) * value;
            this.changed();
        });

        const type = this.select([['C', 'Call'], ['P', 'Put'], ['S', 'Stock']], parsed.type, 'Type');
        type.addEventListener('change', () => {
            if (type.value === 'S') {
                leg.contract = 'STK';
                leg.quantity = Math.sign(leg.quantity) * 100;
            } else {
                const expiry = parsed.expiry ?? this.frontExpiryTarget.value;
                leg.contract = contractKey(type.value, expiry, parsed.strike ?? this.atmStrike(expiry));
                if (parsed.type === 'S') {
                    leg.quantity = Math.sign(leg.quantity);
                }
            }
            this.changed();
        });

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'leg-remove';
        remove.textContent = '×';
        remove.setAttribute('aria-label', 'Remove leg');
        remove.addEventListener('click', () => {
            this.legs.splice(index, 1);
            this.changed();
        });

        if (parsed.type === 'S') {
            const label = document.createElement('span');
            label.textContent = `${this.tickerValue} shares`;
            label.style.gridColumn = 'span 2';
            row.append(side, quantity, label, type, remove);
        } else {
            const expiry = this.select(this.expiriesValue.map((e) => [e.date, e.label]), parsed.expiry, 'Expiry');
            expiry.addEventListener('change', () => {
                leg.contract = contractKey(parsed.type, expiry.value, this.nearest(this.strikes(expiry.value), parsed.strike));
                this.changed();
            });
            const strikes = this.strikes(parsed.expiry);
            if (!strikes.includes(parsed.strike)) {
                strikes.push(parsed.strike);
                strikes.sort((a, b) => a - b);
            }
            const strike = this.select(strikes.map((s) => [String(s), strikeText(s)]), String(parsed.strike), 'Strike');
            strike.addEventListener('change', () => {
                leg.contract = contractKey(parsed.type, parsed.expiry, Number(strike.value));
                this.changed();
            });
            row.append(side, quantity, expiry, strike, type, remove);
        }

        const quote = this.quotes[leg.contract];
        if (quote) {
            const line = document.createElement('div');
            line.className = 'leg-quote';
            line.textContent = parsed.type === 'S'
                ? `Bid ${num(quote.bid)}, ask ${num(quote.ask)}, fill ${num(quote.fillPrice)}`
                : `Bid ${num(quote.bid)}, ask ${num(quote.ask)}, fill ${num(quote.fillPrice)}, IV ${vol(quote.iv)}, delta ${num(quote.greeks.delta, 2)}`;
            const wrapper = document.createElement('div');
            wrapper.append(row, line);
            wrapper.style.display = 'grid';
            wrapper.style.gap = '0.2rem';

            return wrapper;
        }

        return row;
    }

    select(options, selected, label) {
        const element = document.createElement('select');
        element.setAttribute('aria-label', label);
        options.forEach(([value, text]) => element.add(new Option(text, value, false, value === selected)));

        return element;
    }

    // Analysis and submission

    /* Also the action of the "with my positions" box, which passes an event: the delay is not a parameter here. */
    analyze() {
        this.scheduleAnalysis(ANALYSIS_DELAY);
    }

    scheduleAnalysis(delay) {
        clearTimeout(this.timer);
        if (this.shown().length === 0) {
            return;
        }
        const cached = this.cache.get(this.cacheKey(this.shown()));
        if (cached) {
            this.showAnalysis(cached);
            return;
        }
        this.timer = setTimeout(() => this.fetchAnalysis(), delay);
    }

    cacheKey(legs) {
        return JSON.stringify({ legs, includePortfolio: this.withPortfolioTarget.checked });
    }

    async fetchAnalysis() {
        const legs = this.shown().map((l) => ({ ...l }));
        const key = this.cacheKey(legs);
        const result = await postJson(this.analyzeUrlValue, {
            legs,
            includePortfolio: this.withPortfolioTarget.checked,
        });
        if (result.ok) {
            this.cache.set(key, result.data);
            if (this.cache.size > CACHE_SIZE) {
                this.cache.delete(this.cache.keys().next().value);
            }
        }
        if (key !== this.cacheKey(this.shown())) {
            return;
        }
        if (!result.ok) {
            this.showError(errorMessage(result));
            this.order = null;
            this.updateSubmit();
            return;
        }
        this.showAnalysis(result.data);
    }

    showAnalysis(data) {
        this.quotes = Object.fromEntries(data.legs.map((l) => [l.contract, l]));
        this.render();
        this.showResult(data);
    }

    showResult(data) {
        const order = data.order;
        this.order = order;
        this.orderLegs = JSON.stringify(this.shown());
        this.resultTarget.hidden = false;
        const credit = order.netCash >= 0;
        const figures = [
            ['net', credit ? 'Net credit' : 'Net debit', money(Math.abs(order.netCash))],
            ['', 'Commission', money(order.commission)],
            ['', 'Buying power after', money(order.buyingPowerAfter, 0)],
            ['', 'Margin now', money(order.marginBefore, 0)],
            ['', 'Margin after', money(order.marginAfter, 0)],
        ];
        if (data.stats) {
            figures.push(
                ['', 'Max profit', data.stats.maxProfit === null ? 'Unlimited' : money(data.stats.maxProfit, 0)],
                ['', 'Max loss', data.stats.maxLoss === null ? 'Unlimited' : money(data.stats.maxLoss, 0)],
                ['', 'Breakevens', data.stats.breakevens.length ? data.stats.breakevens.map((b) => b.toFixed(2)).join(', ') : 'None'],
                ['', 'Probability of profit', pct(data.stats.probabilityOfProfit, 0)],
            );
        }
        this.figuresTarget.replaceChildren(...figures.map(([cls, label, value]) => this.figure(label, value, cls)));

        const g = this.withPortfolioTarget.checked ? data.greeks.combined : data.greeks.order;
        const greeks = [
            ['Delta', num(g.delta, 1)], ['Gamma', num(g.gamma, 2)], ['Theta', money(g.theta, 2, true)], ['Vega', money(g.vega, 2, true)],
            ['Rho', num(g.rho, 2)], ['Vanna', num(g.vanna, 2)], ['Charm', num(g.charm, 2)], ['Vomma', num(g.vomma, 2)],
        ];
        this.greeksTarget.replaceChildren(...greeks.map(([label, value]) => this.figure(label, value)));

        this.chartTarget.hidden = !data.curve;
        if (data.curve) {
            this.mounted ??= mount(this.chartTarget);
            this.mounted.chart.setOption(payoffOption(data.curve), true);
        }

        const problem = this.unconfirmed ? UNCONFIRMED : order.rejection;
        if (problem) {
            this.showError(problem);
        } else {
            this.errorTarget.hidden = true;
        }
        this.updateSubmit();
        // No legs in the analysis: they cancel out.
        const priced = data.legs.length > 0;
        this.submitTarget.textContent = priced ? `Send order, ${credit ? 'credit' : 'debit'} ${money(Math.abs(order.netCash))}` : 'Send order';
        this.submitTarget.classList.toggle('credit', priced && credit);
    }

    figure(label, value, cls = '') {
        const wrapper = document.createElement('div');
        wrapper.className = cls;
        const dt = document.createElement('dt');
        dt.textContent = label;
        const dd = document.createElement('dd');
        dd.textContent = value;
        wrapper.append(dt, dd);

        return wrapper;
    }

    async submit() {
        this.sending = true;
        this.updateSubmit();
        const result = await postJson(this.orderUrlValue, { legs: this.legs, round: this.roundValue });
        if (!result.ok) {
            this.sending = false;
            this.unconfirmed = result.status === 0 || result.status >= 500;
            this.showError(this.unconfirmed ? UNCONFIRMED : errorMessage(result));
            this.updateSubmit();
            return;
        }
        window.dispatchEvent(new CustomEvent('ticket:sent'));
        Turbo.visit(window.location.href, { action: 'replace' });
    }

    showError(message) {
        this.errorTarget.textContent = message;
        this.errorTarget.hidden = false;
    }

    // Data helpers

    strikes(expiry) {
        return [...(this.expiriesValue.find((e) => e.date === expiry)?.strikes ?? [])];
    }

    atmStrike(expiry) {
        return this.nearest(this.strikes(expiry), this.spotValue);
    }

    nearest(strikes, target) {
        return strikes.reduce((best, strike) => (Math.abs(strike - target) < Math.abs(best - target) ? strike : best), strikes[0]);
    }
}
