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

/**
 * Alert chime. One shared AudioContext, unlocked on the first click or key press,
 * because browsers keep audio silent until the user has interacted with the page.
 */
const SOUND_KEY = 'itrike.portal.sos_sound';
let audioCtx = null;

function audio() {
    const Ctx = window.AudioContext || window.webkitAudioContext;
    if (!Ctx) return null;
    audioCtx ??= new Ctx();
    if (audioCtx.state === 'suspended') audioCtx.resume().catch(() => {});
    return audioCtx;
}

['pointerdown', 'keydown'].forEach((type) => window.addEventListener(type, () => audio(), { once: true, capture: true }));

// A soft bell: a sine with a quiet overtone, quick attack and a long fade.
function bell(ctx, out, freq, at, length = 1.1) {
    [[1, 1], [2.01, 0.25], [3.02, 0.08]].forEach(([mult, level]) => {
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.value = freq * mult;
        gain.gain.setValueAtTime(0.0001, at);
        gain.gain.exponentialRampToValueAtTime(level, at + 0.015);
        gain.gain.exponentialRampToValueAtTime(0.0001, at + length / mult);
        osc.connect(gain).connect(out);
        osc.start(at);
        osc.stop(at + length + 0.05);
    });
}

/** Two rising notes, played twice: noticeable without being harsh. */
export function chime() {
    try {
        const ctx = audio();
        if (!ctx || ctx.state !== 'running') return false;
        const out = ctx.createGain();
        out.gain.value = 0.22;
        const lowCut = ctx.createBiquadFilter();
        lowCut.type = 'highpass';
        lowCut.frequency.value = 180;
        out.connect(lowCut).connect(ctx.destination);
        const t = ctx.currentTime + 0.02;
        [0, 0.9].forEach((offset) => {
            bell(ctx, out, 659.25, t + offset); // E5
            bell(ctx, out, 987.77, t + offset + 0.18); // B5
        });
        return true;
    } catch (e) {
        return false;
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
        soundOn: localStorage.getItem(SOUND_KEY) !== 'off',
        soundBlocked: false,
        toggleSound() {
            this.soundOn = !this.soundOn;
            localStorage.setItem(SOUND_KEY, this.soundOn ? 'on' : 'off');
            if (this.soundOn) this.testSound();
        },
        testSound() {
            audio();
            this.soundBlocked = !chime();
        },
        init() {
            // Warn when the browser is still holding sound back; the first click clears it.
            setTimeout(() => (this.soundBlocked = this.soundOn && audioCtx?.state !== 'running'), 1500);
            window.addEventListener('pointerdown', () => setTimeout(() => (this.soundBlocked = false), 50), { once: true });
            window.Echo?.private('command-center').listen('.SosStatusChanged', () => this.refresh());
            setInterval(() => this.refresh(), POLL_MS);
        },
        async refresh() {
            try {
                const list = (await getJson(url)).incidents;
                if (list.some((i) => !this.known.has(i.id) && i.status === 'TRIGGERED') && this.soundOn) {
                    this.soundBlocked = !chime();
                }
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
