{{--
    For every edit or create screen with KeepsTypedWork. It asks the server to keep the form three seconds after the last
    change, and at once when the tab is hidden. The server leaves out a form that is as it was opened.
--}}
<div
    x-data="{
        timer: null,
        whenHidden: null,
        whenLeft: null,
        isKept: true,
        soon(wait = 3000) {
            this.isKept = false
            clearTimeout(this.timer)
            this.timer = setTimeout(() => this.keep(), wait)
        },
        typed(event) {
            if (! event.target.closest?.('.fi-modal')) this.soon()
        },
        keep() {
            clearTimeout(this.timer)
            this.timer = null
            // Signed out, nothing can be kept, and a late answer would end the new sign-in made in another tab.
            if (document.querySelector('[data-capell-signed-out][data-state=out]:not([hidden])')) {
                this.$dispatch('capell-work-not-kept')
                this.soon()
                return
            }
            $wire.keepTypedWork().then(
                () => {
                    this.isKept = this.timer === null
                    this.$dispatch('capell-work-kept')
                },
                () => {
                    this.$dispatch('capell-work-not-kept')
                    if (this.timer === null) this.soon(15000)
                },
            )
        },
        init() {
            const page = this.$el.closest('.fi-page') ?? document
            page.addEventListener('input', (event) => this.typed(event))
            page.addEventListener('change', (event) => this.typed(event))
            // A block that is moved and the words of a text editor change the form without an event.
            $wire.$watch('data', () => this.timer === null && this.soon())
            this.whenHidden = () => {
                if (document.visibilityState === 'hidden' && this.timer !== null) this.keep()
            }
            document.addEventListener('visibilitychange', this.whenHidden)
            this.whenLeft = () => this.isKept || window.capellKeepWordsOnLeave?.($wire, 'keepTypedWork')
            window.addEventListener('pagehide', this.whenLeft)
        },
        destroy() {
            clearTimeout(this.timer)
            document.removeEventListener('visibilitychange', this.whenHidden)
            window.removeEventListener('pagehide', this.whenLeft)
        },
    }"
    data-typed-work
>
    <x-capell-admin::kept-work-line
        :kept="$notice['kept']"
        :problem="$notice['problem']"
    />
</div>
