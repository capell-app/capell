/**
 * What a person cannot reach on a narrow screen: visible elements that end beyond the right edge.
 *
 * The admin hides what sticks out, so the page has no sideways scroll bar to give the fault away.
 * An element inside a box that scrolls sideways, such as a wide table, can be reached and is left out.
 *
 * Runs in the browser: pass it to `page.evaluate()`.
 */
function elementsPastTheEdge() {
    const edge = document.documentElement.clientWidth
    const found = []

    for (const element of document.body.querySelectorAll('*')) {
        const box = element.getBoundingClientRect()
        const past = Math.round(box.right - edge)

        if (
            past <= 1 ||
            box.width <= 1 ||
            box.height <= 1 ||
            box.left >= edge
        ) {
            continue
        }

        if (
            !element.checkVisibility({
                opacityProperty: true,
                visibilityProperty: true,
            })
        ) {
            continue
        }

        let parent = element.parentElement
        while (
            parent &&
            !['auto', 'scroll'].includes(getComputedStyle(parent).overflowX)
        ) {
            parent = parent.parentElement
        }

        if (
            parent &&
            parent !== document.body &&
            parent !== document.documentElement
        ) {
            continue
        }

        const name = [element.tagName.toLowerCase(), ...element.classList]
            .slice(0, 3)
            .join('.')
        found.push(
            `${name} ends ${past}px past the edge: ${element.textContent.trim().replace(/\s+/g, ' ').slice(0, 60)}`,
        )
    }

    return found
}

module.exports = { elementsPastTheEdge }
