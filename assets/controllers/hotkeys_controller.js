import { Controller } from '@hotwired/stimulus';

/* Single-key shortcuts for buttons marked with data-hotkey. */
export default class extends Controller {
    press(event) {
        if (event.ctrlKey || event.metaKey || event.altKey || event.repeat) {
            return;
        }
        if (event.target.closest('input, select, textarea, [contenteditable]')) {
            return;
        }
        const button = this.element.querySelector(`[data-hotkey="${event.key.toLowerCase()}"]:not(:disabled)`);
        if (button) {
            event.preventDefault();
            button.click();
        }
    }
}
