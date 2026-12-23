import assert from 'node:assert/strict'
import test from 'node:test'
import { tidyPastedText } from '../../resources/js/components/word-paste.js'

const point = (text, { sign = '·', level = 1, comment = false } = {}) =>
    `<p class=MsoListParagraphCxSpMiddle style='text-indent:-18.0pt;mso-list:l0 level${level} lfo1'>${comment ? '<!--[if !supportLists]-->' : '<![if !supportLists]>'}<span style='font-family:Symbol'>${sign}<span style='font:7.0pt "Times New Roman"'>&nbsp;&nbsp; </span></span>${comment ? '<!--[endif]-->' : '<![endif]>'}${text}<o:p></o:p></p>`
const bare = (html) => html.replace(/<o:p><\/o:p>|\n/g, '')

test('makes a list of the points Word writes as paragraphs', () => {
    for (const comment of [false, true]) {
        const { html } = tidyPastedText(
            `<p>Before</p>${point('First', { comment })}\n${point('Second', { comment })}<p>After</p>`,
        )

        assert.equal(
            bare(html),
            '<p>Before</p><ul><li><p>First</p></li><li><p>Second</p></li></ul><p>After</p>',
        )
    }
})

test('keeps numbers, and points inside points', () => {
    const { html } = tidyPastedText(
        [
            point('One', { sign: '1.' }),
            point('Inside', { sign: 'o', level: 2 }),
            point('Two', { sign: '2.' }),
            point('A dot'),
        ].join(''),
    )

    assert.equal(
        bare(html),
        '<ol><li><p>One</p><ul><li><p>Inside</p></li></ul></li><li><p>Two</p></li></ol><ul><li><p>A dot</p></li></ul>',
    )
})

test('moves every heading one step down under the title of the page', () => {
    assert.equal(
        tidyPastedText(
            '<h1 style="color:blue">Trip</h1><h2>Day one</h2><h6>Note</h6>',
        ).html,
        '<h2 style="color:blue">Trip</h2><h3>Day one</h3><h6>Note</h6>',
    )
})

test('takes out and counts pictures that stayed on the computer', () => {
    assert.deepEqual(
        tidyPastedText(
            '<p><img width=200 src="file:///C:/Users/x/clip_image001.png">See <img src="https://example.org/a.png"></p>',
        ),
        {
            html: '<p>See <img src="https://example.org/a.png"></p>',
            lostPictures: 1,
        },
    )
})

test('leaves alone what needs nothing, and what was copied inside a text box', () => {
    assert.equal(tidyPastedText('<h2>Day</h2><p>Word</p>'), null)
    assert.equal(tidyPastedText('<h1 data-pm-slice="0 0 []">Day</h1>'), null)
})

test('changes nothing the second time, because the tidied words are pasted again', () => {
    const { html } = tidyPastedText(
        `<h1>Trip</h1><h2>Day</h2>${point('First')}<img src="file:///C:/a.png">`,
    )

    assert.equal(tidyPastedText(html), null)
})
