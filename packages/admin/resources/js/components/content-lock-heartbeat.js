import { personOfPage } from '../filament/person-of-page.js'
import { contentOf, printOfWords } from '../filament/words.js'

// Only for read-only actions (opening history, say): never mark a control that changes the page.
const CONTENT_LOCK_EXEMPT_SELECTOR = '[data-capell-content-lock-exempt]'

// The last entry finds a text box that locking turned off: its contenteditable is then
// "false", so the two before it no longer match and unlocking would pass it by.
const CONTENT_LOCK_CONTROL_SELECTOR = [
    'input',
    'textarea',
    'select',
    'button',
    '[contenteditable="true"]',
    '[contenteditable=""]',
    '[data-capell-content-lock-original-contenteditable]',
].join(', ')

// One failed check is often a blip, so the editor only stops for the second in a row.
const FAILED_CHECKS_BEFORE_LOCK = 2

// The page draws this part of itself again after a button, and what starts then must know that the page was let go.
const letGoOn = new Map()
const letGoOf = (screen) => {
    if (!letGoOn.has(screen)) letGoOn.set(screen, { is: false, hash: null })

    return letGoOn.get(screen)
}

export default function capellContentLockHeartbeat(config) {
    return {
        // Raise this, and the number content-lock-heartbeat.blade.php asks for, when the notices there
        // read something new from this script. A page with an older script then asks for a reload.
        noticeVersion: 2,
        heartbeatUrl: config.heartbeatUrl ?? '',
        releaseUrl: config.releaseUrl ?? '',
        logoutUrl: config.logoutUrl ?? '',
        csrfToken: config.csrfToken ?? '',
        intervalMs: config.intervalMs ?? 30000,
        localDraftStorageKey: config.storageKey ?? '',
        localDraftSession: config.localDraftSession ?? '',
        localDraftRestoreConfirm: config.localDraftRestoreConfirm ?? '',
        // The page's draft has a colleague's words in it, so the question comes also when nothing was typed here yet.
        localDraftRestoreAlwaysAsks: Boolean(
            config.localDraftRestoreAlwaysAsks,
        ),
        localDraftDiscardConfirm: config.localDraftDiscardConfirm ?? '',
        localDraftUnavailableMessage: config.localDraftUnavailableMessage ?? '',
        localDraftUnavailable: false,
        localDraftChanged: false,
        localDraftChangedMessage: config.localDraftChangedMessage ?? '',
        // The page editor reopens with the copy its last visit left; other editors do not autosave.
        offersOwnCopy: Boolean(config.offersOwnCopy),
        pageVersion: config.pageVersion ?? null,
        keptOnServerAt: config.keptOnServerAt ?? null,
        keptOnServerPrint: config.keptOnServerPrint ?? null,
        keptOnServerTab: config.keptOnServerTab ?? null,
        localDraftOlderMessage: config.localDraftOlderMessage ?? '',
        localDraftOwnOlderMessage: config.localDraftOwnOlderMessage ?? '',
        autosavedHash: null,
        restoredDraft: false,
        notSavedTemplate: config.notSavedMessage ?? '',
        notSavedHelp: config.notSavedHelp ?? '',
        newerSaveTemplate: config.newerSaveMessage ?? '',
        newerOwnSaveTemplate: config.newerOwnSaveMessage ?? '',
        newerSaveHelp: config.newerSaveHelp ?? '',
        reloadLabel: config.reloadLabel ?? '',
        copyTextLabel: config.copyTextLabel ?? '',
        textCopiedMessage: config.textCopiedMessage ?? '',
        copyTextFailedMessage: config.copyTextFailedMessage ?? '',
        copiedMessage: '',
        uncopiedText: '',
        localDraftGeneration: 0,
        recoveredDraftKey: null,
        recoveredDraftRaw: null,
        recoveredDraftOrigin: { version: null, tab: null, recordSavedAt: null },
        formSelector: config.formSelector ?? '#form',
        localDraftDebounceMs: config.localDraftDebounceMs ?? 750,
        localDraftTtlMs: config.localDraftTtlMs ?? 86400000,
        localDraftVersion: config.localDraftVersion ?? 1,
        localDraftAvailableMessage: config.localDraftAvailableMessage ?? '',
        localDraftRestoreLabel: config.localDraftRestoreLabel ?? '',
        localDraftDiscardLabel: config.localDraftDiscardLabel ?? '',
        contentLockReadOnlyMessage: config.contentLockReadOnlyMessage ?? '',
        contentLockHeldByMessage: config.contentLockHeldByMessage ?? '',
        contentLockPermissionMessage: config.contentLockPermissionMessage ?? '',
        contentLockUnavailableMessage:
            config.contentLockUnavailableMessage ?? '',
        contentLockTakeoverLabel: config.contentLockTakeoverLabel ?? '',
        timer: null,
        localDraftTimer: null,
        form: null,
        formObserver: null,
        logoutForm: null,
        logoutSubmitHandler: null,
        logoutPending: false,
        initialDataHash: null,
        lastDurableDataHash: null,
        saveSubmissions: [],
        localDraft: null,
        localDraftAvailable: false,
        heartbeatRequestId: 0,
        conflict: Boolean(config.initialConflict),
        permissionBlocked: false,
        heartbeatUnavailable: false,
        failedChecks: 0,
        pageGone: false,
        signedOut: false,
        readOnly: Boolean(config.initialConflict),
        canRequestTakeover: Boolean(config.initialConflict),
        released: false,
        keepsLock: false,
        // Sent for review: the page is let go until something is typed here again.
        letGo: { is: false, hash: null },
        isGone: false,
        heartbeatUnderWay: null,
        draftsCleared: false,
        requestHookCleanup: null,

        init() {
            this.initialDataHash = this.dataHash()
            if (this.$wire?.$id) this.letGo = letGoOf(this.$wire.$id)
            this.lastDurableDataHash = this.initialDataHash
            this.setAsideOwnCopy()
            this.localDraft = this.readStoredLocalDraft()
            this.localDraftAvailable = this.localDraft !== null
            this.cleanupExpiredLocalDrafts()
            this.applyReadOnly()

            if (typeof this.$wire?.$hook === 'function') {
                this.$wire.$hook('commit', ({ commit, succeed, fail }) => {
                    const calls = Array.isArray(commit?.calls)
                        ? commit.calls
                        : []
                    const isSave = calls.some((call) => this.isSaveCall(call))

                    if (isSave) {
                        const submission = this.captureSaveSubmission()
                        this.saveSubmissions.push(submission)
                        const forget = () => {
                            this.saveSubmissions = this.saveSubmissions.filter(
                                (entry) => entry !== submission,
                            )
                        }
                        succeed(forget)
                        if (typeof fail === 'function')
                            fail((failure) => {
                                forget()
                                // Livewire 3 reports the status here; newer
                                // versions report it through the request hook.
                                const status = failure?.status
                                if (this.isSessionGoneStatus(status))
                                    this.handleSessionGone()
                                else if (status === 403) this.handleAccessLost()
                            })
                        return
                    }

                    const autosavedAt = this.$wire.autosavedAt
                    const hash = this.dataHash()
                    succeed(() => {
                        const { isFormKept } = this.$wire
                        // The page editor's server says whether it holds its form as it stands. An editor
                        // that does not say so only shows when it last kept something.
                        if (isFormKept === undefined) {
                            if (this.$wire.autosavedAt !== autosavedAt)
                                this.markAutosaved(hash)
                        } else if (isFormKept)
                            this.markAutosaved(
                                this.dataHash(
                                    this.clone(
                                        this.$wire.__instance.canonical.data,
                                    ),
                                ),
                            )
                        this.queueLocalDraft()
                        this.holdAgainIfChanged()
                        this.heartbeat()
                    })
                })
            }

            this.$nextTick(() => {
                this.bindForm()
                this.bindLogoutForm()
            })

            if (typeof window.Livewire?.hook === 'function') {
                // Any Livewire request answered 401 or 419 means the whole
                // session is gone, whichever component sent it.
                this.requestHookCleanup = window.Livewire.hook(
                    'request',
                    ({ fail }) => {
                        if (typeof fail !== 'function') return
                        fail(({ status } = {}) => {
                            if (this.isSessionGoneStatus(status))
                                this.handleSessionGone()
                        })
                    },
                )
            }

            this.heartbeat()
            this.startHeartbeat()

            // An answer that leads to the sign-in screen says the same as a refused one.
            window.addEventListener('capell-signed-out', () =>
                this.handleSessionGone(),
            )

            // Release only when the page really goes: beforeunload also fires
            // when the editor starts to close the tab and then chooses to stay.
            window.addEventListener('pagehide', () => {
                this.release(true)
            })

            // A page restored from the back-forward cache let its lock go on
            // the way out, so take it back, or go read-only if it was taken.
            window.addEventListener('pageshow', (event) => {
                if (event?.persisted) this.retake()
            })
        },

        retake() {
            if (!this.released) {
                return
            }

            this.released = false
            this.startHeartbeat()
            this.heartbeat()
        },

        bindForm() {
            if (this.form !== null) {
                return
            }

            this.form = document.querySelector(this.formSelector)

            if (!this.form) {
                return
            }

            const queueDraft = (event) => {
                this.queueLocalDraft()
                // A field that a script draws again sends these as well, and nobody typed in it.
                if (event?.isTrusted) this.holdAgain()
                else this.holdAgainIfChanged()
            }

            this.form.addEventListener('input', queueDraft)
            this.form.addEventListener('change', queueDraft)

            if (window.MutationObserver) {
                this.formObserver = new MutationObserver(() => {
                    if (this.readOnly) {
                        this.applyReadOnly()
                    }
                })
                this.formObserver.observe(this.form, {
                    childList: true,
                    subtree: true,
                })
            }

            this.applyReadOnly()
        },

        bindLogoutForm() {
            if (this.logoutForm !== null || this.logoutUrl === '') {
                return
            }

            this.logoutForm =
                Array.from(document.forms).find(
                    (form) => form.action === this.logoutUrl,
                ) ?? null

            if (this.logoutForm === null) {
                return
            }

            this.logoutSubmitHandler = (event) => {
                if (this.logoutPending) {
                    event.preventDefault()

                    return
                }

                // Unsaved edits must not outlive the session in this browser.
                // The server keeps its own copy of every edit made so far.
                this.clearLocalDrafts('user')

                if (this.released) {
                    return
                }

                event.preventDefault()
                this.logoutPending = true

                this.release().finally(() => {
                    this.logoutForm?.removeEventListener(
                        'submit',
                        this.logoutSubmitHandler,
                    )
                    this.logoutForm?.requestSubmit()
                })
            }

            this.logoutForm.addEventListener('submit', this.logoutSubmitHandler)
        },

        // Somebody else who signs in in this browser neither takes the lock nor opens the editor again.
        personHeader() {
            const person = personOfPage()

            return person ? { 'X-Capell-Person': person } : {}
        },

        heartbeat() {
            if (
                this.isGone ||
                this.released ||
                this.letGo.is ||
                this.heartbeatUrl === ''
            ) {
                return
            }

            const requestId = ++this.heartbeatRequestId

            this.heartbeatUnderWay = window
                .fetch(this.heartbeatUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken,
                        ...this.personHeader(),
                    },
                })
                .then((response) => {
                    if (requestId !== this.heartbeatRequestId) {
                        return
                    }

                    if (response.ok) {
                        this.clearHeartbeatState()
                        this.startHeartbeat()

                        return
                    }

                    if (response.status === 409) {
                        this.setConflict()
                        this.showLockHolder(response, requestId)

                        return
                    }

                    if (this.isSessionGoneStatus(response.status)) {
                        this.handleSessionGone()

                        return
                    }

                    if (response.status === 403) {
                        this.handleAccessLost()

                        return
                    }

                    this.countFailedCheck()

                    if (response.status === 404 && this.heartbeatUnavailable)
                        this.handlePageGone()
                })
                .catch(() => {
                    if (requestId === this.heartbeatRequestId) {
                        this.countFailedCheck()
                    }
                })
        },

        countFailedCheck() {
            this.failedChecks++

            if (this.failedChecks >= FAILED_CHECKS_BEFORE_LOCK) {
                this.setUnavailable()
            }
        },

        isSessionGoneStatus(status) {
            return status === 401 || status === 419
        },

        // The session ended: nothing this browser kept for the user may stay.
        handleSessionGone() {
            this.clearLocalDrafts('user')
            this.signedOut = true
            this.setUnavailable()
        },

        // The page was deleted. Asking again would get the same answer for ever.
        handlePageGone() {
            this.pageGone = true
            window.clearInterval(this.timer)
            this.timer = null
        },

        // The user may no longer edit this page: drop what was kept for it.
        handleAccessLost() {
            this.clearLocalDrafts('page')
            this.setPermissionBlocked()
        },

        // 'page' covers this page's drafts; 'user' every page editor draft
        // kept for the signed-in user. Storage keys are
        // capell:page-editor:<user>:<record>:<locale>[:...].
        draftKeyPrefixes(scope) {
            const prefixes = [this.localDraftStorageKey]
            if (scope === 'user') {
                const [vendor, area, user] =
                    this.localDraftStorageKey.split(':')
                if (vendor === 'capell' && area === 'page-editor' && user)
                    prefixes.push(`capell:page-editor:${user}`)
            }
            return prefixes
        },

        clearLocalDrafts(scope) {
            // Only a page-scoped clear (lost access) can end again.
            if (this.draftsCleared !== 'user') this.draftsCleared = scope
            this.localDraftGeneration++
            if (this.localDraftTimer !== null) {
                window.clearTimeout(this.localDraftTimer)
                this.localDraftTimer = null
            }
            this.localDraft = null
            this.localDraftAvailable = false
            this.recoveredDraftKey = null
            this.recoveredDraftRaw = null

            if (this.localDraftStorageKey === '') return
            const storage = this.getLocalStorage()
            if (!storage) return
            try {
                const prefixes = this.draftKeyPrefixes(scope)
                const keys = Array.from(
                    { length: storage.length },
                    (_, index) => storage.key(index),
                )
                for (const key of keys) {
                    if (
                        prefixes.some(
                            (prefix) =>
                                key === prefix || key?.startsWith(`${prefix}:`),
                        )
                    )
                        storage.removeItem(key)
                }
            } catch {
                this.localDraftUnavailable = true
            }
        },

        destroy() {
            // Its checks would hold the page for a tab that has let it go, or has left it.
            this.isGone = true
            this.stop()
            if (typeof this.requestHookCleanup === 'function')
                this.requestHookCleanup()
            this.requestHookCleanup = null
        },

        startHeartbeat() {
            if (
                this.timer !== null ||
                this.heartbeatUrl === '' ||
                this.released ||
                this.letGo.is
            ) {
                return
            }

            this.timer = window.setInterval(() => {
                this.heartbeat()
            }, this.intervalMs)
        },

        setConflict() {
            this.failedChecks = 0
            this.signedOut = false
            this.conflict = true
            this.permissionBlocked = false
            this.heartbeatUnavailable = false
            this.canRequestTakeover = true
            this.setReadOnly(true)
        },

        // Names the editor who now holds the lock, from the heartbeat's 409 reply, so the
        // banner reads "Sam is editing this page" rather than a generic message.
        showLockHolder(response, requestId) {
            if (
                this.contentLockHeldByMessage === '' ||
                typeof response?.json !== 'function'
            )
                return
            Promise.resolve()
                .then(() => response.json())
                .then((body) => {
                    if (
                        requestId !== this.heartbeatRequestId ||
                        !this.conflict ||
                        typeof body?.holder !== 'string' ||
                        body.holder === ''
                    )
                        return
                    this.contentLockReadOnlyMessage =
                        this.contentLockHeldByMessage.replace(
                            ':name',
                            body.holder,
                        )
                })
                .catch(() => {})
        },

        setPermissionBlocked() {
            this.failedChecks = 0
            this.signedOut = false
            this.conflict = false
            this.permissionBlocked = true
            this.heartbeatUnavailable = false
            this.canRequestTakeover = false
            this.setReadOnly(true)
        },

        setUnavailable() {
            this.conflict = false
            this.permissionBlocked = false
            this.heartbeatUnavailable = true
            this.canRequestTakeover = false
            this.setReadOnly(true)
        },

        clearHeartbeatState() {
            const wasReadOnly = this.readOnly
            if (this.draftsCleared === 'page') this.draftsCleared = false
            this.failedChecks = 0
            this.pageGone = false
            this.signedOut = false
            this.conflict = false
            this.permissionBlocked = false
            this.heartbeatUnavailable = false
            this.canRequestTakeover = false
            this.setReadOnly(false)
            // The editor saves what it could not save meanwhile.
            if (wasReadOnly) this.$dispatch?.('content-lock-free')
        },

        clearConflict() {
            this.clearHeartbeatState()
            this.startHeartbeat()
            this.heartbeat()
        },

        setReadOnly(readOnly) {
            this.readOnly = readOnly
            this.applyReadOnly()
        },

        applyReadOnly() {
            if (!this.form) {
                return
            }

            this.form.toggleAttribute(
                'data-capell-content-lock-read-only',
                this.readOnly,
            )
            this.applyInert()
            // A form cannot be announced as read-only: the notice above it is an alert and says why.
            // aria-disabled on the form would also disable its exempt controls for assistive technology.
            this.form.setAttribute(
                'aria-disabled',
                String(
                    this.readOnly &&
                        !this.form.querySelector(CONTENT_LOCK_EXEMPT_SELECTOR),
                ),
            )

            this.form
                .querySelectorAll(CONTENT_LOCK_CONTROL_SELECTOR)
                .forEach((control) => {
                    if (control.closest(CONTENT_LOCK_EXEMPT_SELECTOR)) {
                        return
                    }

                    if (this.readOnly) {
                        if (
                            control.dataset
                                .capellContentLockOriginalDisabled === undefined
                        ) {
                            control.dataset.capellContentLockOriginalDisabled =
                                String(Boolean(control.disabled))
                        }

                        if ('disabled' in control) {
                            control.disabled = true
                        }

                        if (control.hasAttribute('contenteditable')) {
                            if (
                                control.dataset
                                    .capellContentLockOriginalContenteditable ===
                                undefined
                            ) {
                                control.dataset.capellContentLockOriginalContenteditable =
                                    control.getAttribute('contenteditable') ??
                                    ''
                            }

                            control.setAttribute('contenteditable', 'false')
                        }

                        return
                    }

                    if (
                        control.dataset.capellContentLockOriginalDisabled ===
                        'false'
                    ) {
                        control.disabled = false
                    }

                    delete control.dataset.capellContentLockOriginalDisabled

                    if (
                        control.dataset
                            .capellContentLockOriginalContenteditable !==
                        undefined
                    ) {
                        control.setAttribute(
                            'contenteditable',
                            control.dataset
                                .capellContentLockOriginalContenteditable,
                        )
                        delete control.dataset
                            .capellContentLockOriginalContenteditable
                    }
                })
        },

        // Read-only mode makes the form inert, except for controls marked
        // data-capell-content-lock-exempt (read-only actions such as Version
        // history). Inert is set on every subtree that holds no exempt control,
        // so an exempt control and its ancestors stay usable.
        applyInert() {
            this.form
                .querySelectorAll('[data-capell-content-lock-inert]')
                .forEach((element) => {
                    element.removeAttribute('inert')
                    delete element.dataset.capellContentLockInert
                })
            this.form.removeAttribute('inert')

            if (!this.readOnly) {
                return
            }

            if (!this.form.querySelector(CONTENT_LOCK_EXEMPT_SELECTOR)) {
                this.form.setAttribute('inert', '')

                return
            }

            const markInert = (parent) => {
                Array.from(parent.children).forEach((child) => {
                    if (child.matches(CONTENT_LOCK_EXEMPT_SELECTOR)) {
                        return
                    }

                    if (child.querySelector(CONTENT_LOCK_EXEMPT_SELECTOR)) {
                        markInert(child)

                        return
                    }

                    child.setAttribute('inert', '')
                    child.dataset.capellContentLockInert = ''
                })
            }

            markInert(this.form)
        },

        notSavedMessage() {
            const name = this.$wire?.notSavedBecauseOf
            return name ? this.notSavedTemplate.replace(':name', name) : ''
        },

        newerSaveMessage() {
            const ownSaveAt = this.$wire?.newerOwnSaveAt
            if (ownSaveAt)
                return this.newerOwnSaveTemplate.replace(':time', ownSaveAt)
            const name = this.$wire?.newerSaveBy
            return name ? this.newerSaveTemplate.replace(':name', name) : ''
        },

        // Why the server refused this person's words, while they are still on screen to copy.
        refusal() {
            if (this.conflict) return this.notSavedMessage()
            return this.readOnly ? '' : this.newerSaveMessage()
        },

        async copyText() {
            const text = this.formText()
            const copied = await this.writeToClipboard(text)
            this.uncopiedText = copied ? '' : text
            this.copiedMessage = copied
                ? this.textCopiedMessage
                : this.copyTextFailedMessage
        },

        // What the person can read in the form: its text fields and text boxes, in page order.
        formText() {
            return Array.from(
                this.form?.querySelectorAll(
                    'input:not([type]), input[type="text"], textarea, .ProseMirror, .tox-tinymce iframe',
                ) ?? [],
            )
                .filter(
                    (field) =>
                        !field.parentElement?.closest('.ProseMirror') &&
                        !field.nextElementSibling?.matches('.tox-tinymce'),
                )
                .map((field) => {
                    if (field.matches('input, textarea')) return field.value
                    const body = field.matches('iframe')
                        ? field.contentDocument?.body
                        : field
                    return body?.innerText ?? ''
                })
                .map((text) => text.trim())
                .filter((text) => text !== '')
                .join('\n\n')
        },

        // The clipboard API needs HTTPS or localhost; a plain HTTP admin copies the older way.
        async writeToClipboard(text) {
            try {
                await window.navigator.clipboard.writeText(text)
                return true
            } catch {
                const field = document.createElement('textarea')
                field.value = text
                document.body.append(field)
                field.select()
                try {
                    return document.execCommand('copy')
                } catch {
                    return false
                } finally {
                    field.remove()
                }
            }
        },

        requestTakeover() {
            if (
                !this.canRequestTakeover ||
                typeof this.$wire?.mountAction !== 'function'
            ) {
                return
            }

            this.$wire.mountAction('take-over-content-lock')
        },

        queueLocalDraft() {
            if (this.readOnly || this.released || this.draftsCleared) {
                return
            }

            if (this.localDraftTimer !== null) {
                window.clearTimeout(this.localDraftTimer)
            }

            this.localDraftTimer = window.setTimeout(() => {
                this.persistLocalDraft()
                this.localDraftTimer = null
            }, this.localDraftDebounceMs)
        },

        getLocalStorage() {
            try {
                const storage = window.localStorage ?? null
                if (storage === null) this.localDraftUnavailable = true
                return storage
            } catch {
                this.localDraftUnavailable = true
                return null
            }
        },

        async withDraftLock(callback) {
            // Browsers offer Web Locks only on HTTPS and localhost. On a plain
            // HTTP admin, such as a local .test host, the draft is still kept:
            // the write runs straight away, as one tab's storage calls never
            // interleave, and only the cross-tab ordering is lost.
            if (!window.navigator?.locks?.request) {
                try {
                    return await callback()
                } catch {
                    this.localDraftUnavailable = true
                    return false
                }
            }
            try {
                return await window.navigator.locks.request(
                    `capell-draft:${this.localDraftStorageKey}`,
                    callback,
                )
            } catch {
                this.localDraftUnavailable = true
                return false
            }
        },

        async persistLocalDraft() {
            const data = this.currentData()
            const key = this.currentDraftKey()
            const generation = this.localDraftGeneration
            if (this.draftsCleared || key === '' || !this.getLocalStorage())
                return
            await this.withDraftLock(() => {
                if (generation !== this.localDraftGeneration) return false
                const storage = this.getLocalStorage()
                if (storage === null) return false
                if (
                    data === null ||
                    this.dataHash(data) === this.initialDataHash
                ) {
                    storage.removeItem(key)
                } else {
                    storage.setItem(
                        key,
                        JSON.stringify({
                            version: this.localDraftVersion,
                            data,
                            savedAt: Date.now(),
                            revision: this.draftRevision(),
                            ...this.originOfWords(),
                            autosaved:
                                this.dataHash(data) === this.autosavedHash,
                        }),
                    )
                }
                this.lastDurableDataHash = this.dataHash(data)
                return true
            })
        },

        // The server now holds these words, so the browser's copy of them is not offered again.
        markAutosaved(hash) {
            if (this.autosavedHash === hash && !this.restoredDraft) return
            this.autosavedHash = hash
            if (this.dataHash() === hash) this.persistLocalDraft()
            if (this.restoredDraft) {
                this.restoredDraft = false
                this.removeRecoveredDraft().then(() =>
                    this.refreshRecoveredDraft(),
                )
            }
        },

        pageVersionNow() {
            return this.$wire?.pageVersionOpen ?? this.pageVersion
        },

        // Closing the tab just after typing leaves words the server never got under this
        // editor's own key, which typing now would overwrite. Keep them under a key of their own.
        setAsideOwnCopy() {
            if (!this.offersOwnCopy) return
            try {
                const storage = this.getLocalStorage()
                const key = this.currentDraftKey()
                const raw = storage?.getItem(key) ?? null
                if (raw === null) return
                const draft = JSON.parse(raw)
                if (
                    draft.autosaved === false &&
                    this.dataHash(draft.data) !== this.initialDataHash &&
                    !this.hasEmergencyCopy(storage, draft.data)
                )
                    storage.setItem(
                        `${this.localDraftStorageKey}:emergency:${this.draftRevision()}`,
                        raw,
                    )
                storage.removeItem(key)
            } catch {
                // An unreadable copy stays where it is.
            }
        },

        hasEmergencyCopy(storage, data) {
            return Array.from({ length: storage.length }, (_, index) =>
                storage.key(index),
            )
                .filter((key) =>
                    key?.startsWith(`${this.localDraftStorageKey}:emergency:`),
                )
                .some(
                    (key) =>
                        this.dataHash(JSON.parse(storage.getItem(key)).data) ===
                        this.dataHash(data),
                )
        },

        // crypto.randomUUID needs HTTPS or localhost; a plain HTTP admin gets
        // a revision from the clock and Math.random, which only has to differ
        // between this tab's own saves.
        draftRevision() {
            if (typeof window.crypto?.randomUUID === 'function')
                return window.crypto.randomUUID()
            return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`
        },

        currentDraftKey() {
            if (this.localDraftStorageKey === '') return ''
            return this.localDraftSession === ''
                ? this.localDraftStorageKey
                : `${this.localDraftStorageKey}:${this.localDraftSession}`
        },

        async cleanupExpiredLocalDrafts() {
            if (this.localDraftStorageKey === '' || !this.getLocalStorage())
                return
            await this.withDraftLock(() => {
                const storage = this.getLocalStorage()
                const prefix = `${this.localDraftStorageKey}:`
                const keys = Array.from(
                    { length: storage.length },
                    (_, index) => storage.key(index),
                )
                for (const key of keys) {
                    if (!(
                        key === this.localDraftStorageKey ||
                        key?.startsWith(prefix)
                    ))
                        continue
                    try {
                        const draft = JSON.parse(storage.getItem(key))
                        if (
                            this.isStored(draft) ||
                            (typeof draft?.savedAt === 'number' &&
                                Number.isFinite(draft.savedAt) &&
                                Date.now() - draft.savedAt >
                                    this.localDraftTtlMs)
                        )
                            storage.removeItem(key)
                    } catch {
                        // Leave malformed entries for manual cleanup.
                    }
                }
                return true
            })
        },

        // The page holds exactly these words, so there is nothing in this copy to bring back.
        isStored(draft) {
            return (
                draft?.version === this.localDraftVersion &&
                typeof draft.data === 'object' &&
                draft.data !== null &&
                this.dataHash(draft.data) === this.initialDataHash
            )
        },

        readStoredLocalDraft() {
            if (this.localDraftStorageKey === '') return null
            try {
                const storage = this.getLocalStorage()
                if (!storage) return null
                const prefix = `${this.localDraftStorageKey}:`
                const candidates = []
                const offeredByServer = []
                for (let index = 0; index < storage.length; index++) {
                    const key = storage.key(index)
                    if (
                        key === this.currentDraftKey() ||
                        !(
                            key === this.localDraftStorageKey ||
                            key?.startsWith(prefix)
                        )
                    )
                        continue
                    const raw = storage.getItem(key)
                    let draft
                    try {
                        draft = JSON.parse(raw)
                    } catch {
                        continue
                    }
                    if (
                        !draft ||
                        draft.version !== this.localDraftVersion ||
                        typeof draft.data !== 'object' ||
                        draft.data === null ||
                        typeof draft.savedAt !== 'number' ||
                        !Number.isFinite(draft.savedAt) ||
                        draft.savedAt > Date.now() ||
                        Date.now() - draft.savedAt > this.localDraftTtlMs ||
                        this.isStored(draft)
                    )
                        continue
                    if (this.isOfferedByServer(draft)) offeredByServer.push(key)
                    else candidates.push({ key, raw, draft })
                }
                offeredByServer.forEach((key) => storage.removeItem(key))
                const offered = this.withoutEarlierCopies(storage, candidates)
                offered.sort(
                    (left, right) =>
                        (left.draft.savedAt - right.draft.savedAt) *
                            (this.offersOwnCopy ? -1 : 1) ||
                        left.key.localeCompare(right.key),
                )
                this.sayWhoAsksFirst(offered[0]?.draft.savedAt ?? null)
                if (offered.length === 0) return null
                const { pageVersion } = offered[0].draft
                this.recoveredDraftOrigin = {
                    version: pageVersion ?? null,
                    tab: offered[0].draft.tab ?? null,
                    recordSavedAt: offered[0].draft.recordSavedAt ?? null,
                }
                if (
                    typeof pageVersion === 'number' &&
                    pageVersion !== this.pageVersionNow()
                )
                    this.localDraftAvailableMessage =
                        this.olderCopyMessage(pageVersion) ||
                        this.localDraftAvailableMessage
                this.recoveredDraftKey = offered[0].key
                this.recoveredDraftRaw = offered[0].raw
                return offered[0].draft.data
            } catch {
                return null
            }
        },

        // The page already offers these words from the server, or newer ones of the same tab. A copy made after that
        // counts only when the server had said it holds the same words: otherwise it has words nobody else has.
        isOfferedByServer(draft) {
            if (this.keptOnServerAt === null) return false
            if (
                this.keptOnServerPrint !== null &&
                printOfWords(draft.data) === this.keptOnServerPrint
            )
                return true
            const isOtherTab =
                Boolean(draft.tab && this.keptOnServerTab) &&
                draft.tab !== this.keptOnServerTab

            return (
                !isOtherTab &&
                draft.savedAt >= this.keptOnServerAt - 10000 &&
                draft.savedAt <=
                    this.keptOnServerAt + (draft.autosaved === true ? 2000 : 0)
            )
        },

        // What a copy says of itself: the tab it was typed in, and what the page stood at when its words were begun.
        originOfWords() {
            return {
                pageVersion: this.$wire?.wordsBeganOn ?? this.pageVersionNow(),
                tab: this.$wire?.scratchDraftContext ?? null,
                recordSavedAt: this.$wire?.wordsBeganAfterSaveAt ?? null,
            }
        },

        // One tab can leave more than one copy, and only its last words are asked about.
        withoutEarlierCopies(storage, candidates) {
            return candidates.filter(({ key, draft }) => {
                const isEarlier =
                    Boolean(draft.tab) &&
                    candidates.some(
                        (other) =>
                            other.draft.tab === draft.tab &&
                            other.draft.savedAt > draft.savedAt,
                    )
                if (isEarlier) storage.removeItem(key)
                return !isEarlier
            })
        },

        // The server and this browser can each hold words. One question at a time, for the newer ones first.
        sayWhoAsksFirst(savedAt) {
            if (!this.offersOwnCopy) return
            const page = window.document?.documentElement
            if (!page) return
            const isAsked = savedAt !== null && this.keptOnServerAt !== null
            const isBrowsers = savedAt > this.keptOnServerAt
            page.classList.toggle(
                'capell-browser-asks-first',
                isAsked && isBrowsers,
            )
            page.classList.toggle(
                'capell-server-asks-first',
                isAsked && !isBrowsers,
            )
        },

        // Publishing the page oneself is not somebody else's save.
        olderCopyMessage(pageVersion) {
            return pageVersion >=
                (this.$wire?.otherVersionOpen ?? Number.POSITIVE_INFINITY)
                ? this.localDraftOwnOlderMessage
                : this.localDraftOlderMessage
        },

        async restoreLocalDraft() {
            if (
                this.readOnly ||
                this.localDraft === null ||
                typeof this.$wire?.$set !== 'function'
            )
                return
            if (
                (this.localDraftRestoreAlwaysAsks ||
                    this.dataHash() !== this.initialDataHash) &&
                !window.confirm(this.localDraftRestoreConfirm)
            )
                return
            const data = this.clone(this.localDraft)
            if (data === null) return
            const current = await this.withDraftLock(
                () =>
                    this.recoveredDraftKey !== null &&
                    this.getLocalStorage()?.getItem(this.recoveredDraftKey) ===
                        this.recoveredDraftRaw,
            )
            if (!current) {
                if (!this.localDraftUnavailable) {
                    this.refreshRecoveredDraft()
                    this.localDraftChanged = true
                }
                return
            }
            // The page editor's server puts the copy back, so the blocks it replaces leave the screen first.
            if (this.offersOwnCopy) {
                // Refused, the copy is the only place these words are, so it stays and is offered again.
                const { version, tab, recordSavedAt } =
                    this.recoveredDraftOrigin
                if (
                    (await this.$wire.restoreBrowserCopy(
                        data,
                        version,
                        tab,
                        recordSavedAt,
                    )) !== true
                )
                    return
            } else this.$wire.$set('data', data)
            this.restoredDraft = true
            this.$nextTick(() => {
                this.queueLocalDraft()
                if (this.offersOwnCopy) this.$wire.autosave?.()
            })
        },

        async discardLocalDraft() {
            if (!window.confirm(this.localDraftDiscardConfirm)) return
            const { tab } = this.recoveredDraftOrigin
            if (await this.removeRecoveredDraft()) {
                // The server's earlier words of that tab go first, so that they are not asked about next.
                if (this.offersOwnCopy && tab)
                    await this.$wire.discardBrowserCopy?.(tab)
                this.refreshRecoveredDraft()
            } else if (!this.localDraftUnavailable) {
                this.refreshRecoveredDraft()
                this.localDraftChanged = true
            }
        },

        async removeRecoveredDraft() {
            return this.withDraftLock(() => {
                if (
                    this.recoveredDraftKey === null ||
                    this.getLocalStorage()?.getItem(this.recoveredDraftKey) !==
                        this.recoveredDraftRaw
                )
                    return false
                this.getLocalStorage()?.removeItem(this.recoveredDraftKey)
                return true
            })
        },

        refreshRecoveredDraft() {
            this.recoveredDraftKey = null
            this.recoveredDraftRaw = null
            this.localDraft = this.readStoredLocalDraft()
            this.localDraftAvailable = this.localDraft !== null
        },

        changeDraftSession(context) {
            if (
                typeof context !== 'string' ||
                context === '' ||
                context === this.localDraftSession
            )
                return
            this.localDraftGeneration++
            if (this.localDraftTimer !== null) {
                window.clearTimeout(this.localDraftTimer)
                this.localDraftTimer = null
            }
            this.localDraftSession = context
            this.lastDurableDataHash = null
            this.refreshRecoveredDraft()
            this.queueLocalDraft()
        },

        isSaveCall(call) {
            // The page editor saves from header actions: the primary button
            // (Publish or Save changes) and Save draft, a package's draft save,
            // and a package's Publish or Submit for review, which save first.
            const names = [
                'save',
                'saveDraft',
                'saveAsDraft',
                'saveAsDraftWithLocation',
                'publish',
                'submitPageForReview',
            ]
            if (call?.method === 'save' || names.includes(call?.method))
                return true
            if (call?.method === 'mountAction')
                return names.includes(call?.params?.[0])
            if (call?.method === 'callMountedAction') {
                const actions = this.$wire?.mountedActions
                return (
                    Array.isArray(actions) &&
                    names.includes(actions.at(-1)?.name)
                )
            }
            return false
        },

        captureSaveSubmission() {
            const key = this.currentDraftKey()
            let raw = null
            try {
                raw = this.getLocalStorage()?.getItem(key) ?? null
            } catch {
                this.localDraftUnavailable = true
            }
            return { key, raw, hash: this.dataHash() }
        },

        async markEditorSaved(acknowledgedData) {
            const acknowledged = this.clone(acknowledgedData)
            if (acknowledged === null || typeof acknowledged !== 'object') {
                this.queueLocalDraft()
                return
            }

            this.initialDataHash = this.dataHash(acknowledged)
            this.localDraftGeneration++
            if (this.localDraftTimer !== null) {
                window.clearTimeout(this.localDraftTimer)
                this.localDraftTimer = null
            }
            const currentHash = this.dataHash()
            if (currentHash !== this.initialDataHash) {
                this.queueLocalDraft()
                return
            }

            this.lastDurableDataHash = this.initialDataHash
            // The copy is out of date if it is as it was when the save was sent, or holds what was
            // sent: the server tidies what it saves, so its answer alone would not match. Any
            // other copy holds words of its own.
            const submissions = this.saveSubmissions.filter(
                (entry) => entry.key === this.currentDraftKey(),
            )
            await this.withDraftLock(() => {
                const storage = this.getLocalStorage()
                if (storage === null) return false
                const key = this.currentDraftKey()
                const raw = storage.getItem(key)
                if (raw === null) return true
                const hash = this.dataHash(JSON.parse(raw).data)
                if (
                    hash === this.initialDataHash ||
                    submissions.some(
                        (entry) => entry.raw === raw || entry.hash === hash,
                    )
                )
                    storage.removeItem(key)
                return true
            })
        },

        currentData() {
            if (typeof this.$wire?.data === 'undefined') {
                return null
            }

            return this.clone(this.$wire.data)
        },

        dataHash(data = this.currentData()) {
            return data === null ? null : JSON.stringify(contentOf(data))
        },

        clone(data) {
            try {
                return JSON.parse(JSON.stringify(data))
            } catch {
                return null
            }
        },

        saveEmergencyDraft() {
            const storage = this.getLocalStorage()
            const data = this.currentData()
            if (
                this.draftsCleared ||
                storage === null ||
                this.localDraftStorageKey === '' ||
                data === null ||
                this.dataHash(data) === this.initialDataHash
            )
                return

            try {
                const revision = this.draftRevision()
                const key = `${this.localDraftStorageKey}:emergency:${revision}`
                if (storage.getItem(key) !== null) {
                    this.localDraftUnavailable = true
                    return
                }
                // Each emergency key is immutable; other sessions never write to it.
                storage.setItem(
                    key,
                    JSON.stringify({
                        version: this.localDraftVersion,
                        data,
                        savedAt: Date.now(),
                        revision,
                        ...this.originOfWords(),
                    }),
                )
            } catch {
                this.localDraftUnavailable = true
            }
        },

        // The work is with somebody else now. This tab stays open and can be typed in, but holds the page no longer.
        async letGoOfPage() {
            if (this.released || this.readOnly) return
            this.letGo.is = true
            this.letGo.hash = this.dataHash()
            this.heartbeatRequestId++
            this.stop()
            // A check that left before this takes the page again on its way, so it is answered first.
            await this.heartbeatUnderWay
            if (!this.letGo.is || this.releaseUrl === '') return
            const formData = new FormData()
            formData.append('_token', this.csrfToken)
            const person = personOfPage()
            if (person) formData.append('_capell_person', person)
            await window
                .fetch(this.releaseUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    body: formData,
                })
                .catch(() => {})
            // Typed while the page was being let go: it is taken again after that.
            if (!this.letGo.is) {
                const { isGone } = this
                this.isGone = false
                this.heartbeat()
                this.isGone = isGone
            }
        },

        // Somebody types on: the page is theirs again, or the answer says who has it now.
        holdAgain() {
            if (this.isGone || !this.letGo.is) return
            this.letGo.is = false
            this.startHeartbeat()
            this.heartbeat()
            // It may have been saved or published meanwhile, and then they hear so before they write more.
            this.$wire?.lookForNewerSave?.()
        },

        // A choice in a list, a tag or a picture is no typing, so the form is compared as well.
        holdAgainIfChanged() {
            if (this.letGo.is && this.dataHash() !== this.letGo.hash)
                this.holdAgain()
        },

        // Letting go while the page reloads would let the person just taken over from have it back.
        keepLockForReload() {
            this.keepsLock = true
        },

        release(useBeacon = false) {
            if (this.released) {
                return Promise.resolve()
            }

            if (this.localDraftTimer !== null) {
                window.clearTimeout(this.localDraftTimer)
                this.localDraftTimer = null
                this.persistLocalDraft()
            }
            if (this.dataHash() !== this.lastDurableDataHash) {
                this.saveEmergencyDraft()
            }

            this.released = true
            this.stop()

            if (this.releaseUrl === '' || this.keepsLock) {
                return Promise.resolve()
            }

            const formData = new FormData()
            formData.append('_token', this.csrfToken)
            const person = personOfPage()
            if (person) formData.append('_capell_person', person)

            if (useBeacon && navigator.sendBeacon) {
                navigator.sendBeacon(this.releaseUrl, formData)

                return Promise.resolve()
            }

            return window
                .fetch(this.releaseUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    keepalive: true,
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken,
                        ...this.personHeader(),
                    },
                    body: formData,
                })
                .catch(() => {})
        },

        stop() {
            if (this.timer === null) {
                return
            }

            window.clearInterval(this.timer)
            this.timer = null
        },
    }
}
