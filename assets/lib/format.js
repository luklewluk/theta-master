const MINUS = '\u2212';

export function num(value, decimals = 2) {
    if (value === null || value === undefined || Number.isNaN(value)) {
        return '–';
    }
    const rounded = Number(value.toFixed(decimals));
    const text = Math.abs(rounded).toLocaleString('en-US', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });

    return (rounded < 0 ? MINUS : '') + text;
}

export function signed(value, decimals = 2) {
    if (value === null || value === undefined) {
        return '–';
    }
    const rounded = Number(value.toFixed(decimals));
    if (rounded === 0) {
        return num(0, decimals);
    }

    return (rounded > 0 ? '+' : MINUS) + num(Math.abs(rounded), decimals);
}

export function money(value, decimals = 2, withSign = false) {
    if (value === null || value === undefined) {
        return '–';
    }
    const sign = value < 0 ? MINUS : (withSign && value > 0 ? '+' : '');

    return sign + '$' + num(Math.abs(value), decimals);
}

export function vol(value, decimals = 1) {
    return value === null || value === undefined ? '–' : num(value * 100, decimals);
}

export function pct(value, decimals = 1) {
    return value === null || value === undefined ? '–' : num(value * 100, decimals) + '%';
}

export function tone(value, epsilon = 0) {
    if (value === null || Math.abs(value) <= epsilon) {
        return 'flat';
    }

    return value > 0 ? 'up' : 'down';
}

/** Same format as Contract::formatStrike() in PHP. */
export function strikeText(strike) {
    return String(Number(Number(strike).toFixed(2)));
}

export function parseContract(key) {
    if (key === 'STK') {
        return { type: 'S', expiry: null, strike: null };
    }
    const [type, expiry, strike] = key.split('|');

    return { type, expiry, strike: Number(strike) };
}

export function contractKey(type, expiry, strike) {
    return type === 'S' ? 'STK' : `${type}|${expiry}|${strikeText(strike)}`;
}

/* Without an answer from the server the status is 0. */
export async function postJson(url, payload) {
    let response;
    try {
        response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify(payload),
        });
    } catch {
        return { ok: false, status: 0, data: { message: 'The server did not answer. Check your connection and try again.' } };
    }
    let data = null;
    try {
        data = await response.json();
    } catch {
        data = null;
    }

    return { ok: response.ok, status: response.status, data };
}

export function errorMessage(result) {
    return result.data?.message || result.data?.detail || `The request failed (HTTP ${result.status}).`;
}
