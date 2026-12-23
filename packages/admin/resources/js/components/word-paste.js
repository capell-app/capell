/**
 * Text copied from Word.
 *
 * Word writes its lists as ordinary paragraphs with a typed bullet, its title as
 * a main heading, which the page already has, and its pictures as files on the
 * writer's own computer, which no visitor can open.
 */
const FROM_WORD = /class=["']?Mso|mso-|urn:schemas-microsoft-com:office/i
const LIST_ITEM =
    /<p\b([^>]*mso-list:\s*l\d+\s+level(\d+)[^>]*)>([\s\S]*?)<\/p>/gi
// Browsers hand over Word's typed bullet between either kind of these marks.
const BULLET =
    /<!(?:--)?\[if !supportLists\](?:--)?>([\s\S]*?)<!(?:--)?\[endif\](?:--)?>/i
const PICTURE = /<img\b[^>]*>/gi
const ON_THIS_COMPUTER =
    /\bsrc\s*=\s*["']?\s*(?:file:|webkit-fake-url:|blob:|cid:)/i

function words(html) {
    return html
        .replace(/<[^>]*>/g, '')
        .replace(/&nbsp;|&#160;/gi, ' ')
        .trim()
}

function listItem([, , level, content]) {
    const bullet = words(content.match(BULLET)?.[1] ?? '')

    return {
        level: Number(level),
        tag: /^\(?(?:\d+|[a-z]{1,5})[.)]/i.test(bullet) ? 'ol' : 'ul',
        content: content.replace(BULLET, '').trim(),
    }
}

function list(items) {
    const open = []
    let html = ''
    const close = () => {
        html += `</li></${open.pop().tag}>`
    }

    for (const { level, tag, content } of items) {
        while (open.length && open.at(-1).level > level) {
            close()
        }

        if (open.at(-1)?.level === level && open.at(-1).tag !== tag) {
            close()
        }

        if (open.at(-1)?.level === level) {
            html += '</li>'
        } else {
            open.push({ level, tag })
            html += `<${tag}>`
        }

        html += `<li><p>${content}</p>`
    }

    while (open.length) {
        close()
    }

    return html
}

function joinLists(html) {
    let result = ''
    let end = 0
    let items = []

    for (const match of html.matchAll(LIST_ITEM)) {
        const between = html.slice(end, match.index)

        // Anything between two items, even an empty paragraph, ends the list.
        if (items.length && between.trim() !== '') {
            result += list(items)
            items = []
        }

        result += between
        items.push(listItem(match))
        end = match.index + match[0].length
    }

    return result + (items.length ? list(items) : '') + html.slice(end)
}

/** Null when the text does not come from Word. */
export function cleanWord(html) {
    if (!FROM_WORD.test(html)) {
        return null
    }

    // Word writes every picture a second time, for itself, inside a comment.
    const visible = html.replace(
        /<!--\[if (?!!supportLists)[\s\S]*?<!\[endif\]-->/gi,
        '',
    )
    let lostPictures = 0
    const kept = visible.replace(PICTURE, (picture) => {
        if (!ON_THIS_COMPUTER.test(picture)) {
            return picture
        }

        lostPictures++

        return ''
    })

    return {
        html: joinLists(kept).replace(/<(\/?)h1(?=[\s>])/gi, '<$1h2'),
        lostPictures,
    }
}
