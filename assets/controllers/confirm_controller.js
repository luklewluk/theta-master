import { Controller } from '@hotwired/stimulus';

const RESET_AFTER = 4000;

/*
 * A button that acts on the second click. The first click changes its label,
 * so that no browser dialog is needed.
 */
export default class extends Controller {
    static values = { label: { type: String, default: 'Confirm end' } };

    confirm(event) {
        if (this.armed) {
            return;
        }
        event.preventDefault();
        this.armed = true;
        this.original = this.element.textContent;
        this.element.textContent = this.labelValue;
        this.element.classList.add('is-armed');
        this.timer = setTimeout(() => this.reset(), RESET_AFTER);
    }

    reset() {
        clearTimeout(this.timer);
        this.armed = false;
        this.element.textContent = this.original;
        this.element.classList.remove('is-armed');
    }

    disconnect() {
        if (this.armed) {
            this.reset();
        }
    }
}
