/**
 * Light / dark / system theme switch. public/theme-init.js applies the saved choice before the
 * page paints; this keeps it in sync when the user changes it or the device switches modes.
 */
export const THEME_KEY = 'itrike.portal.theme';
// Light until every portal page is converted (dark-mode phases 2-3), then 'system'.
export const DEFAULT_THEME = 'system';

const media = window.matchMedia('(prefers-color-scheme: dark)');

function read() {
    try {
        return localStorage.getItem(THEME_KEY) || DEFAULT_THEME;
    } catch (e) {
        return DEFAULT_THEME;
    }
}

function apply(choice) {
    const dark = choice === 'dark' || (choice === 'system' && media.matches);
    document.documentElement.classList.toggle('dark', dark);
    window.dispatchEvent(new CustomEvent('itrike:theme', { detail: { choice, dark } }));
}

export function registerThemeComponent(Alpine) {
    Alpine.data('themeSwitch', () => ({
        choice: read(),
        options: [
            { value: 'system', label: 'System', icon: 'ph-desktop' },
            { value: 'light', label: 'Light', icon: 'ph-sun' },
            { value: 'dark', label: 'Dark', icon: 'ph-moon' },
        ],
        init() {
            media.addEventListener('change', () => this.choice === 'system' && apply('system'));
        },
        set(value) {
            this.choice = value;
            try {
                localStorage.setItem(THEME_KEY, value);
            } catch (e) {
                /* private mode: the choice lasts for this page only */
            }
            apply(value);
        },
    }));
}
