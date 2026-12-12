import assert from 'node:assert/strict'
import test from 'node:test'
import { browser, settle } from './browser.mjs'

// A returning visitor holds a current decision and a visit id in the browser,
// but the server no longer ties that visit to this browser, so it answers
// every batch for it with consent_required and records nothing.
const DAY = 86400000
const NOW = Date.parse('2026-12-07T12:00:00Z')
const savedGrant = () => ({
    status: 'granular',
    categories: ['essential', 'insights', 'marketing'],
    policy_version: '1.0',
    decided_at: new Date(NOW - 48 * DAY).toISOString(),
})

function returningVisitor({ decision = savedGrant(), ...options } = {}) {
    const sharedStorage = new Map([
        ['capell_insights_visit_id', 'stale-visit'],
        ['capell_insights_consent', JSON.stringify(decision)],
    ])
    return browser({
        sharedStorage,
        initialTime: NOW,
        consentVisitId: 'restored-visit',
        eventsResponse: (payload) =>
            payload.visit_id === 'restored-visit'
                ? null
                : { visit_id: null, consent_required: true },
        ...options,
    })
}

const consentPosts = (page) =>
    page.requests
        .filter((request) => request.url.endsWith('/consent'))
        .map((request) => JSON.parse(request.body))

const eventPosts = (page) =>
    page.requests
        .filter((request) => request.url.endsWith('/events'))
        .map((request) => JSON.parse(request.body))

for (const handoff of ['stored decision', 'restoreConsent handoff']) {
    test(`a stale visit with a saved grant re-sends the decision and records the page view (${handoff})`, async () => {
        const page = returningVisitor({
            consentRestorationRequired: handoff === 'restoreConsent handoff',
        })
        const saved = page.storedConsent()
        page.resolve({ consent_required: true })
        await settle()

        if (handoff === 'restoreConsent handoff') {
            assert.equal(
                await page.api.restoreConsent({
                    status: 'granular',
                    categories: {
                        insights: true,
                        marketing: true,
                        preferences: false,
                    },
                }),
                true,
            )
        }

        await page.runTimers()
        await settle()

        assert.deepEqual(consentPosts(page), [
            {
                status: 'granular',
                terms_accepted: true,
                categories: {
                    insights: true,
                    marketing: true,
                    preferences: false,
                },
                restore: true,
                policy_version: '1.0',
                decision_age_ms: 48 * DAY,
            },
        ])
        const posts = eventPosts(page)
        assert.deepEqual(
            posts.map((post) => post.visit_id),
            ['stale-visit', 'restored-visit'],
        )
        assert.deepEqual(posts[1].events, posts[0].events)
        assert.equal(posts[1].events[0].type, 'page_view')
        assert.equal(page.storedVisit(), 'restored-visit')
        // The decision keeps its own date: re-sending it never extends it.
        assert.deepEqual(page.storedConsent(), saved)

        // Later batches use the restored visit without asking again.
        page.api.track({ type: 'custom', event_name: 'later' })
        page.api.flush()
        await settle()
        assert.equal(consentPosts(page).length, 1)
        assert.equal(eventPosts(page).at(-1).visit_id, 'restored-visit')
    })
}

for (const [name, decision] of [
    [
        'saved refusal',
        {
            ...savedGrant(),
            status: 'rejected_non_essential',
            categories: ['essential'],
        },
    ],
    ['obsolete policy', { ...savedGrant(), policy_version: '0.9' }],
    [
        'expired grant',
        {
            ...savedGrant(),
            decided_at: new Date(NOW - 181 * DAY).toISOString(),
        },
    ],
]) {
    test(`a stale visit with a ${name} re-sends nothing and records nothing`, async () => {
        const page = returningVisitor({ decision })
        page.resolve({ consent_required: true })
        await settle()
        page.api.track({ type: 'custom', event_name: 'after_return' })
        await page.runTimers()
        await settle()

        assert.deepEqual(consentPosts(page), [])
        assert.deepEqual(eventPosts(page), [])
    })
}

test('a decision withdrawn while it is being re-sent sends the dropped events nowhere', async () => {
    const page = returningVisitor({ consentPersistence: 'delayed' })
    page.resolve({ consent_required: true })
    await settle()
    await page.runTimers()
    await settle()
    assert.equal(consentPosts(page).length, 1)

    page.replaceStoredConsent({
        ...savedGrant(),
        status: 'rejected_non_essential',
        categories: ['essential'],
        decided_at: new Date(page.now()).toISOString(),
    })
    page.storageChanged()
    page.resolveConsent()
    await settle()
    await page.runTimers()
    await settle()

    assert.deepEqual(
        eventPosts(page).map((post) => post.visit_id),
        ['stale-visit'],
    )
    assert.equal(page.storedVisit(), 'stale-visit')
    // The server had already recorded the grant, so the withdrawal follows it.
    assert.deepEqual(
        consentPosts(page).map((post) => [post.restore, post.status]),
        [
            [true, 'granular'],
            [undefined, 'rejected_non_essential'],
        ],
    )
})

test('a re-sent decision the server refuses is not retried and its events are dropped', async () => {
    const page = returningVisitor({ consentPersistence: 'non-ok' })
    page.resolve({ consent_required: true })
    await settle()
    await page.runTimers()
    await settle()
    page.api.track({ type: 'custom', event_name: 'after_refusal' })
    page.api.flush()
    await settle()

    assert.equal(consentPosts(page).length, 1)
    assert.deepEqual(
        eventPosts(page).map((post) => post.visit_id),
        ['stale-visit', 'stale-visit'],
    )
    assert.equal(page.storedVisit(), 'stale-visit')
})

test('the decision is re-sent at most once per page even if the server keeps asking', async () => {
    const page = returningVisitor({
        eventsResponse: () => ({ visit_id: null, consent_required: true }),
    })
    page.resolve({ consent_required: true })
    await settle()
    await page.runTimers()
    await settle()
    await page.runTimers(0)
    await settle()
    page.api.track({ type: 'custom', event_name: 'still_asking' })
    page.api.flush()
    await settle()

    assert.equal(consentPosts(page).length, 1)
    assert.equal(eventPosts(page).length, 3)
})

test('a browser privacy signal stops the tracker before any request', () => {
    const page = returningVisitor({ privacy: { globalPrivacyControl: true } })
    assert.equal(page.api, undefined)
    assert.deepEqual(page.requests, [])
})

test('a browser that cannot keep the visit id sends the restored events once, with the restored visit', async () => {
    const page = returningVisitor({ storageWriteUnavailable: true })
    page.resolve({ consent_required: true })
    await settle()
    for (let round = 0; round < 5; round++) {
        await page.runTimers(0)
        await page.runTimers()
        await settle()
    }

    assert.equal(consentPosts(page).length, 1)
    assert.deepEqual(
        eventPosts(page).map((post) => post.visit_id),
        ['stale-visit', 'restored-visit'],
    )
    assert.equal(page.timerCount(), 0)
})

test('a new choice made while the decision is being re-sent stays the last word at the server', async () => {
    const page = returningVisitor({ consentPersistence: 'delayed' })
    page.resolve({ consent_required: true })
    await settle()
    await page.runTimers()
    await settle()
    assert.equal(consentPosts(page).length, 1)

    const choice = page.api.consent({
        status: 'granular',
        terms_accepted: true,
        categories: { insights: false, marketing: true, preferences: false },
    })
    page.resolveConsentAt(0)
    await settle()
    page.resolveConsentAt(1)
    await choice
    await settle()

    assert.deepEqual(
        consentPosts(page).map((post) => [post.restore, post.status]),
        [
            [true, 'granular'],
            [undefined, 'granular'],
        ],
    )
    assert.deepEqual(
        eventPosts(page).map((post) => post.visit_id),
        ['stale-visit'],
    )
})
