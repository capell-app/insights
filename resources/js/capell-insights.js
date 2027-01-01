;(function initializeTracker() {
    'use strict'

    if (typeof window.CapellInsights?.dispose === 'function') {
        window.CapellInsights.dispose()
        delete window.CapellInsights
    }

    var configElement = document.querySelector('[data-capell-insights-tracker]')

    if (!configElement) {
        return
    }

    var config = {}

    try {
        config = JSON.parse(configElement.textContent || '{}')
    } catch (error) {
        return
    }

    function currentOriginUrl(url) {
        return new URL(url, window.location.origin).toString()
    }

    config.eventsUrl = currentOriginUrl(config.eventsUrl)
    config.consentUrl = currentOriginUrl(config.consentUrl)
    config.consentRequired = true

    var defaultIgnoredSelectors = ['[data-capell-insights-ignore]']
    var trackedEventNamePattern = /^[a-z0-9_]{1,64}$/
    var sequence = 0
    var eventQueue = []
    var flushTimer = null
    var maxBatchSize = 25
    var visitStorageKey = 'capell_insights_visit_id'
    var visitCookieName = 'capell_insights_visit'
    var consentStorageKey = 'capell_insights_consent'
    var consentBannerSelector = '[data-capell-insights-consent-banner]'
    var consentLinkSelector = '[data-capell-insights-consent-link]'
    // The address a link anywhere on the site uses to open the choice again.
    var consentHash = '#cookie-choices'
    var consentBannerReopened = false
    var consentBannerOpener = null
    var policyResolved = false
    var initialPageViewQueued = false
    var acknowledgedConsent = null
    var observedSharedConsent
    var observedSharedWithdrawals = new Set()
    var sharedWithdrawalRevision = 0
    var consentRequestSequence = 0
    var consentRequestPending = false
    // Keep the write queue across inline tracker replacements. Disposing a
    // client invalidates its acknowledgement, not an in-flight server write.
    var consentCoordinatorKey = Symbol.for('capell.insights.consentWrites')
    var consentWrites = window[consentCoordinatorKey]
    if (!consentWrites) {
        consentWrites = { tail: null }
        window[consentCoordinatorKey] = consentWrites
    }
    var restoredConsentReady = config.consentRestorationRequired !== true
    // Whether the server has confirmed, on this page, that this browser's visit
    // records. Until it has, batches are sent so their response can be read.
    var visitConfirmed = false
    // A returning visitor's stored visit may no longer be theirs at the server
    // (another address or browser, or a cleared cookie). The decision this
    // browser still holds is then re-sent once per page: idle, pending,
    // restored or failed.
    var visitRestore = 'idle'
    var visitRestoreEvents = []
    var restoredVisitId = null
    // Events already sent again once for a restored visit.
    var resentEvents = new WeakSet()
    // The visit the server named on this page, used when storage cannot keep it.
    var pageVisitId = null
    var visitStorageFailed = false
    // Core's consent decision for analytics, as reported by the server policy
    // (global privacy control, Do Not Track and the configured defaults).
    var providerDecision = null
    var lastSyncedPrivacyAllowance
    var disposed = false
    var cleanups = []

    function listen(target, name, callback, options) {
        target.addEventListener(name, callback, options)
        cleanups.push(function () {
            target.removeEventListener(name, callback, options)
        })
    }

    function dispose() {
        cleanups.splice(0).forEach(function (cleanup) {
            cleanup()
        })
        if (disposed) return
        disposed = true
        restoredConsentReady = false
        consentRequestSequence += 1
        discardQueuedEvents()
        clearBannerHeight()
    }

    function privacySignalEnabled() {
        if (!config.honorPrivacySignals) {
            return false
        }

        return (
            navigator.globalPrivacyControl === true ||
            navigator.doNotTrack === '1' ||
            window.doNotTrack === '1' ||
            navigator.msDoNotTrack === '1'
        )
    }

    if (privacySignalEnabled()) {
        return
    }

    function currentVisitId() {
        var storedVisitId = null

        try {
            storedVisitId = window.localStorage.getItem(visitStorageKey)
        } catch (error) {
            storedVisitId = null
        }

        return storedVisitId || currentVisitCookie()
    }

    function currentVisitCookie() {
        var cookiePrefix = visitCookieName + '='
        var cookies = document.cookie ? document.cookie.split(';') : []
        var matchingCookie = cookies.find(function (cookie) {
            return cookie.trim().indexOf(cookiePrefix) === 0
        })

        if (!matchingCookie) {
            return null
        }

        return decodeURIComponent(
            matchingCookie.trim().slice(cookiePrefix.length),
        )
    }

    function storeVisitId(visitId) {
        if (!visitId) {
            return
        }

        try {
            window.localStorage.setItem(visitStorageKey, visitId)
            visitStorageFailed = false
        } catch (error) {
            visitStorageFailed = true
            // Storage may be unavailable in private browsing or strict environments.
        }
    }

    // Somebody who refuses keeps the refusal in this browser and nothing else.
    function forgetVisit() {
        pageVisitId = null
        visitConfirmed = false

        try {
            window.localStorage.removeItem(visitStorageKey)
        } catch (error) {
            // Storage may be unavailable in private browsing or strict environments.
        }
    }

    function parseConsentDecision(storedConsent) {
        if (storedConsent) {
            try {
                return JSON.parse(storedConsent) || {}
            } catch (error) {
                return {}
            }
        }
        return null
    }

    function sharedConsentWithdrawn(decision) {
        return (
            !validConsentDecision(decision) ||
            !consentIncludesInsights(decision.categories)
        )
    }

    function rememberSharedWithdrawal(decision, storedConsent) {
        // Removals and malformed values have no decision identity; a later
        // identical value may be a new withdrawal and must remain conservative.
        if (
            typeof decision?.decided_at === 'string' &&
            Number.isFinite(Date.parse(decision.decided_at))
        ) {
            observedSharedWithdrawals.add(storedConsent)
        }
    }

    function withdrawSharedConsent(decision, storedConsent) {
        rememberSharedWithdrawal(decision, storedConsent)
        sharedWithdrawalRevision += 1
        // Keep a withdrawal latched even if another tab subsequently accepts.
        acknowledgedConsent =
            decision && !consentIncludesInsights(decision.categories)
                ? decision
                : {}
        discardQueuedEvents()
    }

    function readConsentDecision() {
        var storedConsent = null

        try {
            storedConsent = window.localStorage.getItem(consentStorageKey)
        } catch (error) {
            return acknowledgedConsent
        }

        var sharedDecision = parseConsentDecision(storedConsent)
        var sharedChanged =
            observedSharedConsent !== undefined &&
            storedConsent !== observedSharedConsent
        observedSharedConsent = storedConsent
        if (sharedConsentWithdrawn(sharedDecision)) {
            rememberSharedWithdrawal(sharedDecision, storedConsent)
            if (sharedChanged)
                withdrawSharedConsent(sharedDecision, storedConsent)
        }

        // A local rejection remains authoritative even if its storage write
        // failed. An unchanged shared value also preserves an acknowledged
        // grant whose write failed; only a shared change can withdraw it.
        if (
            acknowledgedConsent &&
            consentIncludesInsights(acknowledgedConsent.categories) &&
            !validConsentDecision(acknowledgedConsent)
        ) {
            acknowledgedConsent = {}
            discardQueuedEvents()
        }

        return acknowledgedConsent || sharedDecision
    }

    function currentConsentDecision() {
        var decision = readConsentDecision()
        return validConsentDecision(decision) ? decision : null
    }

    function validConsentDecision(decision) {
        if (
            !decision ||
            decision.policy_version !== config.policyVersion ||
            typeof decision.decided_at !== 'string'
        )
            return false
        var decidedAt = Date.parse(decision.decided_at)
        var age = Date.now() - decidedAt
        if (!Number.isFinite(decidedAt) || age < 0) return false
        var expiresDays = config.consentExpiresDays
        return (
            expiresDays === null ||
            (Number.isInteger(expiresDays) &&
                expiresDays >= 1 &&
                age <= expiresDays * 86400000)
        )
    }

    // Privacy Centre's runtime is the single consent surface when it is on the
    // page. Insights then neither shows a banner nor tracks before it allows
    // analytics.
    function sharedPrivacy() {
        var privacy = window.CapellPrivacy

        return privacy && typeof privacy.allows === 'function' ? privacy : null
    }

    function analyticsRefusedByProvider() {
        return providerDecision === 'denied'
    }

    function trackingAllowed() {
        if (disposed || !policyResolved || !restoredConsentReady) {
            return false
        }

        var privacy = sharedPrivacy()

        if (
            analyticsRefusedByProvider() ||
            (privacy && privacy.allows('analytics') !== true)
        ) {
            discardQueuedEvents()
            return false
        }

        var consentDecision = readConsentDecision()

        // An expired or obsolete choice still needs a fresh decision, even
        // when the current region would otherwise allow anonymous tracking.
        var allowed = consentDecision
            ? validConsentDecision(consentDecision) &&
              consentIncludesInsights(consentDecision.categories)
            : !config.consentRequired
        if (!allowed) discardQueuedEvents()
        return allowed
    }

    function applyConsentDecision(status, categories, decidedAt) {
        acknowledgedConsent = {
            status: status,
            categories: categories || [],
            policy_version: config.policyVersion,
            decided_at: decidedAt,
        }
    }

    function storeConsentDecision(status, categories, decidedAt) {
        applyConsentDecision(status, categories, decidedAt)

        try {
            var storedConsent = JSON.stringify(acknowledgedConsent)
            window.localStorage.setItem(consentStorageKey, storedConsent)
            observedSharedConsent = storedConsent
        } catch (error) {
            // Storage may be unavailable in private browsing or strict environments.
        }
    }

    function discardQueuedEvents() {
        if (flushTimer) {
            window.clearTimeout(flushTimer)
            flushTimer = null
        }

        eventQueue = []
    }

    function consentIncludesInsights(categories) {
        return (
            Array.isArray(categories) && categories.indexOf('insights') !== -1
        )
    }

    function sendJson(url, payload, handleResponse, forceFetch) {
        var json = JSON.stringify(payload)

        if (!forceFetch && navigator.sendBeacon) {
            var blob = new Blob([json], { type: 'application/json' })

            if (navigator.sendBeacon(url, blob)) {
                return
            }
        }

        fetch(url, {
            method: 'POST',
            body: json,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
            },
            keepalive: true,
        })
            .then(function (response) {
                if (disposed || !handleResponse || !response.ok) {
                    return
                }

                var contentType = response.headers.get('content-type') || ''

                if (contentType.indexOf('application/json') === -1) {
                    handleResponse(null)
                    return
                }

                response
                    .json()
                    .then(function (response) {
                        if (!disposed) handleResponse(response)
                    })
                    .catch(function () {})
            })
            .catch(function () {})
    }

    function consentPayloadForAction(action, banner) {
        if (action === 'accept') {
            return {
                status: 'accepted_all',
                terms_accepted: true,
            }
        }

        if (action === 'reject') {
            return {
                status: 'rejected_non_essential',
                terms_accepted: true,
            }
        }

        var categories = {}
        var checkboxes = banner.querySelectorAll(
            '[data-capell-insights-consent-category]',
        )

        checkboxes.forEach(function (checkbox) {
            categories[
                checkbox.getAttribute('data-capell-insights-consent-category')
            ] = checkbox.checked === true
        })

        return {
            status: 'granular',
            terms_accepted: true,
            categories: categories,
        }
    }

    function matchingConsentDecision(decision, payload) {
        if (
            !decision ||
            decision.status !== payload.status ||
            !Array.isArray(decision.categories)
        ) {
            return false
        }

        var expected = ['essential']
        var optional = ['insights', 'marketing', 'preferences']
        optional.forEach(function (category) {
            if (
                payload.status === 'accepted_all' ||
                (payload.status === 'granular' &&
                    payload.categories &&
                    payload.categories[category] === true)
            ) {
                expected.push(category)
            }
        })

        return (
            JSON.stringify(decision.categories.slice().sort()) ===
            JSON.stringify(expected.sort())
        )
    }

    function submitConsent(payload, afterConsent) {
        if (disposed) return Promise.resolve(false)
        // Include time waiting for earlier writes, transport and JSON parsing
        // in the lifetime of this choice; acknowledgement never renews it.
        var decidedAt = new Date().toISOString()
        var status = payload.status
        var currentDecision = currentConsentDecision()
        var withdrawalRevision = sharedWithdrawalRevision
        var acceptsInsights =
            status === 'accepted_all' ||
            (status === 'granular' && payload.categories?.insights === true)
        var canReuseDecision =
            !consentRequestPending &&
            !consentWrites.tail &&
            matchingConsentDecision(currentDecision, payload)
        var requestSequence = ++consentRequestSequence
        var consentJson = JSON.stringify(
            Object.assign({ policy_version: config.policyVersion }, payload),
        )

        if (
            status === 'rejected_non_essential' ||
            (status === 'granular' && payload.categories?.insights !== true)
        ) {
            if (!canReuseDecision) {
                restoredConsentReady = false
                storeConsentDecision(status, [], decidedAt)
            }
            forgetVisit()
            discardQueuedEvents()
        }

        if (canReuseDecision) {
            restoredConsentReady = true
            trackPageView()
            flushEvents()
            if (afterConsent) {
                afterConsent({
                    visit_id: currentVisitId(),
                    enabled_categories: currentDecision.categories,
                })
            }
            return Promise.resolve(true)
        }

        consentRequestPending = true

        function requestStillCurrent() {
            // Reconcile both before reading JSON and after it resolves. A
            // notification may latch withdrawal while either stage is pending.
            readConsentDecision()
            return (
                requestSequence === consentRequestSequence &&
                (!acceptsInsights ||
                    withdrawalRevision === sharedWithdrawalRevision)
            )
        }

        // Persist choices in invocation order. A newer rejection takes effect
        // locally immediately and must also be the last decision at the server.
        var performRequest = function () {
            if (disposed) return Promise.resolve(false)
            return fetch(config.consentUrl, {
                method: 'POST',
                body: consentJson,
                headers: { 'Content-Type': 'application/json' },
                keepalive: true,
            })
                .then(function (response) {
                    if (!response.ok || !requestStillCurrent()) {
                        return false
                    }

                    return response.json().then(function (response) {
                        // A refusal has no visit, and a site that records nothing,
                        // such as one behind a password, answers with none. The
                        // choice still counts.
                        var keepsNoVisit =
                            !acceptsInsights || response?.visit_id === null

                        // A later choice remains authoritative even when an earlier
                        // request or JSON body finishes afterwards.
                        if (
                            !requestStillCurrent() ||
                            !response ||
                            (!keepsNoVisit &&
                                (typeof response.visit_id !== 'string' ||
                                    response.visit_id === '')) ||
                            !matchingConsentDecision(
                                {
                                    status: status,
                                    categories: response.enabled_categories,
                                },
                                payload,
                            )
                        ) {
                            return false
                        }

                        restoredConsentReady = true
                        visitConfirmed = !keepsNoVisit
                        if (!keepsNoVisit) {
                            pageVisitId = response.visit_id
                            storeVisitId(response.visit_id)
                        }
                        storeConsentDecision(
                            status,
                            response.enabled_categories,
                            decidedAt,
                        )
                        trackPageView()
                        flushEvents()

                        if (afterConsent) {
                            afterConsent(response)
                        }

                        return true
                    })
                })
                .catch(function () {
                    return false
                })
        }
        var request = consentWrites.tail
            ? consentWrites.tail.then(performRequest)
            : performRequest()
        consentWrites.tail = request
        return request.finally(function () {
            if (consentWrites.tail === request) consentWrites.tail = null
            if (requestSequence === consentRequestSequence) {
                consentRequestPending = false
            }
        })
    }

    function publishBannerHeight(banner) {
        // Expose the banner height so the theme can reserve space and keep the
        // footer from being covered by the fixed banner.
        document.documentElement.style.setProperty(
            '--capell-insights-banner-height',
            banner.offsetHeight + 'px',
        )
    }

    function clearBannerHeight() {
        document.documentElement.style.setProperty(
            '--capell-insights-banner-height',
            '0px',
        )
    }

    function syncPrivacyConsent() {
        var privacy = sharedPrivacy()

        if (!privacy || disposed) {
            return
        }

        var allowed = privacy.allows('analytics')

        if (allowed === null || allowed === undefined) {
            return
        }

        var current = currentConsentDecision()
        var recorded = !!current && consentIncludesInsights(current.categories)

        if (allowed === true && !recorded) {
            if (lastSyncedPrivacyAllowance === true) return
            lastSyncedPrivacyAllowance = true
            submitConsent({
                status: 'granular',
                terms_accepted: true,
                source: 'privacy-center',
                categories: {
                    insights: true,
                    marketing: false,
                    preferences: false,
                },
            })
        } else if (allowed === false) {
            discardQueuedEvents()
            if (recorded && lastSyncedPrivacyAllowance !== false) {
                lastSyncedPrivacyAllowance = false
                submitConsent({
                    status: 'rejected_non_essential',
                    terms_accepted: true,
                    source: 'privacy-center',
                })
            }
        }

        if (allowed === true) lastSyncedPrivacyAllowance = true
        if (allowed === false) lastSyncedPrivacyAllowance = false
    }

    // The banner hidden, and the small link that opens it again in its place. A
    // page with a link of its own to the same address needs no second one.
    function syncConsentLink(banner) {
        var link = document.querySelector(consentLinkSelector)

        if (!link) return

        link.hidden =
            !banner.hidden ||
            !!sharedPrivacy() ||
            analyticsRefusedByProvider() ||
            Array.from(
                document.querySelectorAll('a[href$="' + consentHash + '"]'),
            ).some(function (anchor) {
                return !link.contains(anchor)
            })
    }

    function showBanner(banner) {
        banner.hidden = false
        publishBannerHeight(banner)
        syncConsentLink(banner)
    }

    function hideBanner(banner) {
        var opener = consentBannerOpener
        consentBannerReopened = false
        consentBannerOpener = null
        banner.hidden = true
        clearBannerHeight()
        syncConsentLink(banner)
        opener?.focus?.()
    }

    // Opens the choice again for somebody who asks for it, so consent can be taken
    // back as easily as it was given.
    function reopenConsentChoice(opener) {
        var privacy = sharedPrivacy()

        if (privacy) {
            if (typeof privacy.open !== 'function') return false
            privacy.open()
            return true
        }

        var banner = document.querySelector(consentBannerSelector)

        if (!banner || analyticsRefusedByProvider()) return false

        var decision = currentConsentDecision()
        banner
            .querySelectorAll('[data-capell-insights-consent-category]')
            .forEach(function (checkbox) {
                checkbox.checked =
                    !!decision &&
                    decision.categories.indexOf(
                        checkbox.getAttribute(
                            'data-capell-insights-consent-category',
                        ),
                    ) !== -1
            })
        consentBannerReopened = true
        consentBannerOpener = opener || null
        showBanner(banner)
        banner.focus?.()

        return true
    }

    function reopenFromAddress() {
        if (disposed || window.location.hash !== consentHash) return

        // The address is used up, so reloading the page does not ask again.
        if (reopenConsentChoice()) {
            window.history?.replaceState?.(
                window.history.state,
                '',
                window.location.pathname + window.location.search,
            )
        }
    }

    function reopenFromLink(event) {
        if (
            event.defaultPrevented ||
            event.button > 0 ||
            event.ctrlKey ||
            event.metaKey ||
            event.shiftKey
        ) {
            return
        }

        var anchor = event.target?.closest?.('a[href$="' + consentHash + '"]')

        if (!anchor || !reopenConsentChoice(anchor)) return

        event.preventDefault()
    }

    function reconcileConsentBanner() {
        var banner = document.querySelector(consentBannerSelector)

        if (!banner) return

        if (
            sharedPrivacy() ||
            analyticsRefusedByProvider() ||
            (policyResolved &&
                !config.consentRequired &&
                !consentBannerReopened &&
                !readConsentDecision())
        ) {
            hideBanner(banner)
        }
    }

    function initializeConsentBanner() {
        var decision = currentConsentDecision()

        // Also a browser that refused before it was asked to keep nothing else.
        if (decision && !consentIncludesInsights(decision.categories)) {
            forgetVisit()
        }

        var banner = document.querySelector(consentBannerSelector)

        if (!banner) {
            return
        }

        if (sharedPrivacy() || analyticsRefusedByProvider()) {
            hideBanner(banner)

            return
        }

        var choices = banner.querySelector(
            '[data-capell-insights-consent-choices]',
        )

        if (
            decision ||
            (policyResolved &&
                !config.consentRequired &&
                !readConsentDecision())
        ) {
            hideBanner(banner)
        } else {
            showBanner(banner)
        }

        if (typeof ResizeObserver === 'function') {
            var observer = new ResizeObserver(function () {
                if (!disposed && !banner.hidden) {
                    publishBannerHeight(banner)
                }
            })
            observer.observe(banner)
            cleanups.push(function () {
                observer.disconnect()
            })
        } else {
            listen(window, 'resize', function () {
                if (!disposed && !banner.hidden) {
                    publishBannerHeight(banner)
                }
            })
        }

        // Somebody who only looked at a choice already made may leave it as it is.
        listen(banner, 'keydown', function (event) {
            if (event.key === 'Escape' && consentBannerReopened) {
                hideBanner(banner)
            }
        })

        listen(banner, 'click', function (event) {
            if (!event.target || !event.target.closest) {
                return
            }

            var button = event.target.closest(
                '[data-capell-insights-consent-action]',
            )

            if (!button || !banner.contains(button)) {
                return
            }

            var action = button.getAttribute(
                'data-capell-insights-consent-action',
            )

            if (action === 'manage') {
                if (choices) {
                    choices.hidden = !choices.hidden
                    button.setAttribute(
                        'aria-expanded',
                        String(!choices.hidden),
                    )
                    publishBannerHeight(banner)
                }

                return
            }

            function closeBanner() {
                hideBanner(banner)
            }

            var payload = consentPayloadForAction(action, banner)

            submitConsent(payload, closeBanner).then(function () {
                var decision = currentConsentDecision()

                // A refusal holds in this browser at once, also when the server
                // could not be told, so the bar need not stay.
                if (
                    action !== 'accept' &&
                    payload.categories?.insights !== true &&
                    decision &&
                    !disposed &&
                    !banner.hidden &&
                    !consentIncludesInsights(decision.categories)
                ) {
                    closeBanner()
                }
            })
        })
    }

    // Lets the server ignore a batch it has already recorded.
    function newBeaconId() {
        try {
            return window.crypto?.randomUUID?.() ?? null
        } catch (error) {
            return null
        }
    }

    function flushEvents() {
        if (flushTimer) {
            window.clearTimeout(flushTimer)
            flushTimer = null
        }

        if (!trackingAllowed()) {
            discardQueuedEvents()
            return
        }

        if (!eventQueue.length) {
            return
        }

        var events = eventQueue.splice(0, maxBatchSize)

        var visitId =
            (visitStorageFailed && pageVisitId) ||
            currentVisitId() ||
            pageVisitId

        var payload = {
            visit_id: visitId,
            events: events,
        }
        var beaconId = newBeaconId()

        if (beaconId) {
            payload.beacon_id = beaconId
        }

        if (!visitId && document.referrer) {
            payload.referrer = document.referrer
        }

        sendJson(
            config.eventsUrl,
            payload,
            function (response) {
                if (response && response.consent_required === true) {
                    restoreVisitConsent(events, visitId)
                    return
                }

                // Refused while this answer was on its way.
                if (!trackingAllowed()) return

                visitConfirmed = true
                if (response && typeof response.visit_id === 'string') {
                    pageVisitId = response.visit_id
                    storeVisitId(response.visit_id)
                }
            },
            !visitId || !visitConfirmed,
        )

        if (eventQueue.length) {
            scheduleFlush(0)
        }
    }

    // The server recorded nothing because it has no visit for this browser.
    // Re-send the decision this browser still holds, keeping its date, then
    // send the dropped events again for the visit it returns. Only a current
    // grant is re-sent; a refusal, an expired or obsolete decision, a privacy
    // signal or a withdrawal while the request is in flight sends nothing.
    function restoreVisitConsent(events, postedVisitId) {
        // A batch sent for the old visit before the decision was re-sent goes
        // again, once, for the restored one. The restored visit itself being
        // refused stops it: nothing is retried in a loop.
        if (visitRestore === 'restored') {
            var unsent = events.filter(function (event) {
                return !resentEvents.has(event)
            })

            if (postedVisitId !== restoredVisitId && unsent.length) {
                unsent.forEach(function (event) {
                    resentEvents.add(event)
                })
                eventQueue = unsent.concat(eventQueue)
                scheduleFlush(0)
            } else {
                visitRestore = 'failed'
            }
            return
        }

        if (visitRestore === 'pending') {
            visitRestoreEvents = visitRestoreEvents.concat(events)
            return
        }

        var decision = currentConsentDecision()

        // A visit the server named on this page already carries this page's
        // decision; it is not re-sent for it.
        if (
            visitRestore !== 'idle' ||
            (postedVisitId !== null && postedVisitId === pageVisitId) ||
            !decision ||
            (decision.status !== 'accepted_all' &&
                decision.status !== 'granular') ||
            !consentIncludesInsights(decision.categories) ||
            consentRequestPending ||
            consentWrites.tail ||
            !trackingAllowed()
        ) {
            return
        }

        var withdrawalRevision = sharedWithdrawalRevision
        var categories = {}
        ;['insights', 'marketing', 'preferences'].forEach(function (category) {
            categories[category] = decision.categories.indexOf(category) !== -1
        })
        // The server dates the decision from its age on this browser's clock,
        // so a wrong clock or time zone can never move it later.
        function restoreJson() {
            return JSON.stringify({
                status: decision.status,
                terms_accepted: true,
                categories: categories,
                restore: true,
                policy_version: decision.policy_version,
                decision_age_ms: Math.max(
                    0,
                    Math.round(Date.now() - Date.parse(decision.decided_at)),
                ),
            })
        }

        function stillGranted() {
            var current = currentConsentDecision()

            return (
                !disposed &&
                withdrawalRevision === sharedWithdrawalRevision &&
                !!current &&
                current.decided_at === decision.decided_at &&
                consentIncludesInsights(current.categories) &&
                trackingAllowed()
            )
        }

        visitRestore = 'pending'
        visitRestoreEvents = events.slice()

        var performRequest = function () {
            if (!stillGranted()) return Promise.resolve(false)

            return fetch(config.consentUrl, {
                method: 'POST',
                body: restoreJson(),
                headers: { 'Content-Type': 'application/json' },
                keepalive: true,
            })
                .then(function (response) {
                    return response.ok ? response.json() : null
                })
                .then(function (response) {
                    if (
                        !response ||
                        typeof response.visit_id !== 'string' ||
                        response.visit_id === '' ||
                        !consentIncludesInsights(response.enabled_categories)
                    ) {
                        return false
                    }

                    if (!stillGranted()) {
                        return recordWithdrawalAfterRestore(request).then(
                            function () {
                                return false
                            },
                        )
                    }

                    storeVisitId(response.visit_id)
                    restoredVisitId = response.visit_id
                    pageVisitId = response.visit_id
                    visitConfirmed = true
                    return true
                })
                .catch(function () {
                    return false
                })
        }
        var request = consentWrites.tail
            ? consentWrites.tail.then(performRequest)
            : performRequest()
        consentWrites.tail = request
        return request
            .then(function (restored) {
                var held = visitRestoreEvents
                visitRestoreEvents = []
                visitRestore = restored ? 'restored' : 'failed'

                if (restored && !disposed) {
                    held.forEach(function (event) {
                        resentEvents.add(event)
                    })
                    eventQueue = held.concat(eventQueue)
                    flushEvents()
                }
            })
            .finally(function () {
                if (consentWrites.tail === request) consentWrites.tail = null
            })
    }

    // The decision was withdrawn (in this or another tab) while it was being
    // re-sent, after the server had recorded it. Record the withdrawal for the
    // visit the server just set, so its latest decision is the refusal.
    function recordWithdrawalAfterRestore(request) {
        var current = readConsentDecision()

        // A newer choice already queued behind this one is the last word at
        // the server, so nothing is added here.
        if (
            (current && consentIncludesInsights(current.categories)) ||
            consentWrites.tail !== request
        ) {
            return Promise.resolve()
        }

        var payload = {
            policy_version: config.policyVersion,
            status: 'rejected_non_essential',
            terms_accepted: true,
        }

        if (
            current &&
            current.status === 'granular' &&
            Array.isArray(current.categories)
        ) {
            payload.status = 'granular'
            payload.categories = {
                insights: false,
                marketing: current.categories.indexOf('marketing') !== -1,
                preferences: current.categories.indexOf('preferences') !== -1,
            }
        }

        // Privacy Centre already holds a choice it made; it is not mirrored back.
        if (sharedPrivacy()) payload.source = 'privacy-center'

        return fetch(config.consentUrl, {
            method: 'POST',
            body: JSON.stringify(payload),
            headers: { 'Content-Type': 'application/json' },
            keepalive: true,
        }).catch(function () {})
    }

    function scheduleFlush(delay) {
        if (flushTimer) {
            return
        }

        flushTimer = window.setTimeout(flushEvents, delay)
    }

    function queueEvent(eventPayload) {
        if (!trackingAllowed()) {
            return
        }

        // The events endpoint refuses a whole batch over one badly named custom event,
        // so a name it would refuse never joins the queue.
        if (
            eventPayload.type === 'custom' &&
            eventPayload.event_name != null &&
            eventPayload.event_name !== '' &&
            !trackedEventNamePattern.test(String(eventPayload.event_name))
        ) {
            return
        }

        sequence += 1

        eventQueue.push(
            Object.assign(
                {
                    url: window.location.href,
                    title: document.title,
                    occurred_at: new Date().toISOString(),
                    sequence: sequence,
                },
                eventPayload,
            ),
        )

        if (eventQueue.length >= maxBatchSize) {
            flushEvents()
            return
        }

        scheduleFlush(150)
    }

    function trackedElementFromTarget(target) {
        if (!target) {
            return null
        }

        if (target.closest) {
            return target
        }

        return target.parentElement || null
    }

    function ignoredBySelector(element) {
        if (!element) {
            return false
        }

        var ignoredSelectors = defaultIgnoredSelectors.concat(
            Array.isArray(config.ignoredSelectors)
                ? config.ignoredSelectors
                : [],
        )

        return ignoredSelectors.some(function (selector) {
            try {
                return (
                    element.matches(selector) ||
                    Boolean(element.closest(selector))
                )
            } catch (error) {
                return false
            }
        })
    }

    function nearestLandmark(element) {
        var landmark = element.closest(
            'main, nav, header, footer, aside, section, article, [role]',
        )

        if (!landmark) {
            return null
        }

        return (
            landmark.getAttribute('aria-label') ||
            landmark.getAttribute('role') ||
            landmark.tagName.toLowerCase()
        )
    }

    function selectorFor(element) {
        var selector = element.tagName.toLowerCase()
        var trackingElement = element.closest('[data-capell-insights]')

        if (trackingElement === element) {
            selector += '[data-capell-insights]'
        }

        return selector
    }

    function explicitTrackingElement(element) {
        return element.closest('[data-capell-insights]')
    }

    function automaticTrackingElement(element) {
        if (!config.automaticClickTracking) {
            return null
        }

        return element.closest(
            'a[href], button, input[type="submit"], button[type="submit"]',
        )
    }

    function clickName(element) {
        var explicitName = element.getAttribute('data-capell-insights')

        if (explicitName) {
            return explicitName
        }

        if (element.matches('a[href]')) {
            return 'link_click'
        }

        if (element.matches('input[type="submit"], button[type="submit"]')) {
            return 'form_submit'
        }

        return 'button_click'
    }

    function clickLabel(element) {
        return (
            element.getAttribute('data-capell-insights-label') ||
            element.getAttribute('aria-label') ||
            element.textContent.trim().replace(/\s+/g, ' ').slice(0, 255) ||
            null
        )
    }

    // An element an editor or developer named with data-capell-insights-event records a
    // custom event under that name. It was asked for explicitly, so it does not depend on
    // the click-tracking settings, but consent and ignored selectors still apply.
    function trackNamedEvent(clickedElement) {
        var eventElement =
            clickedElement &&
            clickedElement.closest('[data-capell-insights-event]')

        if (!eventElement) {
            return false
        }

        var eventName = eventElement.getAttribute('data-capell-insights-event')

        if (
            !trackedEventNamePattern.test(eventName || '') ||
            !trackingAllowed() ||
            ignoredBySelector(clickedElement) ||
            ignoredBySelector(eventElement)
        ) {
            return true
        }

        queueEvent({
            type: 'custom',
            event_name: eventName,
            label: clickLabel(eventElement),
            location: eventElement.getAttribute(
                'data-capell-insights-location',
            ),
            metadata: {
                nearest_landmark: nearestLandmark(eventElement),
            },
        })

        return true
    }

    function trackClick(event) {
        var clickedElement = trackedElementFromTarget(event.target)

        if (trackNamedEvent(clickedElement)) {
            return
        }

        if (
            !config.trackClicks ||
            !trackingAllowed() ||
            ignoredBySelector(clickedElement)
        ) {
            return
        }

        var trackingElement =
            explicitTrackingElement(clickedElement) ||
            automaticTrackingElement(clickedElement)

        if (!trackingElement || ignoredBySelector(trackingElement)) {
            return
        }

        queueEvent({
            type: 'click',
            event_name: clickName(trackingElement),
            label: clickLabel(trackingElement),
            location: trackingElement.getAttribute(
                'data-capell-insights-location',
            ),
            target_selector: selectorFor(trackingElement),
            viewport_x: Math.round(event.clientX),
            viewport_y: Math.round(event.clientY),
            document_x: Math.round(event.pageX),
            document_y: Math.round(event.pageY),
            metadata: {
                nearest_landmark: nearestLandmark(trackingElement),
            },
        })
    }

    function trackPageView() {
        if (
            initialPageViewQueued ||
            !config.trackPageViews ||
            !trackingAllowed() ||
            ignoredBySelector(document.body)
        ) {
            return
        }

        initialPageViewQueued = true
        queueEvent({ type: 'page_view' })
    }

    function resolveConsentPolicy() {
        var completed = false
        var controller = new AbortController()
        var timeout = window.setTimeout(function () {
            complete(null)
            controller.abort()
        }, 5000)

        cleanups.push(function () {
            completed = true
            window.clearTimeout(timeout)
            controller.abort()
        })

        function complete(policy) {
            if (disposed || completed) {
                return
            }

            completed = true
            window.clearTimeout(timeout)
            config.consentRequired =
                !policy || policy.consent_required !== false
            providerDecision =
                policy && typeof policy.analytics_decision === 'string'
                    ? policy.analytics_decision
                    : null
            policyResolved = true
            reconcileConsentBanner()
            trackPageView()
        }

        if (!config.consentPolicyUrl) {
            complete(null)
            return
        }

        fetch(currentOriginUrl(config.consentPolicyUrl), {
            method: 'GET',
            credentials: 'omit',
            cache: 'no-store',
            signal: controller.signal,
            headers: { Accept: 'application/json' },
        })
            .then(function (response) {
                return response.ok ? response.json() : null
            })
            .then(function (policy) {
                if (!policy || typeof policy.consent_required !== 'boolean') {
                    complete(null)
                    return
                }

                complete(policy)
            })
            .catch(function () {
                complete(null)
            })
    }

    var api = {
        dispose: dispose,
        // Restoration is read-only: an earlier choice never accepts a new
        // policy or creates another consent record without a fresh decision.
        restoreConsent: function (payload) {
            var restored =
                !disposed &&
                !consentRequestPending &&
                !consentWrites.tail &&
                matchingConsentDecision(currentConsentDecision(), payload)
            restoredConsentReady = restored
            if (!restored) discardQueuedEvents()
            else trackPageView()
            return Promise.resolve(restored)
        },
        consent: function (payload) {
            return submitConsent(payload)
        },
        track: queueEvent,
        flush: flushEvents,
    }

    window.CapellInsights = api
    listen(document, 'livewire:navigating', dispose)
    listen(window, 'storage', function (event) {
        if (
            (event.key === consentStorageKey || event.key === null) &&
            event.storageArea === window.localStorage
        ) {
            var sharedDecision = parseConsentDecision(event.newValue)
            if (
                (event.key === null ||
                    sharedConsentWithdrawn(sharedDecision)) &&
                !observedSharedWithdrawals.has(event.newValue)
            ) {
                // Repeated notifications for reconciled withdrawals predate any
                // fresh local choice. The stored value includes decided_at, so
                // a new withdrawal remains distinct even with the same choices.
                // The notification can precede a newer remote acceptance in
                // the event queue; its withdrawal must not be lost on reread.
                withdrawSharedConsent(sharedDecision, event.newValue)
            }
            readConsentDecision()
            if (!trackingAllowed()) discardQueuedEvents()
        }
    })
    listen(document, 'capell:privacy-consent-changed', function () {
        // A changed choice re-evaluates both the stored decision and any
        // queued events; the page view waits for an allowing choice.
        lastSyncedPrivacyAllowance = undefined
        syncPrivacyConsent()
        if (!trackingAllowed()) discardQueuedEvents()
        else trackPageView()
    })
    listen(document, 'click', trackClick, true)
    listen(document, 'click', reopenFromLink)
    listen(window, 'hashchange', reopenFromAddress)
    listen(window, 'pagehide', function () {
        flushEvents()
        dispose()
        // A cached document resumes without executing its inline scripts again.
        listen(
            window,
            'pageshow',
            function (event) {
                if (event.persisted) initializeTracker()
            },
            { once: true },
        )
    })
    listen(document, 'visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
            flushEvents()
        }
    })

    if (document.readyState === 'loading') {
        listen(document, 'DOMContentLoaded', initializeConsentBanner, {
            once: true,
        })
        listen(document, 'DOMContentLoaded', reopenFromAddress, {
            once: true,
        })
        listen(document, 'DOMContentLoaded', trackPageView, {
            once: true,
        })
    } else {
        initializeConsentBanner()
        reopenFromAddress()
        trackPageView()
    }

    resolveConsentPolicy()
    syncPrivacyConsent()
})()
