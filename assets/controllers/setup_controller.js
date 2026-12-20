import { Controller } from '@hotwired/stimulus';

/*
 * Shows the settings that apply to the chosen market source. Disabled fields are not
 * submitted, so the server uses its defaults for them.
 */
export default class extends Controller {
    static targets = ['source', 'simulatedOnly', 'historicalOnly', 'advanced'];

    connect() {
        this.update();
    }

    update() {
        const historical = this.sourceTarget.value === 'historical';
        this.toggle(this.simulatedOnlyTargets, !historical);
        this.toggle(this.historicalOnlyTargets, historical);
    }

    // A closed <details> hides its fields: the browser cannot show the error of an invalid one until it opens.
    reveal() {
        this.advancedTarget.open = true;
    }

    toggle(elements, on) {
        for (const element of elements) {
            element.hidden = !on;
            element.querySelectorAll('input, select').forEach((field) => { field.disabled = !on; });
        }
    }
}
