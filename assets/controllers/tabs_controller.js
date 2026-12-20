import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['tab', 'panel'];

    select(event) {
        const id = event.currentTarget.getAttribute('aria-controls');
        this.tabTargets.forEach((tab) => tab.setAttribute('aria-selected', String(tab === event.currentTarget)));
        this.panelTargets.forEach((panel) => {
            panel.hidden = panel.id !== id;
        });
    }
}
