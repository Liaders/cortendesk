/* Private inputs stay outside Livewire snapshots. */
function devicePasswordPanel() {
    return {
        methods: [], busy: false, action: '', shown: '', message: '', browserUrl: '',
        sequence: 0, hideTimer: null,
        reset() {
            this.sequence++;
            clearTimeout(this.hideTimer);
            this.methods = [];
            this.browserUrl = this.action = this.shown = this.message = '';
            this.busy = false;
            if (this.$refs.account) this.$refs.account.value = '';
        },
        destroy() { this.reset(); },
        async post(url, body) {
            const response = await fetch(url, {
                method: 'POST', credentials: 'same-origin', mode: 'same-origin', redirect: 'error', cache: 'no-store',
                headers: {'Content-Type': 'application/json', Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content},
                body: JSON.stringify(body)
            });
            const data = await response.json();
            if (!response.ok) throw Object.assign(new Error(), data.error || {});
            return data;
        },
        async run(work) {
            if (this.busy) return;
            const seq = this.sequence;
            this.busy = true;
            const messages = JSON.parse(this.$root.dataset.messages);
            try { await work(seq, messages); }
            catch (e) {
                if (seq === this.sequence) {
                    if (e.code === 'confirmation_required') this.methods = e.methods;
                    this.message = messages[e.code] || messages.failed;
                }
            } finally { if (seq === this.sequence) this.busy = false; }
        },
        begin(action) {
            if (this.busy) return;
            this.reset();
            this.action = action;
            return this.run((seq, messages) => this.execute(seq, messages));
        },
        async execute(seq, messages) {
            const action = this.action;
            const url = this.$root.dataset.url.replace(/reveal$/, action);
            const body = action === 'save' ? {password: this.$refs.value.value} : {};
            const result = await this.post(url, body);
            if (seq !== this.sequence) return;
            if (action === 'copy') await navigator.clipboard.writeText(result.password);
            if (seq !== this.sequence) return;
            if (action === 'reveal') {
                this.shown = result.password;
                this.hideTimer = setTimeout(() => { this.shown = ''; }, 15000);
            }
            if (this.$refs.value) this.$refs.value.value = '';
            this.methods = [];
            this.message = messages[action] || '';
        },
        confirmLocal() {
            return this.run(async (seq, messages) => {
                const input = this.$refs.account;
                const password = input.value;
                input.value = '';
                await this.post(this.$root.dataset.confirm, {method: 'password', password});
                if (seq === this.sequence) await this.execute(seq, messages);
            });
        },
        confirmSso() {
            return this.run(async (seq, messages) => {
                const start = await this.post(this.$root.dataset.confirm, {method: 'oidc'});
                if (seq !== this.sequence) return;
                const url = new URL(start.browser_url);
                if (url.origin !== location.origin) throw new Error();
                this.browserUrl = url.href;
                this.message = messages.open_sso;
                const deadline = Date.now() + start.expires_in * 1000;
                try {
                    while (Date.now() < deadline) {
                        await new Promise(resolve => setTimeout(resolve, 2000));
                        if (seq !== this.sequence) return;
                        const result = await this.post(this.$root.dataset.result, {challenge_id: start.challenge_id});
                        if (seq !== this.sequence) return;
                        if (result.ok) return await this.execute(seq, messages);
                    }
                    throw new Error();
                } finally { if (seq === this.sequence) this.browserUrl = ''; }
            });
        }
    };
}
