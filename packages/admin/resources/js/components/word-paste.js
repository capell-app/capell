/**
 * Text pasted from a word processor, made into what a page can hold: its lists become lists, its
 * main heading steps down under the page's own, and pictures that stayed on the writer's computer
 * are taken out and counted. The rest is left to the text box.
 */
const LIST_LEVEL = /mso-list:\s*l\d+\s+level(\d+)/i
const MARKER =
    /<!(?:--)?\[if !supportLists\](?:--)?>([\s\S]*?)<!(?:--)?\[endif\](?:--)?>/i
const LIST_PARAGRAPH =
    /<p\b[^>]*mso-list:\s*l\d+\s+level\d+[^>]*>[\s\S]*?<\/p>/i
const PARAGRAPHS_IN_A_ROW = new RegExp(
    `${LIST_PARAGRAPH.source}(?:\\s*${LIST_PARAGRAPH.source})*`,
    'gi',
)

/** "1.", "a)", "iv." and "1.1." count; a dot, a dash or a symbol does not. */
function isNumbered(marker) {
    const sign = marker
        .replace(/<[^>]*>/g, '')
        .replace(/&nbsp;|\s/g, '')
        .trim()

    return /^\(?(?:[\da-z]+[.)])+$|^\d+(?:\.\d+)+$/i.test(sign)
}

function listItem(paragraph) {
    const [, marker = ''] = MARKER.exec(paragraph) ?? []

    return {
        level: Number(LIST_LEVEL.exec(paragraph)[1]),
        tag: isNumbered(marker) ? 'ol' : 'ul',
        text: paragraph
            .replace(MARKER, '')
            .replace(/^<p\b[^>]*>|<\/p>$/gi, '')
            .trim(),
    }
}

function list(paragraphs) {
    const open = []
    let html = ''

    for (const { level, tag, text } of paragraphs.map(listItem)) {
        while (open.length && open.at(-1).level > level) {
            html += `</li></${open.pop().tag}>`
        }

        if (open.at(-1)?.level === level && open.at(-1).tag === tag) {
            html += '</li>'
        } else {
            if (open.at(-1)?.level === level) {
                html += `</li></${open.pop().tag}>`
            }

            html += `<${tag}>`
            open.push({ level, tag })
        }

        html += `<li><p>${text}</p>`
    }

    while (open.length) {
        html += `</li></${open.pop().tag}>`
    }

    return html
}

/** Null when the text needs nothing, so the text box takes it as it always has. */
export function tidyPastedText(html) {
    // Copied inside a text box: it holds only what a page can hold.
    if (html.includes('data-pm-slice')) {
        return null
    }

    let lostPictures = 0
    let tidy = html
        .replace(/<img\b[^>]*\bsrc\s*=\s*["']?file:[^>]*>/gi, () => {
            lostPictures++

            return ''
        })
        // Word draws the same picture a second time for itself.
        .replace(/<!--\[if gte vml[\s\S]*?<!\[endif\]-->/gi, '')
        .replace(PARAGRAPHS_IN_A_ROW, (run) =>
            list(run.match(new RegExp(LIST_PARAGRAPH.source, 'gi'))),
        )

    // A page has one main heading, its title.
    if (/<h1\b/i.test(tidy)) {
        tidy = tidy.replace(
            /<(\/?)h([1-5])\b/gi,
            (_, slash, level) => `<${slash}h${Number(level) + 1}`,
        )
    }

    return tidy === html ? null : { html: tidy, lostPictures }
}
