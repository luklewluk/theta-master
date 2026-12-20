import { Controller } from '@hotwired/stimulus';
import { contractKey, parseContract } from '../lib/format.js';

const STORAGE_KEY = 'chain-columns';
const SCROLL_EDGE = 40;
const SCROLL_STEP = 12;
/* The chain then scrolls sideways in its own box, which also scrolls down: see app.css. */
const PHONE = '(max-width: 640px)';
/* Hidden first when the chain is too narrow. The other picked columns follow, from the end of the list, then IV and Delta. */
const SQUEEZE_FIRST = ['vega', 'theta', 'gamma'];
const BASE_COLUMNS = { iv: 'IV', delta: 'Delta' };

/*
 * Column picker, clicks on bid/ask, and the order legs drawn as chips that can be
 * dragged (or moved with the arrow keys) to another strike. The ticket owns the legs:
 * the chain only shows them and sends `ticket:move`.
 */
export default class extends Controller {
    static targets = ['table', 'column', 'scroll', 'fitNote'];
    static values = { defaults: Array };

    connect() {
        let columns = this.defaultsValue;
        try {
            columns = JSON.parse(localStorage.getItem(STORAGE_KEY)) ?? columns;
        } catch {
            // keep the defaults
        }
        this.columnTargets.forEach((box) => {
            box.checked = columns.includes(box.value);
        });
        this.squeezed = new Set();
        this.fit();
        this.resizeObserver = new ResizeObserver(() => this.fit());
        this.resizeObserver.observe(this.scrollTarget);
        this.centerStrikes();

        this.legs = [];
        this.drag = null;
        this.onPointerMove = this.pointerMove.bind(this);
        this.onPointerUp = this.pointerUp.bind(this);
        this.onKeyDown = this.dragKeyDown.bind(this);
        window.dispatchEvent(new CustomEvent('chain:ready'));
    }

    disconnect() {
        this.resizeObserver.disconnect();
        this.endDrag();
    }

    toggle() {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(this.columnTargets.filter((box) => box.checked).map((box) => box.value)));
        this.fit();
    }

    apply() {
        this.columnTargets.forEach((box) => this.tableTarget.classList.toggle(`show-${box.value}`, box.checked && !this.squeezed.has(box.value)));
        Object.keys(BASE_COLUMNS).forEach((key) => this.tableTarget.classList.toggle(`hide-${key}`, this.squeezed.has(key)));

        const labels = { ...BASE_COLUMNS };
        this.columnTargets.forEach((box) => {
            labels[box.value] = box.parentElement.textContent.trim();
        });
        this.fitNoteTarget.textContent = `Hidden to fit the width: ${[...this.squeezed].map((key) => labels[key]).join(', ')}.`;
        this.fitNoteTarget.hidden = this.squeezed.size === 0;
    }

    /*
     * The header sticks under the tape, which a box that scrolls sideways would prevent.
     * So when the table is wider than the chain, columns hide until it fits. Bid, ask and strike always stay.
     */
    fit() {
        const picked = this.columnTargets.filter((box) => box.checked).map((box) => box.value);
        const order = [
            ...SQUEEZE_FIRST.filter((key) => picked.includes(key)),
            ...picked.filter((key) => !SQUEEZE_FIRST.includes(key)).reverse(),
            ...Object.keys(BASE_COLUMNS),
        ];
        this.squeezed = new Set();
        this.apply();
        if (window.matchMedia(PHONE).matches) {
            return;
        }
        for (const key of order) {
            if (this.tableTarget.scrollWidth <= this.scrollTarget.clientWidth) {
                break;
            }
            this.squeezed.add(key);
            this.apply();
        }
    }

    /* On a phone the box opens on the strikes, with the bid and ask of both sides, rather than on the far call columns. */
    centerStrikes() {
        if (!window.matchMedia(PHONE).matches) {
            return;
        }
        const box = this.scrollTarget;
        const strike = this.tableTarget.tHead.querySelector('.strike-col');
        // The strike cell sticks to an edge, so its own box is not where it sits in the table: the cell before it is.
        const left = strike.previousElementSibling.getBoundingClientRect().right - box.getBoundingClientRect().left + box.scrollLeft;
        box.scrollLeft = left + strike.offsetWidth / 2 - box.clientWidth / 2;
    }

    trade(event) {
        const { contract, quantity } = event.currentTarget.dataset;
        window.dispatchEvent(new CustomEvent('ticket:add', { detail: { contract, quantity: Number(quantity) } }));
    }

    // Chips

    showLegs(event) {
        this.legs = event.detail.legs;
        if (this.drag) {
            return;
        }
        this.renderChips(this.legs, [], this.focusContract);
        this.focusContract = null;
    }

    /* Redraws the chips. A focused chip keeps the focus, or passes it to the chip of `focus`. */
    renderChips(legs, ghosts = [], focus = null) {
        const active = document.activeElement;
        const keep = focus ?? (active?.classList.contains('leg-chip') && this.tableTarget.contains(active) ? active.dataset.contract : null);
        this.tableTarget.querySelectorAll('.leg-chip').forEach((chip) => chip.remove());
        ghosts.forEach((leg) => this.placeChip(leg, true));
        legs.forEach((leg) => this.placeChip(leg, false));
        if (keep) {
            this.tableTarget.querySelector(`.leg-chip[data-contract="${CSS.escape(keep)}"]`)?.focus({ preventScroll: null === focus });
        }
    }

    placeChip(leg, ghost) {
        const parsed = parseContract(leg.contract);
        if (parsed.type === 'S' || parsed.expiry !== this.expiry) {
            return;
        }
        const row = this.rows().find((r) => Number(r.dataset.strike) === parsed.strike);
        if (!row) {
            return;
        }
        // Cells: [optional calls…] delta iv bid ask strike bid ask iv delta [optional puts…]
        const quotes = row.querySelectorAll('.quote');
        const index = (parsed.type === 'C' ? 0 : 2) + (leg.quantity > 0 ? 1 : 0);
        const chip = document.createElement(ghost ? 'span' : 'button');
        chip.className = `leg-chip ${leg.quantity > 0 ? 'buy' : 'sell'}${ghost ? ' ghost' : ''}`;
        if (!ghost) {
            const side = leg.quantity > 0 ? 'Buy' : 'Sell';
            const type = parsed.type === 'C' ? 'call' : 'put';
            chip.type = 'button';
            chip.dataset.contract = leg.contract;
            chip.dataset.action = 'pointerdown->chain#startDrag keydown->chain#chipKey';
            chip.textContent = `${leg.quantity > 0 ? '+' : '−'}${Math.abs(leg.quantity)}`;
            chip.setAttribute('aria-label', `${side} ${Math.abs(leg.quantity)} ${type} ${row.dataset.strike}. Drag, or press the up and down arrows, to change the strike. Hold Shift to move all legs.`);
            chip.title = 'Drag to another strike. Hold Shift to move all legs.';
        }
        quotes[index].append(chip);
    }

    // Dragging

    startDrag(event) {
        if (event.button !== 0) {
            return;
        }
        event.preventDefault();
        const contract = event.currentTarget.dataset.contract;
        const group = this.group(contract, event.shiftKey);
        this.drag = {
            group,
            startIndex: this.rowIndex(contract),
            offset: 0,
            y: event.clientY,
            frame: null,
        };
        document.body.classList.add('is-dragging');
        window.addEventListener('pointermove', this.onPointerMove);
        window.addEventListener('pointerup', this.onPointerUp);
        window.addEventListener('pointercancel', this.onPointerUp);
        window.addEventListener('keydown', this.onKeyDown);
        this.autoScroll();
    }

    pointerMove(event) {
        this.drag.y = event.clientY;
        this.updateOffset();
    }

    pointerUp() {
        const { group, offset } = this.drag;
        this.endDrag();
        if (offset !== 0) {
            this.sendMoves(group, offset);
        } else {
            this.preview([]);
            this.renderChips(this.legs);
        }
    }

    dragKeyDown(event) {
        if (event.key === 'Escape') {
            this.endDrag();
            this.preview([]);
            this.renderChips(this.legs);
        }
    }

    endDrag() {
        if (!this.drag) {
            return;
        }
        cancelAnimationFrame(this.drag.frame);
        this.drag = null;
        document.body.classList.remove('is-dragging');
        window.removeEventListener('pointermove', this.onPointerMove);
        window.removeEventListener('pointerup', this.onPointerUp);
        window.removeEventListener('pointercancel', this.onPointerUp);
        window.removeEventListener('keydown', this.onKeyDown);
    }

    updateOffset() {
        const rows = this.rows();
        let target = rows.findIndex((row) => {
            const box = row.getBoundingClientRect();

            return this.drag.y >= box.top && this.drag.y < box.bottom;
        });
        if (target === -1) {
            target = this.drag.y < rows[0].getBoundingClientRect().top ? 0 : rows.length - 1;
        }
        const offset = this.clampOffset(this.drag.group, target - this.drag.startIndex);
        if (offset === this.drag.offset) {
            return;
        }
        this.drag.offset = offset;
        this.preview(offset === 0 ? [] : this.moves(this.drag.group, offset));
        const moved = new Map(this.moves(this.drag.group, offset).map(({ from, to }) => [from, to]));
        const preview = this.legs.map((leg) => ({ ...leg, contract: moved.get(leg.contract) ?? leg.contract }));
        this.renderChips(preview, offset === 0 ? [] : this.drag.group);
    }

    /*
     * Scrolls the page, or the chain's own box on a phone, while the pointer is near the top of the rows (below the
     * sticky header) or the bottom of the window or box, faster closer to the edge, and only while more rows lie beyond.
     */
    autoScroll() {
        if (!this.drag) {
            return;
        }
        // A header cell, not the thead: only the cells stick, and the thead keeps its place in the table.
        const top = this.tableTarget.tHead.querySelector('.strike-col').getBoundingClientRect().bottom;
        const box = this.scrollTarget;
        const inBox = getComputedStyle(box).overflowY === 'auto' && box.scrollHeight > box.clientHeight;
        const scroller = inBox ? box : document.scrollingElement;
        const bottom = inBox ? Math.min(window.innerHeight, box.getBoundingClientRect().bottom) : window.innerHeight;
        const rows = this.tableTarget.tBodies[0].getBoundingClientRect();
        const speed = (distance) => Math.ceil(SCROLL_STEP * Math.min(1, (SCROLL_EDGE - distance) / SCROLL_EDGE));
        let step = 0;
        if (this.drag.y < top + SCROLL_EDGE && rows.top < top) {
            step = -speed(this.drag.y - top);
        } else if (this.drag.y > bottom - SCROLL_EDGE && rows.bottom > bottom) {
            step = speed(bottom - this.drag.y);
        }
        if (step !== 0) {
            const before = scroller.scrollTop;
            scroller.scrollBy(0, step);
            if (scroller.scrollTop !== before) {
                this.updateOffset();
            }
        }
        this.drag.frame = requestAnimationFrame(() => this.autoScroll());
    }

    // Keyboard

    chipKey(event) {
        const direction = { ArrowUp: -1, ArrowDown: 1 }[event.key];
        if (!direction) {
            return;
        }
        event.preventDefault();
        const contract = event.currentTarget.dataset.contract;
        const group = this.group(contract, event.shiftKey);
        const offset = this.clampOffset(group, direction);
        if (offset === 0) {
            return;
        }
        this.focusContract = this.moves(group.filter((leg) => leg.contract === contract), offset)[0].to;
        this.sendMoves(group, offset);
    }

    // Helpers

    get expiry() {
        return this.tableTarget.dataset.expiry;
    }

    rows() {
        return [...this.tableTarget.querySelectorAll('tbody tr[data-strike]')];
    }

    rowIndex(contract) {
        const strike = parseContract(contract).strike;

        return this.rows().findIndex((row) => Number(row.dataset.strike) === strike);
    }

    /* The dragged leg, or with Shift every option leg shown in this expiry. */
    group(contract, all) {
        return this.legs.filter((leg) => (all ? this.rowIndex(leg.contract) !== -1 && parseContract(leg.contract).expiry === this.expiry : leg.contract === contract));
    }

    /* Limits the move so that every leg of the group stays inside the chain. */
    clampOffset(group, offset) {
        const indexes = group.map((leg) => this.rowIndex(leg.contract));
        const last = this.rows().length - 1;

        return Math.max(-Math.min(...indexes), Math.min(last - Math.max(...indexes), offset));
    }

    moves(group, offset) {
        const rows = this.rows();

        return group.map((leg) => {
            const parsed = parseContract(leg.contract);

            return { from: leg.contract, to: contractKey(parsed.type, parsed.expiry, Number(rows[this.rowIndex(leg.contract) + offset].dataset.strike)) };
        });
    }

    /* Lets the ticket show the order as it would be after the drag, before the release. */
    preview(moves) {
        window.dispatchEvent(new CustomEvent('ticket:preview', { detail: { moves } }));
    }

    sendMoves(group, offset) {
        window.dispatchEvent(new CustomEvent('ticket:move', { detail: { moves: this.moves(group, offset) } }));
    }
}
