/**
 * Realtime board components. Each listens on Reverb (when available) and also
 * polls its JSON endpoint, so boards stay correct even if WebSockets drop.
 */
const POLL_MS = 10000;

async function getJson(url) {
    const res = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    if (!res.ok) throw new Error(`Request failed (${res.status})`);
    return res.json();
}

function beep() {
    try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)();
        [0, 0.25, 0.5].forEach((t) => {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.frequency.value = 880;
            gain.gain.setValueAtTime(0.15, ctx.currentTime + t);
            gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + t + 0.2);
            osc.connect(gain).connect(ctx.destination);
            osc.start(ctx.currentTime + t);
            osc.stop(ctx.currentTime + t + 0.2);
        });
    } catch (e) {
        /* audio blocked until the user interacts with the page */
    }
}

export function registerLiveComponents(Alpine) {
    Alpine.data('queueBoard', ({ url, terminalIds = [], initial = [] }) => ({
        rows: initial,
        loading: false,
        error: null,
        live: false,
        updatedAt: new Date(),
        init() {
            if (window.Echo) {
                terminalIds.forEach((id) =>
                    window.Echo.private(`terminal.${id}`).listen('.TerminalQueueUpdated', () => this.refresh()),
                );
                // Show "Live" only while the Reverb socket is actually connected.
                const connection = window.Echo.connector?.pusher?.connection;
                this.live = connection?.state === 'connected';
                connection?.bind('state_change', ({ current }) => (this.live = current === 'connected'));
            }
            setInterval(() => this.refresh(), POLL_MS);
        },
        async refresh() {
            this.loading = true;
            try {
                this.rows = (await getJson(url)).rows;
                this.error = null;
                this.updatedAt = new Date();
            } catch (e) {
                this.error = 'Could not refresh the queue. Retrying in 10 seconds.';
            } finally {
                this.loading = false;
            }
        },
        byTerminal(id) {
            return this.rows.filter((r) => r.terminal_id === id);
        },
        get updatedLabel() {
            return this.updatedAt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' });
        },
    }));

    Alpine.data('sosCenter', ({ url, initial = [] }) => ({
        incidents: initial,
        known: new Set(initial.map((i) => i.id)),
        error: null,
        init() {
            window.Echo?.private('command-center').listen('.SosStatusChanged', () => this.refresh());
            setInterval(() => this.refresh(), POLL_MS);
        },
        async refresh() {
            try {
                const list = (await getJson(url)).incidents;
                if (list.some((i) => !this.known.has(i.id) && i.status === 'TRIGGERED')) beep();
                this.known = new Set(list.map((i) => i.id));
                this.incidents = list;
                this.error = null;
                window.dispatchEvent(new CustomEvent('itrike:sos-updated', { detail: list }));
            } catch (e) {
                this.error = 'Could not refresh SOS alerts. Retrying in 10 seconds.';
            }
        },
        focus(i) {
            window.dispatchEvent(new CustomEvent('itrike:focus', { detail: i }));
        },
    }));
}
