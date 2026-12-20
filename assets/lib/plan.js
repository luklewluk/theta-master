/*
 * A goal's target delta depends on the direction. Each goal option carries its title
 * and its delta by direction, so the labels can follow the direction select.
 * Returns the delta of the selected goal.
 */
export function labelGoals(goalSelect, direction) {
    for (const option of goalSelect.options) {
        option.textContent = `${option.dataset.title} (${JSON.parse(option.dataset.deltas)[direction]}Δ)`;
    }

    return JSON.parse(goalSelect.selectedOptions[0].dataset.deltas)[direction];
}
