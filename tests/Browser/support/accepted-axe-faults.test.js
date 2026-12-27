const assert = require('node:assert/strict')
const test = require('node:test')

const { withoutAccepted } = require('./accepted-axe-faults')

const fault = (id, ...places) => ({
    id,
    nodes: places.map((place) => ({ target: [place] })),
})

test('accepts the two buttons of the admin framework', () => {
    assert.deepEqual(
        withoutAccepted([
            fault('label-content-name-mismatch', 'button[title="Filter"]'),
            fault('target-size', '.fi-select-input-value-remove-btn'),
        ]),
        [],
    )
})

test('keeps the same fault in another place, and another fault in the same place', () => {
    const faults = [
        fault('target-size', '.capell-button'),
        fault('button-name', 'button[title="Filter"]'),
    ]

    assert.deepEqual(withoutAccepted(faults), faults)
    assert.deepEqual(
        withoutAccepted([
            fault(
                'target-size',
                '.fi-select-input-value-remove-btn',
                '.capell-button',
            ),
        ]),
        [fault('target-size', '.capell-button')],
    )
})
