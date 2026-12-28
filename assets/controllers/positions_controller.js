import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { errorMessage, postJson } from '../lib/format.js';

/* Close, roll and exercise open positions. Close and roll fill the order ticket. */
export default class extends Controller {
    static targets = ['select', 'bulk', 'count', 'expiryShift', 'strikeShift', 'error'];
    static values = { rollUrl: String, exerciseUrl: String, round: String };

    selectionChanged() {
        const count = this.selected().length;
        this.bulkTargets.forEach((button) => {
            button.disabled = count === 0;
        });
        this.countTarget.textContent = count === 0 ? 'Select positions to close or roll them together.' : `${count} selected.`;
    }

    close(event) {
        const { contract, quantity } = event.currentTarget.dataset;
        this.toTicket([{ contract, quantity: -Number(quantity) }]);
    }

    closeSelected() {
        this.toTicket(this.selected().map((box) => ({ contract: box.value, quantity: -Number(box.dataset.quantity) })));
    }

    roll(event) {
        this.requestRoll([event.currentTarget.dataset.contract]);
    }

    rollSelected() {
        this.requestRoll(this.selected().map((box) => box.value));
    }

    async requestRoll(contracts) {
        const result = await postJson(this.rollUrlValue, {
            contracts,
            expiryShift: Number(this.expiryShiftTarget.value) || 0,
            strikeShift: Number(this.strikeShiftTarget.value) || 0,
        });
        if (!result.ok) {
            this.showError(errorMessage(result));
            return;
        }
        this.toTicket(result.data.legs);
    }

    async exercise(event) {
        const button = event.currentTarget;
        if (button.dataset.armed !== 'true') {
            button.dataset.armed = 'true';
            button.textContent = 'Confirm exercise';
            setTimeout(() => {
                button.dataset.armed = 'false';
                button.textContent = 'Exercise';
            }, 4000);
            return;
        }
        const result = await postJson(this.exerciseUrlValue, { contract: button.dataset.contract, quantity: Number(button.dataset.quantity), round: this.roundValue });
        if (!result.ok) {
            this.showError(errorMessage(result));
            return;
        }
        Turbo.visit(window.location.href, { action: 'replace' });
    }

    toTicket(legs) {
        this.errorTarget.hidden = true;
        window.dispatchEvent(new CustomEvent('ticket:load', { detail: { legs, withPortfolio: true } }));
    }

    selected() {
        return this.selectTargets.filter((box) => box.checked);
    }

    showError(message) {
        this.errorTarget.textContent = message;
        this.errorTarget.hidden = false;
    }
}
