import { Controller } from '@hotwired/stimulus';
import { labelGoals } from '../lib/plan.js';

/*
 * Loads a suggestion into the order ticket. The player still reviews and sends the order.
 */
export default class extends Controller {
    static targets = ['delta', 'goal', 'direction'];

    load(event) {
        const legs = JSON.parse(event.currentTarget.dataset.legs);
        window.dispatchEvent(new CustomEvent('ticket:load', { detail: { legs, withPortfolio: true } }));
    }

    planChanged() {
        this.deltaTarget.placeholder = labelGoals(this.goalTarget, this.directionTarget.value);
    }
}
