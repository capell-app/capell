/**
 * Faults in buttons of the admin framework that Capell cannot mend from its side. Each is accepted
 * by its rule and its place, so the same rule still turns the check red anywhere else.
 */
const ACCEPTED = [
    {
        rule: 'label-content-name-mismatch',
        at: 'button[title="Filter"]',
        // Its badge shows how many filters are in use. The button is read out as "Filter", so
        // nobody is stopped: only the number is missing from the name.
        why: 'the number on the filter button is not part of its name',
    },
    {
        rule: 'target-size',
        at: '.fi-select-input-value-remove-btn',
        // 16 by 16 pixels. It has a name and answers to the keyboard, and the list itself offers
        // another choice.
        why: 'the button that clears a choice is smaller than 24 by 24 pixels',
    },
]

/** The faults that are left once the accepted places are taken out. */
function withoutAccepted(violations) {
    return violations
        .map((violation) => ({
            ...violation,
            nodes: violation.nodes.filter(
                ({ target }) =>
                    !ACCEPTED.some(
                        ({ rule, at }) =>
                            rule === violation.id && at === target.join(' '),
                    ),
            ),
        }))
        .filter(({ nodes }) => nodes.length > 0)
}

module.exports = { withoutAccepted }
