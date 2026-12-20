import { Controller } from '@hotwired/stimulus';

/*
 * Loads a suggestion into the order ticket. The player still reviews and sends the order.
 */
export default class extends Controller {
    static targets = ['delta'];

    load(event) {
        const legs = JSON.parse(event.currentTarget.dataset.legs);
        window.dispatchEvent(new CustomEvent('ticket:load', { detail: { legs, withPortfolio: true } }));
    }

    goalChanged(event) {
        this.deltaTarget.placeholder = event.target.selectedOptions[0].dataset.delta;
    }
}
