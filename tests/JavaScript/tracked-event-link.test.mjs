import assert from 'node:assert/strict'
import test from 'node:test'

globalThis.window = {
    FilamentRichEditor: {
        tiptap: { core: { Extension: { create: (config) => config } } },
    },
}

const { default: trackedEventLink } =
    await import('../../resources/js/tracked-event-link.js')

const attribute = () => trackedEventLink().addGlobalAttributes()[0]

test('adds the tracked event name to the link mark only', () => {
    assert.deepEqual(attribute().types, ['link'])
})

test('reads and writes a valid name and drops an invalid one', () => {
    const { parseHTML, renderHTML } = attribute().attributes.insightsEvent
    const element = (value) => ({ getAttribute: () => value })

    assert.equal(parseHTML(element('open_demo')), 'open_demo')
    assert.equal(parseHTML(element('Open Demo')), null)
    assert.deepEqual(renderHTML({ insightsEvent: 'open_demo' }), {
        'data-capell-insights-event': 'open_demo',
    })
    assert.deepEqual(renderHTML({ insightsEvent: 'nope!' }), {})
})
