import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

/**
 * Laravel Echo over Reverb for the web portal (session-authenticated /broadcasting/auth).
 * Returns null when Reverb is not configured so pages fall back to polling.
 */
export function createEcho() {
    const key = import.meta.env.VITE_REVERB_APP_KEY;
    if (!key) return null;

    window.Pusher = Pusher;

    try {
        return new Echo({
            broadcaster: 'reverb',
            key,
            wsHost: import.meta.env.VITE_REVERB_HOST || window.location.hostname,
            wsPort: import.meta.env.VITE_REVERB_PORT ?? 8080,
            wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
            forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
            enabledTransports: ['ws', 'wss'],
            authEndpoint: '/broadcasting/auth',
            auth: { headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' } },
        });
    } catch (e) {
        console.warn('Realtime connection unavailable, using polling.', e);
        return null;
    }
}
