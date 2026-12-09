/**
 * Small portal components and helpers for Alpine's CSP build. That build reads x-data, x-text and
 * @click with its own parser instead of eval, so expressions in the views must stay simple: no
 * arrow functions, statements, `??`, `?.`, regular expressions or globals such as Math and
 * confirm. Anything more lives here, in plain JavaScript.
 */
export function registerPortalComponents(Alpine) {
    /** "A · B · C" from the parts that are set: x-text="$join([i.toda, i.age])". */
    Alpine.magic('join', () => (parts, separator = ' · ') => (parts || []).filter(Boolean).join(separator));

    /** Pesos with two decimals: x-text="$peso(fare)". */
    Alpine.magic('peso', () => (value) => '₱' + Number(value || 0).toFixed(2));

    /** Sign-in form: checks the number and password before sending. */
    Alpine.data('loginForm', ({ phone = '+639' } = {}) => ({
        phone,
        password: '',
        submitting: false,
        get phoneOk() {
            return /^\+639\d{9}$/.test(this.phone);
        },
        submit(event) {
            if (!this.phoneOk || !this.password) {
                event.preventDefault();
                this.$refs.hint.classList.remove('hidden');
            } else {
                this.submitting = true;
            }
        },
    }));

    /** Ad campaign form: live preview of the headline, image and advertiser. */
    Alpine.data('adForm', ({ title = '', body = '', cta = 'LINK', image = null } = {}) => ({
        title,
        body,
        cta,
        image,
        sponsor: '',
        init() {
            this.syncSponsor();
        },
        syncSponsor() {
            const option = this.$refs.adv?.selectedOptions[0];
            this.sponsor = option ? option.text : '';
        },
        pick(event) {
            const file = event.target.files[0];
            if (file) this.image = URL.createObjectURL(file);
        },
    }));

    /** A fare rule card: shows the fare for a sample distance as the numbers change. */
    Alpine.data('fareCard', ({ base = 0, dist = 0, rate = 0 } = {}) => ({
        base,
        dist,
        rate,
        km: 3,
        get sample() {
            const excess = Math.max(0, this.km * 1000 - Number(this.dist)) / 1000;
            return (Number(this.base) + excess * Number(this.rate)).toFixed(2);
        },
    }));

    /** TODA queue page: the move/remove dialog for one driver. */
    Alpine.data('queueManager', ({ baseUrl = '' } = {}) => ({
        manage: null,
        openManage(row, action) {
            this.manage = { row, action };
            this.$nextTick(() => this.$refs.reason?.focus());
        },
        close() {
            this.manage = null;
        },
        get action() {
            return this.manage ? this.manage.action : '';
        },
        get actionUrl() {
            if (!this.manage) return '';
            return `${baseUrl}/${this.manage.row.id}/${this.manage.action === 'remove' ? 'remove' : 'move'}`;
        },
        get title() {
            if (!this.manage) return '';
            const name = this.manage.row.driver_name;
            return this.manage.action === 'remove' ? `Remove ${name} from the queue` : `Move ${name} ${this.manage.action}`;
        },
        get where() {
            return this.manage ? `Currently #${this.manage.row.position} at ${this.manage.row.terminal_name}.` : '';
        },
    }));

    /** Reloads the page every few seconds while it is visible: x-data="autoReload(30)". */
    Alpine.data('autoReload', (seconds = 30) => ({
        timer: null,
        init() {
            this.timer = setInterval(() => {
                if (!document.hidden) window.location.reload();
            }, seconds * 1000);
        },
        destroy() {
            clearInterval(this.timer);
        },
    }));
}
