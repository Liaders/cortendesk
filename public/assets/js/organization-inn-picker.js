function organizationInnPicker(wire, url) {
    return {
        matches: [], existing: null, generation: 0, edits: 0,
        async lookup(inn) {
            const generation = ++this.generation;
            const edits = this.edits;
            this.matches = [];
            this.existing = null;
            if (!edits) wire.name = '';
            if (!/^(?:[0-9]{10}|[0-9]{12})$/.test(inn) || /^0+$/.test(inn)) return;
            const digit = weights => weights.reduce((sum, w, i) => sum + w * Number(inn[i]), 0) % 11 % 10;
            if (inn.length === 10) {
                if (digit([2,4,10,3,5,9,4,6,8]) !== Number(inn[9])) return;
            } else if (digit([7,2,4,10,3,5,9,4,6,8]) !== Number(inn[10]) ||
                       digit([3,7,2,4,10,3,5,9,4,6,8]) !== Number(inn[11])) return;
            try {
                const response = await fetch(url + '?inn=' + inn, {headers: {Accept: 'application/json'}});
                if (!response.ok) return;
                const data = await response.json();
                if (generation !== this.generation || !this.$el.isConnected) return;
                this.existing = data.existing;
                this.matches = data.suggestions;
                if (this.matches.length === 1 && !this.edits) wire.name = this.matches[0].name;
            } catch {
                // Keep manual creation available while the registry is offline.
            }
        }
    };
}
if (typeof module !== 'undefined') module.exports = organizationInnPicker;
