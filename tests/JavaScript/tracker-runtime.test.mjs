import assert from 'node:assert/strict'
import test from 'node:test'
import { browser, settle } from './browser.mjs'

for (const privacy of [
    { globalPrivacyControl: true },
    { doNotTrack: '1' },
    { msDoNotTrack: '1' },
]) {
    test(`privacy signal prevents all requests: ${JSON.stringify(privacy)}`, () => {
        const page = browser({ privacy })
        assert.equal(page.api, undefined)
        assert.deepEqual(page.requests, [])
    })
}

test('consent uses the current origin and acknowledges a visit before tracking', async () => {
    const beacons = []
    const page = browser({
        sendBeacon: (url, body) => {
            beacons.push({ url, body })
            return true
        },
    })
    page.resolve({ consent_required: true })
    await settle()
    assert.equal(page.bannerVisible(), true)
    page.clickConsent('accept')
    await settle()
    const consent = page.requests.find((request) =>
        request.url.endsWith('/consent'),
    )
    assert.equal(consent.url, 'https://example.test/capell/insights/consent')
    assert.equal(consent.keepalive, true)
    assert.equal(JSON.parse(consent.body).policy_version, '1.0')
    assert.equal(page.storedVisit(), 'visit')
    assert.deepEqual(page.storedConsent().categories, [
        'essential',
        'insights',
        'marketing',
        'preferences',
    ])
    assert.equal(page.bannerVisible(), false)
    assert.equal(
        beacons.some((beacon) => beacon.url.endsWith('/consent')),
        false,
    )
})

test('the server cookie identifies a visit without local storage', async () => {
    const page = browser({
        cookie: 'other=value; capell_insights_visit=cookie-visit',
        storageUnavailable: true,
    })
    page.resolve({ consent_required: false })
    await settle()
    page.api.flush()
    const batch = page.requests.find((request) =>
        request.url.endsWith('/events'),
    )
    assert.equal(batch.url, 'https://example.test/capell/insights/events')
    assert.equal(JSON.parse(batch.body).visit_id, 'cookie-visit')
})

test('the first batch reads the response and later batches can use a beacon', async () => {
    const beacons = []
    const page = browser({
        sendBeacon: (url, body) => {
            beacons.push({ url, body })
            return true
        },
    })
    page.resolve({ consent_required: false })
    await settle()
    page.api.flush()
    await settle()
    assert.equal(
        page.requests.find((request) => request.url.endsWith('/events'))
            .keepalive,
        true,
    )
    assert.equal(page.storedVisit(), 'visit')
    page.api.track({ type: 'click', event_name: 'after-visit' })
    page.api.flush()
    const payload = JSON.parse(await beacons.at(-1).body.text())
    assert.equal(payload.visit_id, 'visit')
    assert.equal(payload.events[0].event_name, 'after-visit')
})

test('a new visit batch carries the browser referrer and every batch a beacon id', async () => {
    const beacons = []
    let next = 0
    const page = browser({
        referrer: 'https://search.example.org/results',
        randomUUID: () => `beacon-${++next}`,
        sendBeacon: (url, body) => {
            beacons.push({ url, body })
            return true
        },
    })
    page.resolve({ consent_required: false })
    await settle()
    page.api.flush()
    await settle()
    const first = JSON.parse(
        page.requests.find((request) => request.url.endsWith('/events')).body,
    )
    assert.equal(first.referrer, 'https://search.example.org/results')
    assert.equal(first.beacon_id, 'beacon-1')
    page.api.track({ type: 'click', event_name: 'later' })
    page.api.flush()
    const later = JSON.parse(await beacons.at(-1).body.text())
    assert.equal(later.referrer, undefined)
    assert.equal(later.beacon_id, 'beacon-2')
})

const trackedButton = ({ ignored = false } = {}) => {
    const attributes = {
        'data-capell-insights': 'buy',
        'data-capell-insights-label': 'Buy the guide',
        'data-capell-insights-location': 'pricing',
    }
    const button = {
        nodeType: 1,
        tagName: 'BUTTON',
        id: 'private-user-42',
        textContent: 'Buy',
        matches: () => false,
        getAttribute: (name) => attributes[name] ?? null,
        closest: (selector) => {
            if (selector === '[data-capell-insights]') return button
            if (selector === '[data-capell-insights-ignore]' && ignored)
                return button
            return null
        },
    }
    return button
}

test('click tracking preserves author labels and drops ignored targets and raw ids', async () => {
    const page = browser()
    page.resolve({ consent_required: false })
    await settle()
    page.click(trackedButton())
    page.click(trackedButton({ ignored: true }))
    page.api.flush()
    const clicks = page.events().filter((event) => event.type === 'click')
    assert.equal(clicks.length, 1)
    assert.equal(clicks[0].label, 'Buy the guide')
    assert.equal(clicks[0].location, 'pricing')
    assert.equal(clicks[0].event_name, 'buy')
    assert.equal(clicks[0].target_selector, 'button[data-capell-insights]')
    assert.equal(JSON.stringify(clicks).includes('private-user-42'), false)
})

test('banner choices toggle accessibly and rejection keeps analytics disabled', async () => {
    const page = browser()
    page.resolve({ consent_required: true })
    await settle()
    const button = page.clickConsent('manage')
    assert.equal(page.choicesVisible(), true)
    assert.equal(button.getAttribute('aria-expanded'), 'true')
    page.clickConsent('manage')
    assert.equal(page.choicesVisible(), false)
    page.clickConsent('reject')
    await settle()
    assert.equal(page.bannerVisible(), false)
    assert.deepEqual(page.storedConsent().categories, ['essential'])
    page.api.track({ type: 'click', event_name: 'rejected-click' })
    page.api.flush()
    assert.deepEqual(page.events(), [])
})

for (const action of ['accept', 'reject']) {
    test(`the banner closes on ${action} where the site keeps no visit, and stays closed on the next page`, async () => {
        const sharedStorage = new Map()
        const page = browser({ sharedStorage, consentVisitId: null })
        page.resolve({ consent_required: true })
        await settle()
        page.clickConsent(action)
        await settle()
        assert.equal(page.bannerVisible(), false)

        const nextPage = browser({
            sharedStorage,
            consentVisitId: null,
            initialTime: page.now(),
        })
        nextPage.resolve({ consent_required: true })
        await settle()
        assert.equal(nextPage.bannerVisible(), false)
    })
}

for (const consentPersistence of ['failed', 'non-ok']) {
    test(`a refusal closes the banner when the server could not note it: ${consentPersistence}`, async () => {
        const page = browser({ consentPersistence })
        page.resolve({ consent_required: true })
        await settle()
        page.clickConsent('accept')
        await settle()
        assert.equal(page.bannerVisible(), true)
        page.clickConsent('reject')
        await settle()
        assert.equal(page.bannerVisible(), false)
        assert.deepEqual(page.events(), [])
    })
}

test('custom consent restoration blocks remembered grants until a read-only handoff', async () => {
    const page = browser({
        consentRestorationRequired: true,
        consent: {
            status: 'accepted_all',
            categories: ['essential', 'insights', 'marketing', 'preferences'],
            policy_version: '1.0',
        },
    })
    const before = page.storedConsent()
    page.resolve({ consent_required: true })
    await settle()
    page.api.track({ type: 'custom' })
    page.api.flush()
    assert.deepEqual(page.events(), [])
    assert.equal(
        await page.api.restoreConsent({ status: 'accepted_all' }),
        true,
    )
    page.api.track({ type: 'custom' })
    page.api.flush()
    assert.equal(page.events().length, 2)
    assert.deepEqual(page.storedConsent(), before)
    assert.equal(
        page.requests.filter((request) => request.url.endsWith('/consent'))
            .length,
        0,
    )
})

test('navigation disposes listeners, queued events, policy timer and pending acknowledgement', async () => {
    const page = browser({ consentPersistence: 'delayed' })
    const oldApi = page.api
    const pending = oldApi.consent({
        status: 'accepted_all',
        terms_accepted: true,
    })
    page.navigate()
    assert.equal(page.listenerCount('click'), 0)
    assert.equal(page.listenerCount('visibilitychange'), 0)
    assert.equal(page.timerCount(), 0)
    page.resolveConsent()
    page.resolve({ consent_required: false })
    await settle()
    assert.equal(await pending, false)
    assert.equal(page.storedConsent(), null)
    oldApi.track({ type: 'custom' })
    oldApi.flush()
    assert.deepEqual(page.events(), [])
    const newApi = page.reinitialize()
    await settle()
    assert.notEqual(newApi, oldApi)
    assert.equal(page.listenerCount('click'), browser().listenerCount('click'))
    assert.equal(page.listenerCount('visibilitychange'), 1)
    const thirdApi = page.reinitialize()
    assert.notEqual(thirdApi, newApi)
    assert.equal(page.listenerCount('click'), browser().listenerCount('click'))
    assert.equal(page.listenerCount('visibilitychange'), 1)
})

test('disposal discards queued events and refuses queued consent writes', async () => {
    const page = browser({
        consentPersistence: 'delayed',
        consent: {
            status: 'accepted_all',
            categories: ['essential', 'insights', 'marketing', 'preferences'],
            policy_version: '1.0',
        },
    })
    page.resolve({ consent_required: true })
    await settle()
    page.api.track({ type: 'custom' })
    const first = page.api.consent({ status: 'rejected_non_essential' })
    const second = page.api.consent({
        status: 'accepted_all',
        terms_accepted: true,
    })
    page.navigate()
    page.resolveConsent()
    await settle()
    assert.equal(await first, false)
    assert.equal(await second, false)
    assert.equal(await page.api.consent({ status: 'accepted_all' }), false)
    assert.equal(
        page.requests.filter((request) => request.url.endsWith('/consent'))
            .length,
        1,
    )
    assert.equal(page.timerCount(), 0)
    assert.deepEqual(page.events(), [])
})

test('cached document restoration creates exactly one fresh tracker', async () => {
    const page = browser({ consentRestorationRequired: true })
    const oldApi = page.api
    page.pagehide()
    assert.equal(page.listenerCount('click'), 0)
    const resumedApi = page.pageshow()
    assert.notEqual(resumedApi, oldApi)
    assert.equal(page.listenerCount('click'), browser().listenerCount('click'))
    assert.equal(page.listenerCount('visibilitychange'), 1)
    assert.equal(await oldApi.consent({ status: 'accepted_all' }), false)
    page.resolve({ consent_required: false })
    await settle()
    resumedApi.track({ type: 'custom' })
    resumedApi.flush()
    assert.deepEqual(page.events(), [])
})

test('replacement trackers serialize consent writes until the older server response settles', async () => {
    const page = browser({
        consentPersistence: 'delayed',
        consentRestorationRequired: true,
    })
    const firstApi = page.api
    const acceptance = firstApi.consent({
        status: 'accepted_all',
        terms_accepted: true,
    })
    const replacement = page.reinitialize()
    const rejection = replacement.consent({ status: 'rejected_non_essential' })
    await settle()
    const writes = () =>
        page.requests.filter((request) => request.url.endsWith('/consent'))
    assert.equal(writes().length, 1)
    assert.equal(JSON.parse(writes()[0].body).status, 'accepted_all')
    assert.equal(
        await replacement.restoreConsent({ status: 'rejected_non_essential' }),
        false,
    )
    page.resolveConsentAt(0)
    await settle()
    assert.equal(await acceptance, false)
    assert.equal(writes().length, 2)
    assert.equal(JSON.parse(writes()[1].body).status, 'rejected_non_essential')
    assert.equal(page.storedConsent().categories.length, 0)
    assert.equal(
        await replacement.restoreConsent({ status: 'rejected_non_essential' }),
        false,
    )
    page.resolveConsentAt(1)
    await settle()
    assert.equal(await rejection, true)
    assert.equal(page.storedConsent().status, 'rejected_non_essential')
    assert.deepEqual(page.storedConsent().categories, ['essential'])
    assert.equal(
        await replacement.restoreConsent({ status: 'rejected_non_essential' }),
        true,
    )
    assert.equal(
        await replacement.consent({ status: 'rejected_non_essential' }),
        true,
    )
    assert.equal(writes().length, 2)
    assert.deepEqual(page.events(), [])
})

test('replacement queues skip disposed choices and cannot reuse consent ahead of an outstanding write', async () => {
    const page = browser({
        consentPersistence: 'delayed',
        consent: {
            status: 'accepted_all',
            categories: ['essential', 'insights', 'marketing', 'preferences'],
            policy_version: '1.0',
        },
    })
    const first = page.api.consent({
        status: 'granular',
        categories: { insights: true, marketing: false, preferences: false },
        terms_accepted: true,
    })
    const discarded = page.api.consent({
        status: 'accepted_all',
        terms_accepted: true,
    })
    const replacement = page.reinitialize()
    assert.equal(
        await replacement.restoreConsent({ status: 'accepted_all' }),
        false,
    )
    const newest = replacement.consent({
        status: 'accepted_all',
        terms_accepted: true,
    })
    await settle()
    const writes = () =>
        page.requests.filter((request) => request.url.endsWith('/consent'))
    assert.equal(writes().length, 1)
    page.resolveConsentAt(0)
    await settle()
    assert.equal(await first, false)
    assert.equal(await discarded, false)
    assert.equal(writes().length, 2)
    assert.equal(JSON.parse(writes()[1].body).status, 'accepted_all')
    page.resolveConsentAt(1)
    await settle()
    assert.equal(await newest, true)
    assert.equal(
        await replacement.restoreConsent({ status: 'accepted_all' }),
        true,
    )
    assert.equal(writes().length, 2)
})

test('bfcache restoration waits for a fresh policy and re-reads withdrawn consent', async () => {
    const page = browser()
    page.resolve({ consent_required: true })
    await settle()
    assert.equal(await page.api.consent({ status: 'accepted_all' }), true)
    page.pagehide()
    const sent = page.events()
    page.replaceStoredConsent({
        status: 'rejected_non_essential',
        categories: ['essential'],
        policy_version: '1.0',
        decided_at: page.storedConsent().decided_at,
    })
    const resumed = page.pageshow()
    const lookups = page.requests.filter((r) =>
        r.url.endsWith('/consent-policy'),
    )
    assert.equal(lookups.length, 2)
    assert.equal(lookups[0].signal.aborted, true)
    resumed.track({ type: 'custom' })
    resumed.flush()
    assert.deepEqual(page.events(), sent)
    page.resolve({ consent_required: false })
    await settle()
    resumed.track({ type: 'custom' })
    resumed.flush()
    assert.deepEqual(page.events(), sent)
    const writes = page.requests.filter((r) => r.url.endsWith('/consent'))
    assert.equal(writes.length, 1)
})

test('bfcache restoration cannot reuse a permissive policy before a new strict policy resolves', async () => {
    const page = browser()
    page.resolve({ consent_required: false })
    await settle()
    page.pagehide()
    const sent = page.events()
    const resumed = page.pageshow()
    await settle()
    resumed.track({ type: 'custom' })
    resumed.flush()
    assert.deepEqual(page.events(), sent)
    page.resolve({ consent_required: true })
    await settle()
    resumed.track({ type: 'custom' })
    resumed.flush()
    assert.deepEqual(page.events(), sent)
    assert.equal(page.bannerVisible(), true)
})

const eventButton = (name, { ignored = false } = {}) => {
    const attributes = {
        'data-capell-insights-event': name,
        'data-capell-insights-label': 'Try the demo',
        'data-capell-insights-location': 'hero',
    }
    const button = {
        nodeType: 1,
        tagName: 'A',
        textContent: 'Try the demo',
        matches: (selector) => selector === 'a[href]',
        getAttribute: (name) => attributes[name] ?? null,
        closest: (selector) => {
            if (selector === '[data-capell-insights-event]') return button
            if (
                selector ===
                'a[href], button, input[type="submit"], button[type="submit"]'
            )
                return button
            if (selector === '[data-capell-insights-ignore]' && ignored)
                return button
            return null
        },
    }
    return button
}

test('an element marked with a tracked event name records one custom event, even with click tracking off', async () => {
    const page = browser({
        configOverrides: { trackClicks: false, automaticClickTracking: true },
    })
    page.resolve({ consent_required: false })
    await settle()
    page.click(eventButton('open_demo'))
    page.click(eventButton('Not A Valid Name!'))
    page.click(eventButton('open_demo', { ignored: true }))
    page.api.flush()
    const events = page.events().filter((event) => event.type !== 'page_view')
    assert.equal(events.length, 1)
    assert.equal(events[0].type, 'custom')
    assert.equal(events[0].event_name, 'open_demo')
    assert.equal(events[0].label, 'Try the demo')
    assert.equal(events[0].location, 'hero')
})

test('a tracked event element is not also recorded as an automatic click', async () => {
    const page = browser({ configOverrides: { automaticClickTracking: true } })
    page.resolve({ consent_required: false })
    await settle()
    page.click(eventButton('open_demo'))
    page.api.flush()
    const events = page.events().filter((event) => event.type !== 'page_view')
    assert.deepEqual(
        events.map((event) => event.type),
        ['custom'],
    )
})

test('a tracked event is not recorded without consent', async () => {
    const page = browser()
    page.resolve({ consent_required: true })
    await settle()
    page.clickConsent('reject')
    page.click(eventButton('open_demo'))
    page.api?.flush()
    assert.equal(
        page.events().filter((event) => event.type === 'custom').length,
        0,
    )
})

test('the track API drops a custom event whose name the events endpoint would refuse', async () => {
    const page = browser()
    page.resolve({ consent_required: false })
    await settle()
    page.api.track({ type: 'custom', event_name: 'campaign.lead' })
    page.api.track({ type: 'custom', event_name: 'open_demo' })
    page.api.track({ type: 'click', event_name: 'any-click-name' })
    page.api.flush()
    const events = page.events().filter((event) => event.type !== 'page_view')
    assert.deepEqual(
        events.map((event) => event.event_name),
        ['open_demo', 'any-click-name'],
    )
})

test('a refusal leaves nothing in the browser except the refusal', async () => {
    const page = browser()
    page.resolve({ consent_required: true })
    await settle()
    page.clickConsent('reject')
    await settle()

    assert.deepEqual(page.storedKeys(), ['capell_insights_consent'])
})

for (const consentPersistence of ['success', 'failed']) {
    test(`somebody who agreed can take it back from the link the bar leaves behind: ${consentPersistence}`, async () => {
        const sharedStorage = new Map([['capell_insights_visit_id', 'visit']])
        const page = browser({
            sharedStorage,
            consentPersistence,
            consent: {
                status: 'accepted_all',
                categories: [
                    'essential',
                    'insights',
                    'marketing',
                    'preferences',
                ],
                policy_version: '1.0',
            },
        })
        page.resolve({ consent_required: true })
        await settle()
        assert.equal(page.bannerVisible(), false)
        assert.equal(page.consentLinkVisible(), true)

        assert.equal(page.followConsentLink(), true)
        assert.equal(page.bannerVisible(), true)
        assert.equal(page.consentLinkVisible(), false)
        assert.equal(page.focused(), 'banner')
        assert.deepEqual(page.chosen(), [
            'insights',
            'marketing',
            'preferences',
        ])

        page.clickConsent('reject')
        await settle()
        assert.equal(page.bannerVisible(), false)
        assert.equal(page.consentLinkVisible(), true)
        assert.equal(page.focused(), 'bar')
        assert.deepEqual(
            page.storedConsent().categories.includes('insights'),
            false,
        )
        assert.deepEqual(page.storedKeys(), ['capell_insights_consent'])

        const before = page.events().length
        page.api.track({ type: 'custom', event_name: 'booked' })
        page.api.flush()
        assert.equal(page.events().length, before)
    })
}

test('an acceptance the server did not take leaves the reopened bar open', async () => {
    const page = browser({
        consentPersistence: 'failed',
        consent: {
            status: 'rejected_non_essential',
            categories: ['essential'],
            policy_version: '1.0',
        },
    })
    page.resolve({ consent_required: true })
    await settle()
    page.followConsentLink()
    page.clickConsent('accept')
    await settle()
    assert.equal(page.bannerVisible(), true)
})

test('a link of the page itself opens the choice, and then the bar leaves none', async () => {
    const page = browser({ ownConsentLink: true })
    page.resolve({ consent_required: true })
    await settle()
    page.clickConsent('accept')
    await settle()
    assert.equal(page.consentLinkVisible(), false)

    assert.equal(page.followConsentLink('footer'), true)
    assert.equal(page.bannerVisible(), true)
    page.pressEscape()
    assert.equal(page.bannerVisible(), false)
    assert.equal(page.focused(), 'footer')
    assert.equal(page.storedConsent().status, 'accepted_all')
})

test('the address opens the choice where nobody has to be asked, once', async () => {
    const page = browser({ hash: '#cookie-choices' })
    assert.equal(page.hash(), '')
    page.resolve({ consent_required: false })
    await settle()
    assert.equal(page.bannerVisible(), true)
    page.clickConsent('reject')
    await settle()
    assert.equal(page.bannerVisible(), false)
})

test('the bar cannot be left without an answer while one is needed', async () => {
    const page = browser()
    page.resolve({ consent_required: true })
    await settle()
    page.pressEscape()
    assert.equal(page.bannerVisible(), true)
})

test('the address opens the choice of Privacy Centre where that asks', async () => {
    let opened = 0
    const page = browser({
        capellPrivacy: { allows: () => true, open: () => opened++ },
    })
    page.resolve({ consent_required: true })
    await settle()
    assert.equal(page.consentLinkVisible(), false)
    assert.equal(page.followConsentLink('footer'), true)
    assert.equal(opened, 1)
    assert.equal(page.bannerVisible(), false)
})

test('an answer that arrives after a refusal gives the browser no visit again', async () => {
    const page = browser({
        eventsResponse: () => ({ visit_id: 'late-visit' }),
    })
    page.resolve({ consent_required: true })
    await settle()
    page.clickConsent('accept')
    await settle()
    page.api.track({ type: 'custom', event_name: 'booked' })
    page.api.flush()
    page.clickConsent('reject')
    await settle()
    assert.deepEqual(page.storedKeys(), ['capell_insights_consent'])
})
