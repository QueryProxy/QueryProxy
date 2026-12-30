/*
 * The two SQL editors of the migration editor (ADR-031): one for the `up`
 * script, one for the `down` script. Both come from the Query Studio's
 * factory, so they look and complete the same way; this component only binds
 * each one to its Livewire property. The views live in closure variables on
 * purpose: Alpine must not wrap a CodeMirror view in a reactive proxy.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('migrationEditor', (config) => {
        const editors = {};
        let noteTimer = null;

        return {
            formatNote: '',
            formatFailed: false,

            // `field` is the Livewire property the editor writes to; `label` names the editor for screen readers.
            mountEditor(element, field, label) {
                const view = window.createSqlEditor(
                    element,
                    this.$wire[field],
                    (value) => this.$wire.$set(field, value, false),
                    { onFormat: () => this.format(field) },
                );

                view.contentDOM.setAttribute('aria-label', label);
                view.setSqlContext({ driver: config.driver });
                editors[field] = view;
            },

            async format(field) {
                const result = await editors[field].formatDocument();

                this.formatFailed = !result.ok;
                this.formatNote = result.ok ? 'Formatted.' : result.message;

                clearTimeout(noteTimer);
                noteTimer = setTimeout(() => { this.formatNote = ''; }, 4000);
            },

            destroy() {
                clearTimeout(noteTimer);
                Object.values(editors).forEach((view) => view.destroy());
            },
        };
    });
});
