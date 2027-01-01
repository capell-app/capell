@php
    use Capell\Admin\Support\Publishing\SavingMoment;

    $draft = $this->creationRecovery;
    $version = $draft === null ? '' : "{$draft->id}, '{$draft->revision}', '{$draft->content_hash}'";
@endphp

<div
    x-data="{
        timer: null,
        form: null,
        handler: null,
        whenHidden: null,
        whenLeft: null,
        isKept: true,
        isTyped: false,
        init() {
            this.$nextTick(() => {
                this.form = document.querySelector('#form')
                if (! this.form) return
                this.handler = (event) => {
                    clearTimeout(this.timer)
                    this.isTyped = true
                    this.isKept = false
                    // Keeping a copy fills an empty title from the name, so a pause halfway, or a
                    // copy still due from the field before, would leave half of it there. Leaving
                    // the name counts as a change.
                    if (event.type === 'input' && event.target.id === 'form.name') return
                    this.timer = setTimeout(() => this.keep(), 750)
                }
                this.form.addEventListener('input', this.handler)
                this.form.addEventListener('change', this.handler)
            })
            this.whenHidden = () => {
                if (document.visibilityState === 'hidden' && this.isTyped) this.keep()
            }
            document.addEventListener('visibilitychange', this.whenHidden)
            this.whenLeft = () => this.isKept || window.capellKeepWordsOnLeave?.(this.$wire)
            window.addEventListener('pagehide', this.whenLeft)
        },
        keep() {
            clearTimeout(this.timer)
            this.isTyped = false
            this.$wire.$commit().then(
                () => {
                    this.isKept = ! this.isTyped
                    this.$dispatch('capell-work-kept')
                },
                () => {
                    this.$dispatch('capell-work-not-kept')
                    this.isTyped = true
                    clearTimeout(this.timer)
                    this.timer = setTimeout(() => this.keep(), 15000)
                },
            )
        },
        destroy() {
            clearTimeout(this.timer)
            this.form?.removeEventListener('input', this.handler)
            this.form?.removeEventListener('change', this.handler)
            document.removeEventListener('visibilitychange', this.whenHidden)
            window.removeEventListener('pagehide', this.whenLeft)
        },
    }"
>
    <x-capell-admin::kept-work-line
        :kept="$this->creationKeptAt === null ? null : __('capell-admin::page_saving.kept', ['time' => $this->creationKeptAt])"
        :problem="$this->creationNotKept"
    />
    @if ($draft)
        <x-capell-admin::unsaved-work
            :time="SavingMoment::say($draft->saved_at, $this->creationZone())"
            :continue="'restoreCreationRecovery(' . $version . ')'"
            :discard="'discardCreationRecovery(' . $version . ')'"
        />
    @endif
</div>
