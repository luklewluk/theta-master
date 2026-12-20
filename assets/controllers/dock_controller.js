import { Controller } from '@hotwired/stimulus';

const COOKIE = 'ticket_panel';
const NARROW = '(max-width: 1100px)';

/*
 * The order ticket panel on the right edge. On wide screens the state is the is-closed class, which the server renders
 * from a cookie. On narrow screens the panel is a drawer: the is-drawer-open class, closed on each page load.
 */
export default class extends Controller {
    static targets = ['toggle', 'count'];

    connect() {
        this.narrow = window.matchMedia(NARROW);
        this.mediaChanged = () => this.sync();
        this.narrow.addEventListener('change', this.mediaChanged);

        // The tape wraps on narrow screens; the panel starts below it. --tape-h is the tape's minimum height, so the measure goes elsewhere.
        const tape = document.querySelector('.tape');
        if (tape) {
            this.tapeObserver = new ResizeObserver(() => document.documentElement.style.setProperty('--tape-bottom', `${tape.offsetHeight}px`));
            this.tapeObserver.observe(tape);
        }
        this.sync();
    }

    disconnect() {
        this.narrow.removeEventListener('change', this.mediaChanged);
        this.tapeObserver?.disconnect();
    }

    toggle() {
        this.set(!this.isOpen());
    }

    open() {
        if (!this.isOpen()) {
            this.set(true);
        }
    }

    // The ticket is empty after an order: the cookie, written before the page reloads, keeps the panel closed.
    close() {
        if (this.isOpen()) {
            this.set(false);
        }
    }

    escape() {
        if (this.isOpen()) {
            this.set(false);
            this.toggleTarget.focus();
        }
    }

    count(event) {
        const legs = event.detail.legs.length;
        this.countTarget.textContent = legs;
        this.countTarget.hidden = legs === 0;
        this.countTarget.title = `${legs} ${legs === 1 ? 'leg' : 'legs'} in the ticket`;
    }

    isOpen() {
        return this.narrow.matches ? this.element.classList.contains('is-drawer-open') : !this.element.classList.contains('is-closed');
    }

    set(open) {
        if (this.narrow.matches) {
            this.element.classList.toggle('is-drawer-open', open);
        } else {
            this.element.classList.toggle('is-closed', !open);
            document.cookie = `${COOKIE}=${open ? 'open' : 'closed'}; path=/; max-age=31536000; SameSite=Lax`;
        }
        this.sync();
    }

    sync() {
        const open = this.isOpen();
        this.toggleTarget.setAttribute('aria-expanded', String(open));
        this.toggleTarget.setAttribute('aria-label', `${open ? 'Hide' : 'Show'} order ticket`);
    }
}
