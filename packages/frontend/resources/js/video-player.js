// Capell's video player: the window over a page, the small player in its corner, the question
// before a film loads from YouTube or Vimeo, and what stands in for a film that cannot play.
//
// Loaded only by pages with a video, from this site and never inline. Stored pages are shared by
// all visitors, so each place carries every version as a <template> and this script picks one.
// Nothing is asked of YouTube or Vimeo before the visitor's yes. Without this script the picture
// is a plain link to the film.
;(() => {
    // Every place on a page loads this file, because a stored part of a page may be shown alone.
    const installed = Symbol.for('capell.video-player')
    if (window[installed]) return
    Object.defineProperty(window, installed, { value: true })

    const icons = {
        minimise:
            '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><path d="M4 12h5v5M16 8h-5V3" /></svg>',
        expand: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><path d="M9 3H4v5M11 17h5v-5" /></svg>',
        close: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><path d="M5 5l10 10M15 5L5 15" /></svg>',
        play: '<svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M6 4.5v11l9-5.5z" /></svg>',
        pause: '<svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M6 4h3v12H6zM11 4h3v12h-3z" /></svg>',
    }

    const services = {
        youtube: 'https://www.youtube-nocookie.com',
        vimeo: 'https://player.vimeo.com',
    }

    // How long a service's player may stay silent after its frame has loaded.
    const silence = 8000

    // --- What the visitor allows -------------------------------------------------------------

    // Services allowed with the button in a film's place. This lasts for the page and is never
    // written into the visitor's recorded choice, which covers more than one film.
    const allowedHere = new Set()

    const recorded = (service) => {
        const answer = window.CapellPrivacy?.allows?.(service)

        return answer === true || answer === false ? answer : null
    }

    // Whether the site has a cookie tool with a panel in which a choice can be changed.
    const hasChoices = () =>
        typeof window.CapellPrivacy?.open === 'function' &&
        window[Symbol.for('capell.privacy-runtime.default')] !== true

    /** @returns {'yes'|'no'|'ask'|'press'} press: no cookie tool, so pressing play is the yes */
    const permission = (service) => {
        if (!services[service]) return 'yes'

        const answer = recorded(service)
        if (answer === false) return 'no'
        if (answer === true || allowedHere.has(service)) return 'yes'

        return hasChoices() ? 'ask' : 'press'
    }

    // Whose servers the film comes from. A file on a service's own servers is asked about too.
    const purposeOf = (card) =>
        card?.dataset.filmPurpose ?? card?.dataset.filmProvider ?? 'file'

    // --- One film ----------------------------------------------------------------------------

    const webAddress = (value) => {
        try {
            const url = new URL(value, document.baseURI)

            return url.protocol === 'https:' || url.protocol === 'http:'
                ? url
                : null
        } catch {
            return null
        }
    }

    const wantsLessMotion = () =>
        window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true

    const post = (frame, origin, message) =>
        frame.contentWindow?.postMessage(JSON.stringify(message), origin)

    const readMessage = (data) => {
        if (data && typeof data === 'object') return data

        try {
            return JSON.parse(data)
        } catch {
            return null
        }
    }

    const createFile = (film, onFail) => {
        const video = document.createElement('video')
        video.controls = true
        video.playsInline = true
        video.preload = 'metadata'
        video.title = film.title
        if (film.poster) video.poster = film.poster

        const source = document.createElement('source')
        source.src = film.source
        if (film.type) source.type = film.type
        video.append(source, film.tracks.cloneNode(true))

        // A <source> that cannot be used says so itself; the element only does once it has played.
        source.addEventListener('error', onFail)
        video.addEventListener('error', onFail)

        return {
            element: video,
            start: () => {
                if (!wantsLessMotion()) video.play().catch(() => {})
            },
            pause: () => video.pause(),
            destroy: () => {
                source.removeEventListener('error', onFail)
                video.removeEventListener('error', onFail)
                video.pause()
                video.replaceChildren()
                video.removeAttribute('src')
                video.load()
            },
        }
    }

    const createFrame = (film, onFail) => {
        const service = film.provider
        const origin = services[service]
        const address = webAddress(film.source)
        if (!address || address.origin !== origin) return null

        if (!wantsLessMotion()) address.searchParams.set('autoplay', '1')
        if (service === 'youtube') {
            address.searchParams.set('enablejsapi', '1')
            address.searchParams.set('origin', window.location.origin)
        }

        const frame = document.createElement('iframe')
        frame.src = address.toString()
        frame.title = film.title
        frame.allow =
            'autoplay; encrypted-media; fullscreen; picture-in-picture'
        frame.allowFullscreen = true
        frame.referrerPolicy = 'strict-origin-when-cross-origin'

        let greeting = null
        let patience = null
        const stopWaiting = () => {
            window.clearInterval(greeting)
            window.clearTimeout(patience)
        }

        // The service's own player says whether the film can be played; its script is not needed.
        const listen = (event) => {
            if (event.source !== frame.contentWindow || event.origin !== origin)
                return

            const message = readMessage(event.data)
            if (!message) return

            if (message.event === 'error' || message.event === 'onError') {
                // Vimeo also reports what is not about the film, such as a refused autoplay.
                if (
                    service === 'youtube' ||
                    /^(NotFound|Privacy|Password|Unplayable)/.test(
                        message.data?.name ?? '',
                    )
                ) {
                    stopWaiting()
                    onFail()

                    return
                }
            }

            stopWaiting()

            if (service === 'vimeo' && message.event === 'ready') {
                post(frame, origin, {
                    method: 'addEventListener',
                    value: 'error',
                })
            }
        }
        window.addEventListener('message', listen)

        frame.addEventListener('load', () => {
            const greet = () => {
                if (service === 'youtube') {
                    post(frame, origin, {
                        event: 'listening',
                        id: 1,
                        channel: 'widget',
                    })
                    post(frame, origin, {
                        event: 'command',
                        func: 'addEventListener',
                        args: ['onError'],
                        id: 1,
                        channel: 'widget',
                    })
                } else {
                    post(frame, origin, { method: 'ping' })
                }
            }

            stopWaiting()
            greet()
            greeting = window.setInterval(greet, 500)
            patience = window.setTimeout(() => {
                stopWaiting()
                onFail()
            }, silence)
        })

        return {
            element: frame,
            start: () => {},
            pause: () =>
                post(
                    frame,
                    origin,
                    service === 'youtube'
                        ? { event: 'command', func: 'pauseVideo', args: [] }
                        : { method: 'pause' },
                ),
            destroy: () => {
                stopWaiting()
                window.removeEventListener('message', listen)
                frame.remove()
            },
        }
    }

    const createPlayer = (film, onFail) => {
        let failed = false
        const failOnce = () => {
            if (failed) return
            failed = true
            onFail()
        }

        return film.provider === 'file'
            ? createFile(film, failOnce)
            : createFrame(film, failOnce)
    }

    const readFilm = (card) => ({
        provider: card.dataset.filmProvider,
        source: card.dataset.filmSource,
        type: card.dataset.filmType ?? '',
        title: card.dataset.filmTitle ?? '',
        poster: card.querySelector('img')?.src ?? '',
        tracks:
            card.parentElement?.querySelector('template[data-film-tracks]')
                ?.content ?? document.createDocumentFragment(),
    })

    const formatTime = (seconds) => {
        if (!Number.isFinite(seconds) || seconds < 0) return '0:00'

        const total = Math.floor(seconds)

        return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, '0')}`
    }

    // --- The window and the corner player ----------------------------------------------------

    // One dialog on the body for the whole page. The window and the corner are two looks of the
    // same element: moving a frame to another parent would load it again.
    const createDock = () => {
        const make = (tag, name) => {
            const element = document.createElement(tag)
            element.setAttribute(`data-film-dock${name}`, '')

            return element
        }
        const makeButton = (name, icon) => {
            const button = make('button', `-${name}`)
            button.type = 'button'
            button.innerHTML = icons[icon]

            return button
        }

        const dialog = make('dialog', '')
        const backdrop = make('div', '-backdrop')
        const shell = make('div', '-shell')
        const stage = make('div', '-stage')
        const still = make('img', '-still')
        still.alt = ''
        const bar = make('div', '-bar')
        const title = make('p', '-title')
        const minimiseButton = makeButton('minimise', 'minimise')
        const expandButton = makeButton('expand', 'expand')
        const closeButton = makeButton('close', 'close')
        const controls = make('div', '-controls')
        const playButton = makeButton('play', 'pause')
        const seek = make('input', '-seek')
        seek.type = 'range'
        seek.min = '0'
        seek.max = '0'
        seek.step = '0.1'
        seek.value = '0'
        const time = make('span', '-time')

        bar.append(title, minimiseButton, expandButton, closeButton)
        controls.append(playButton, seek, time)
        shell.append(stage, still, bar, controls)
        dialog.append(backdrop, shell)

        let player = null
        let video = null
        let words = {}
        let place = null
        let returnTo = null
        let scrollY = 0
        let scrubbing = false

        const isWindow = () => dialog.dataset.filmDock === 'window'

        const lockPage = (locked) => {
            const { style } = document.body

            if (locked) {
                scrollY = window.scrollY
                style.position = 'fixed'
                style.top = `-${scrollY}px`
                style.width = '100%'
                document.documentElement.setAttribute(
                    'data-film-window-open',
                    '',
                )

                return
            }

            if (!document.documentElement.hasAttribute('data-film-window-open'))
                return

            style.position = ''
            style.top = ''
            style.width = ''
            document.documentElement.removeAttribute('data-film-window-open')
            window.scrollTo({ top: scrollY, behavior: 'instant' })
        }

        const sync = () => {
            if (!video) return

            const duration = Number.isFinite(video.duration)
                ? video.duration
                : 0
            if (!scrubbing) {
                seek.max = String(duration)
                seek.value = String(video.currentTime)
            }
            time.textContent = `${formatTime(video.currentTime)} / ${formatTime(duration)}`
            seek.setAttribute('aria-valuetext', time.textContent)
            const icon = video.paused ? 'play' : 'pause'
            if (playButton.dataset.icon !== icon) {
                playButton.dataset.icon = icon
                playButton.innerHTML = icons[icon]
                playButton.setAttribute('aria-label', words[icon] ?? '')
            }
        }

        const showWindow = () => {
            if (dialog.open) dialog.close()
            dialog.dataset.filmDock = 'window'
            lockPage(true)
            dialog.showModal()
        }

        const minimise = () => {
            if (!dialog.open || !isWindow()) return

            dialog.close()
            lockPage(false)
            dialog.dataset.filmDock = 'corner'
            dialog.show()
            expandButton.focus({ preventScroll: true })
        }

        const expand = () => {
            if (!dialog.open || isWindow()) return

            showWindow()
            minimiseButton.focus({ preventScroll: true })
        }

        const stop = () => {
            player?.destroy()
            player = null
            video = null
            place = null
            stage.replaceChildren()
        }

        const close = ({ restoreFocus = true } = {}) => {
            if (dialog.open) dialog.close()
            lockPage(false)
            stop()
            // The card may have been replaced while the film played in the corner.
            if (restoreFocus) returnTo?.()?.focus?.({ preventScroll: true })
            returnTo = null
        }

        const open = (film, root, texts, onFail, focusAfter) => {
            const next = createPlayer(film, () => {
                close({ restoreFocus: false })
                onFail()
            })
            if (!next) return onFail()

            // A second film takes the place of the one that is open.
            stop()
            words = texts
            place = root
            returnTo = focusAfter
            player = next
            video = film.provider === 'file' ? next.element : null
            title.textContent = film.title
            dialog.setAttribute('aria-label', film.title)
            minimiseButton.setAttribute('aria-label', words.minimise ?? '')
            expandButton.setAttribute('aria-label', words.expand ?? '')
            closeButton.setAttribute('aria-label', words.close ?? '')
            seek.setAttribute('aria-label', words.seek ?? '')
            delete playButton.dataset.icon
            dialog.toggleAttribute('data-film-dock-service', video === null)
            controls.hidden = video === null
            still.hidden = film.poster === ''
            if (film.poster) still.src = film.poster
            else still.removeAttribute('src')

            stage.append(next.element)
            if (video) {
                for (const name of [
                    'loadedmetadata',
                    'timeupdate',
                    'play',
                    'pause',
                ]) {
                    video.addEventListener(name, sync)
                }
                sync()
            }

            showWindow()
            closeButton.focus({ preventScroll: true })
            next.start()
        }

        backdrop.addEventListener('click', minimise)
        minimiseButton.addEventListener('click', minimise)
        expandButton.addEventListener('click', expand)
        closeButton.addEventListener('click', () => close())
        playButton.addEventListener('click', () => {
            if (!video) return
            if (video.paused) video.play().catch(() => {})
            else video.pause()
        })
        seek.addEventListener('pointerdown', () => {
            scrubbing = true
        })
        for (const name of ['pointerup', 'pointercancel']) {
            seek.addEventListener(name, () => {
                scrubbing = false
            })
        }
        seek.addEventListener('input', () => {
            if (video) video.currentTime = Number(seek.value)
        })
        // Escape makes the window small first; in the corner it closes the film.
        dialog.addEventListener('cancel', (event) => {
            event.preventDefault()
            minimise()
        })
        dialog.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape') return
            event.preventDefault()
            event.stopPropagation()
            if (isWindow()) minimise()
            else close()
        })

        document.body.append(dialog)

        return {
            open,
            close,
            pause: () => player?.pause(),
            place: () => place,
            isConnected: () => dialog.isConnected,
        }
    }

    let dock = null
    const theDock = () => {
        // A page swapped in without a reload brings a new body.
        if (!dock?.isConnected()) {
            dock?.close({ restoreFocus: false })
            dock = createDock()
        }

        return dock
    }

    // --- A place on the page -----------------------------------------------------------------

    const places = new Map()

    const pauseOthers = (except) => {
        for (const [root, place] of places) {
            if (!root.isConnected) {
                place.stop()
                places.delete(root)
            } else if (place !== except) {
                place.pause()
            }
        }
    }

    const createPlace = (root) => {
        const show = root.querySelector('[data-film-show]')
        const note = root.querySelector('[data-film-note]')
        const own = [...show.childNodes]
        const part = (name) =>
            root
                .querySelector(`:scope > template[data-film-part="${name}"]`)
                ?.content.cloneNode(true) ?? null

        let words = {}
        try {
            words = JSON.parse(root.dataset.filmWords || '{}')
        } catch {
            words = {}
        }

        // The film that was chosen, or the standard one where the page has only that.
        const startsWith = root.dataset.filmShows
        const failed = { video: false, standard: false }
        let shown = startsWith
        let inPlace = null

        // Read once: while the film plays in its place, its card is not on the page.
        const service =
            startsWith === 'video'
                ? purposeOf(show.querySelector('[data-film-play]'))
                : 'file'

        const stop = () => {
            if (!inPlace) return
            // The picture comes back, so the film can be shown again later.
            inPlace.element.replaceWith(inPlace.card)
            inPlace.destroy()
            inPlace = null
        }

        const fill = (content, remark = null) => {
            stop()
            if (content) show.replaceChildren(content)
            else show.replaceChildren()
            note.replaceChildren()
            if (remark) note.append(remark)
            for (const button of root.querySelectorAll('[data-film-choice]')) {
                button.hidden = !hasChoices()
            }
            watchStill()
        }

        const wanted = () => {
            if (startsWith === 'video') {
                const refused = permission(service) === 'no'
                if (!failed.video && !refused) return 'video'

                const reason = refused ? 'refused' : 'unreachable'

                return !failed.standard &&
                    root.querySelector(
                        ':scope > template[data-film-part="standard"]',
                    )
                    ? `standard-${reason}`
                    : reason
            }

            return startsWith === 'standard' && failed.standard
                ? 'picture'
                : startsWith
        }

        const update = () => {
            const next = wanted()
            if (next === shown) return

            shown = next
            if (next === startsWith) {
                const content = document.createDocumentFragment()
                content.append(...own)
                fill(content)
            } else if (next.startsWith('standard-')) {
                fill(
                    part('standard'),
                    part(`${next.slice('standard-'.length)}-note`),
                )
            } else {
                fill(part(next))
                // Nothing left to show: the page closes up.
                root.hidden = show.childElementCount === 0
            }
        }

        const which = () =>
            shown === 'video'
                ? 'video'
                : shown.startsWith('standard')
                  ? 'standard'
                  : null

        const fail = (name, moveFocus) => {
            failed[name] = true
            update()
            if (moveFocus) focusPlace()
        }

        const focusPlace = () =>
            (
                show.querySelector('a, button:not([hidden])') ??
                note.querySelector('a, button:not([hidden])')
            )?.focus({ preventScroll: true })

        // A film without a picture shows its first moment, which also tells whether it is there.
        function watchStill() {
            const still = show.querySelector('[data-film-play] video')
            const name = which()
            if (!still || !name) return
            if (still.error) fail(name, false)
            else
                still.addEventListener(
                    'error',
                    () => {
                        if (still.isConnected) fail(name, false)
                    },
                    { once: true },
                )
        }

        const play = (card) => {
            const film = readFilm(card)
            const name = which()
            if (!name) return

            pauseOthers(api)
            if (root.dataset.filmOpens === 'window') {
                theDock().open(
                    film,
                    root,
                    words,
                    () => fail(name, true),
                    () => show.querySelector('a, button'),
                )

                return
            }

            dock?.close({ restoreFocus: false })
            const player = createPlayer(film, () => fail(name, true))
            if (!player) return fail(name, true)

            stop()
            inPlace = { ...player, card }
            card.replaceWith(player.element)
            player.element.focus({ preventScroll: true })
            player.start()
        }

        const ask = () => {
            const question = part('ask')
            if (!question) return
            shown = 'ask'
            fill(question)
            show.querySelector('[data-film-allow]')?.focus({
                preventScroll: true,
            })
        }

        const press = (card) => {
            const name = purposeOf(card)
            const answer = permission(name)
            if (answer === 'ask') return ask()
            if (answer === 'no') return update()
            // A site without a cookie tool: pressing play is the yes.
            if (answer === 'press') allowedHere.add(name)
            play(card)
        }

        root.addEventListener('click', (event) => {
            const target = event.target.closest?.(
                '[data-film-play], [data-film-allow], [data-film-choice], [data-film-read]',
            )
            if (!target || !root.contains(target)) return

            if (target.matches('[data-film-play]')) {
                // Somebody who asks for a new tab gets one.
                if (event.ctrlKey || event.metaKey || event.shiftKey) return
                event.preventDefault()
                press(target)
            } else if (target.matches('[data-film-allow]')) {
                allowedHere.add(service)
                update()
                const card = show.querySelector('[data-film-play]')
                if (card) press(card)
                for (const [, place] of places) place.update()
            } else if (target.matches('[data-film-choice]')) {
                window.CapellPrivacy?.open?.()
            } else {
                const transcript = root.querySelector(
                    ':scope > [data-film-transcript]',
                )
                if (!transcript) return
                transcript.open = true
                transcript.querySelector('summary')?.focus()
            }
        })

        const api = {
            update,
            stop,
            pause: () => inPlace?.pause(),
            // A no that comes while a film from the service is open closes it.
            consentChanged: () => {
                if (permission(service) === 'no') {
                    if (dock?.place() === root && which() === 'video') {
                        dock.close({ restoreFocus: false })
                    }
                }
                update()
            },
        }

        update()
        watchStill()
        root.dataset.filmReady = ''

        return api
    }

    const start = (scope) => {
        const root = scope instanceof Element ? scope : document
        const found = [...root.querySelectorAll('[data-film]')]
        if (root !== document && root.matches('[data-film]')) found.push(root)

        for (const element of found) {
            if (!places.has(element)) {
                places.set(element, createPlace(element))
            }
        }
        for (const [element, place] of places) {
            if (!element.isConnected) {
                place.stop()
                places.delete(element)
            }
        }
    }

    document.addEventListener('capell:privacy-consent-changed', () => {
        for (const service of Object.keys(services)) {
            if (recorded(service) === false) allowedHere.delete(service)
        }
        for (const place of places.values()) place.consentChanged()
    })
    document.addEventListener('capell:content-ready', (event) =>
        start(event.target),
    )
    document.addEventListener('livewire:navigated', () => start(document))

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => start(document), {
            once: true,
        })
    } else {
        start(document)
    }
})()
