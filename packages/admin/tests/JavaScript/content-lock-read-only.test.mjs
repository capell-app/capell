import assert from 'node:assert/strict'
import test from 'node:test'
import capellContentLockHeartbeat from '../../resources/js/components/content-lock-heartbeat.js'

// A small stand-in for the DOM: just enough of Element for applyReadOnly()
// (attributes, dataset, children and the selectors the component uses).
const kebab = (name) => name.replace(/[A-Z]/g, (c) => '-' + c.toLowerCase())

class FakeElement {
    constructor(tagName, attributes = {}, children = []) {
        this.tagName = tagName.toUpperCase()
        this.attributes = new Map(Object.entries(attributes))
        this.children = []
        this.parentElement = null
        if (['BUTTON', 'INPUT', 'SELECT', 'TEXTAREA'].includes(this.tagName)) {
            this.disabled = false
        }
        this.dataset = new Proxy(
            {},
            {
                get: (_, key) =>
                    this.attributes.get('data-' + kebab(String(key))),
                set: (_, key, value) => {
                    this.attributes.set(
                        'data-' + kebab(String(key)),
                        String(value),
                    )
                    return true
                },
                deleteProperty: (_, key) => {
                    this.attributes.delete('data-' + kebab(String(key)))
                    return true
                },
            },
        )
        children.forEach((child) => this.append(child))
    }

    append(child) {
        child.parentElement = this
        this.children.push(child)
    }

    hasAttribute(name) {
        return this.attributes.has(name)
    }

    getAttribute(name) {
        return this.attributes.has(name) ? this.attributes.get(name) : null
    }

    setAttribute(name, value) {
        this.attributes.set(name, String(value))
    }

    removeAttribute(name) {
        this.attributes.delete(name)
    }

    toggleAttribute(name, force) {
        if (force) {
            this.setAttribute(name, '')
        } else {
            this.removeAttribute(name)
        }
    }

    matches(selectorList) {
        return selectorList.split(',').some((raw) => {
            const selector = raw.trim()
            const attribute = selector.match(/^\[([\w-]+)(?:="([^"]*)")?\]$/)
            if (attribute) {
                return attribute[2] === undefined
                    ? this.hasAttribute(attribute[1])
                    : this.getAttribute(attribute[1]) === attribute[2]
            }
            return this.tagName === selector.toUpperCase()
        })
    }

    descendants() {
        return this.children.flatMap((child) => [child, ...child.descendants()])
    }

    querySelectorAll(selector) {
        return this.descendants().filter((element) => element.matches(selector))
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] ?? null
    }

    closest(selector) {
        let element = this
        while (element) {
            if (element.matches(selector)) {
                return element
            }
            element = element.parentElement
        }
        return null
    }

    isInert() {
        return this.closest('[inert]') !== null
    }
}

const editorForm = () => {
    const titleInput = new FakeElement('input')
    const saveButton = new FakeElement('button')
    const historyButton = new FakeElement('button', {
        'data-version-history-link': '',
    })
    const historyWrapper = new FakeElement(
        'div',
        { 'data-capell-content-lock-exempt': '' },
        [historyButton],
    )
    const publishPanel = new FakeElement('div', {}, [
        new FakeElement('div', {}, [saveButton]),
        historyWrapper,
    ])
    const form = new FakeElement('form', { id: 'form' }, [
        new FakeElement('div', {}, [titleInput]),
        publishPanel,
    ])

    return { form, titleInput, saveButton, historyButton }
}

const component = (form, readOnly) => {
    const lock = capellContentLockHeartbeat({ initialConflict: readOnly })
    lock.form = form

    return lock
}

test('read-only mode leaves the version history link usable and locks the rest of the form', () => {
    const { form, titleInput, saveButton, historyButton } = editorForm()

    component(form, true).applyReadOnly()

    assert.equal(historyButton.disabled, false)
    assert.equal(historyButton.isInert(), false)
    assert.equal(titleInput.disabled, true)
    assert.equal(titleInput.isInert(), true)
    assert.equal(saveButton.disabled, true)
    assert.equal(saveButton.isInert(), true)
    assert.equal(form.hasAttribute('data-capell-content-lock-read-only'), true)
})

test('leaving read-only mode removes every inert mark it added and re-enables the controls', () => {
    const { form, titleInput, saveButton, historyButton } = editorForm()
    const lock = component(form, true)
    lock.applyReadOnly()

    lock.setReadOnly(false)

    assert.equal(form.querySelectorAll('[inert]').length, 0)
    assert.equal(form.hasAttribute('inert'), false)
    assert.equal(titleInput.disabled, false)
    assert.equal(saveButton.disabled, false)
    assert.equal(historyButton.disabled, false)
})

test('a form with no exempt control is made inert as a whole', () => {
    const input = new FakeElement('input')
    const form = new FakeElement('form', { id: 'form' }, [
        new FakeElement('div', {}, [input]),
    ])

    component(form, true).applyReadOnly()

    assert.equal(form.hasAttribute('inert'), true)
    assert.equal(input.disabled, true)
})
