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

export default function capellContentLockHeartbeat(config) {
    return {
        heartbeatUrl: config.heartbeatUrl ?? '',
        releaseUrl: config.releaseUrl ?? '',
        logoutUrl: config.logoutUrl ?? '',
        csrfToken: config.csrfToken ?? '',
        intervalMs: config.intervalMs ?? 30000,
        localDraftStorageKey: config.storageKey ?? '',
        localDraftSession: config.localDraftSession ?? '',
        localDraftRestoreConfirm: config.localDraftRestoreConfirm ?? '',
        localDraftDiscardConfirm: config.localDraftDiscardConfirm ?? '',
        localDraftUnavailableMessage: config.localDraftUnavailableMessage ?? '',
        localDraftUnavailable: false,
        localDraftChanged: false,
        localDraftChangedMessage: config.localDraftChangedMessage ?? '',
        localDraftGeneration: 0,
        recoveredDraftKey: null,
        recoveredDraftRaw: null,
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
        signedOut: false,
        readOnly: Boolean(config.initialConflict),
        canRequestTakeover: Boolean(config.initialConflict),
        released: false,
        draftsCleared: false,
        requestHookCleanup: null,

        init() {
            this.initialDataHash = this.dataHash()
            this.lastDurableDataHash = this.initialDataHash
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

                    succeed(() => {
                        this.queueLocalDraft()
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

            const queueDraft = () => this.queueLocalDraft()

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

        heartbeat() {
            if (this.released || this.heartbeatUrl === '') {
                return
            }

            const requestId = ++this.heartbeatRequestId

            window
                .fetch(this.heartbeatUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken,
                    },
                })
                .then((response) => {
                    if (requestId !== this.heartbeatRequestId) {
                        return
                    }

                    if (response.ok) {
                        this.clearHeartbeatState()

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
            if (typeof this.requestHookCleanup === 'function')
                this.requestHookCleanup()
            this.requestHookCleanup = null
        },

        startHeartbeat() {
            if (
                this.timer !== null ||
                this.heartbeatUrl === '' ||
                this.released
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
            if (this.draftsCleared === 'page') this.draftsCleared = false
            this.failedChecks = 0
            this.signedOut = false
            this.conflict = false
            this.permissionBlocked = false
            this.heartbeatUnavailable = false
            this.canRequestTakeover = false
            this.setReadOnly(false)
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
            this.form.setAttribute('aria-readonly', String(this.readOnly))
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
                        }),
                    )
                }
                this.lastDurableDataHash = this.dataHash(data)
                return true
            })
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
                            typeof draft?.savedAt === 'number' &&
                            Number.isFinite(draft.savedAt) &&
                            Date.now() - draft.savedAt > this.localDraftTtlMs
                        )
                            storage.removeItem(key)
                    } catch {
                        // Leave malformed entries for manual cleanup.
                    }
                }
                return true
            })
        },

        readStoredLocalDraft() {
            if (this.localDraftStorageKey === '') return null
            try {
                const storage = this.getLocalStorage()
                if (!storage) return null
                const prefix = `${this.localDraftStorageKey}:`
                const candidates = []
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
                        Date.now() - draft.savedAt > this.localDraftTtlMs
                    )
                        continue
                    candidates.push({ key, raw, draft })
                }
                candidates.sort(
                    (left, right) =>
                        left.draft.savedAt - right.draft.savedAt ||
                        left.key.localeCompare(right.key),
                )
                if (candidates.length === 0) return null
                this.recoveredDraftKey = candidates[0].key
                this.recoveredDraftRaw = candidates[0].raw
                return candidates[0].draft.data
            } catch {
                return null
            }
        },

        async restoreLocalDraft() {
            if (
                this.readOnly ||
                this.localDraft === null ||
                typeof this.$wire?.$set !== 'function'
            )
                return
            if (
                this.dataHash() !== this.initialDataHash &&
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
            this.$wire.$set('data', data)
            this.$nextTick(() => this.queueLocalDraft())
        },

        async discardLocalDraft() {
            if (!window.confirm(this.localDraftDiscardConfirm)) return
            if (await this.removeRecoveredDraft()) {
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
            const matching = this.saveSubmissions.filter(
                (entry) =>
                    entry.key === this.currentDraftKey() &&
                    entry.hash === this.initialDataHash,
            )
            if (matching.length === 0) return
            const observed = matching[0].raw
            if (
                observed === null ||
                matching.some((entry) => entry.raw !== observed)
            )
                return
            await this.withDraftLock(() => {
                const storage = this.getLocalStorage()
                if (storage === null) return false
                if (storage.getItem(this.currentDraftKey()) === observed) {
                    storage.removeItem(this.currentDraftKey())
                }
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
            return data === null ? null : JSON.stringify(data)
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
                    }),
                )
            } catch {
                this.localDraftUnavailable = true
            }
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

            if (this.releaseUrl === '') {
                return Promise.resolve()
            }

            const formData = new FormData()
            formData.append('_token', this.csrfToken)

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
