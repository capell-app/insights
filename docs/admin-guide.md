# Using Insights

This guide is for owners and operators who want to understand how their site and content are performing. Insights records first-party visits, page views, clicks, and visitor journeys, and shows the key numbers in one place. It respects visitor consent, so people choose whether they are measured. No technical knowledge is needed. Every step uses the labels you see on screen.

## Using Insights (how-to)

### Choose one audience and period

Open **Reports > Insights**. Choose a **Site**, a **Language** (or all that
site's languages), and **From** / **To** dates, then select **Update workspace**.
The initial window is the last seven calendar days, including today. Windows
are limited to 366 days. Changing site clears the language choice so a language
from the previous site cannot silently filter the next report.

Enable **Show trending pages** to show pages whose views increased
against the immediately preceding period of the same length. All sections share
the same audience and date range.

### Read the overview

**What needs attention?** reads Visitor-days, Page views and Engagement (clicks)
from Core’s counter, including its retained daily rollups. Visitor-days add each
day’s visitors: a person who returns on another day counts again. Popular pages,
trending pages and acquisition sources also come from Core. Insights events
continue to power journeys, actions, funnels and the visit-level digest CSV. Trending shows Core’s minimum known gain. Where historical
page counts were capped, it avoids claiming an exact previous count.

The workspace shows the latest recorded event in the selected window and warns
when there was no event in its final 24 hours. Historical windows are evaluated
against their end date, not today's date. Allow for the displayed aggregate
cache interval and queue delay. A quiet or empty report does not prove nobody
visited: consent and tracking choices affect what can be recorded.

"Insights tracking is disabled" means **Enable insights** is off in the Insights
settings. Existing reports remain available while collection is off. Turn it
back on and save to resume recording from the next page load.

### Explore a question

Expand a labelled section when you need detail:

- **Popular / Trending** shows the five leading pages and, with **Show trending pages**
  enabled, pages whose views increased over the previous equal-length period.
- **Journeys / Actions** shows up to five recent matching journeys (step counts
  and last paths, without visitor identifiers), followed by the leading tracked
  actions. Journey steps are limited to the selected dates and language.
  **Tracked events** then lists the links and buttons marked as tracked events
  (with **Track as event** in the editor, or by a developer), by name, with how
  often each was clicked and by how many visits.
- **Acquisition** shows Core’s daily referrer and campaign counts for the selected
  period, without linking sources to individual visits. Low-frequency historical
  sources may be grouped under `(other)`. **Top countries** and **Devices**
  follow, counted from the visits Insights recorded in the period: the ten
  countries most visits came from (visits with no known country are left out),
  and how many visits came from a desktop, mobile or tablet, with each one's share.
- **Funnel detail** accepts up to ten custom event names, one per line. Put the
  starting action first, then select **Update workspace**. Each rate compares
  distinct visitors at that action with visitors at the first action; it does
  not claim the visitor completed an ordered sequence.

Each section explains empty results, hides the previous report while a refresh
is loading, and repeats the stale-data warning when applicable. The journeys and actions widgets remain available on the main admin and
Marketing Studio dashboards. Use Core’s analytics dashboard for live counts.

### How to turn tracking on and choose what is measured

1. Go to **Settings** in the admin and find the **Insights** section.
2. Turn on **Enable insights**.
3. Expand **Advanced > Collection** and choose what to record using **Track page views**, **Track clicks**, **Automatic click tracking** and **Record visitor country and device type**. Country needs a location lookup on your server (a GeoIP service or an edge country header); without one, only the device type is recorded.
4. Under **Advanced > Developer: hashing and exclusions**, use **Ignored paths** to leave certain pages out of measurement, and **Ignored selectors** to leave out specific page elements from click tracking.
5. Save the settings. Changes apply from each visitor's next page load.

![A site owner configures tracking, consent, retention, and beacon behaviour.](screenshots/insights-settings-screen.png)

### How to set consent and privacy options

1. Go to **System > Insights**.
2. Review the recommended **Require consent for all regions** choice beside **Enable insights**. Existing values are not changed automatically. Find **Default consent region** under **Advanced > Consent and retention**.
3. Under **Advanced > Developer: hashing and exclusions**, turn on **Hash visitor data** to store visitor details only in a disguised form. When it is off, no visitor identifier is stored.
4. Update the **Policy version** when your privacy notice changes, so returning visitors are asked again.
5. Save the settings. Visitors see a consent banner where they can accept analytics, reject non-essential tracking, or manage their choices before anything is recorded.

### How to let visitors change their mind

Once a visitor has answered, a small **Cookie choices** link stands at the end of the page. It opens the banner again with their present choice, and **Reject non-essential** takes consent back in one press.

To put the link somewhere else, such as your footer menu or privacy page, add an ordinary link to the address `#cookie-choices`. On pages that have such a link, the small one stays away. With Privacy Centre installed, the address opens its banner instead.

The address does nothing on pages that Insights leaves out, and in a browser that sends a Do Not Track or Global Privacy Control signal: nothing is measured there.

### How to set how long data is kept

1. Go to **System > Insights**.
2. Under **Advanced > Consent and retention**, set **Retention** to the number of days you want to keep visit and event data.
3. Save the settings. Older data is removed automatically once it passes the retention period, so review or note anything important before it ages out.

## Troubleshooting

| What you see                                          | What it means                                                         | What to do                                                                                                           |
| ----------------------------------------------------- | --------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------- |
| No numbers appear on the Insights page                | Tracking is off, or no visits have been recorded yet                  | Turn on **Enable insights** in **System > Insights**, then wait for real visits                                      |
| A page you expected is missing from **Popular pages** | It may be listed under **Ignored paths**, or it has no recorded views | Check **Ignored paths** in settings, and confirm the page has had visits                                             |
| Clicks are not being recorded                         | **Track clicks** is off, or the element is excluded                   | Turn on **Track clicks**, and review **Ignored selectors** in settings                                               |
| A number drops suddenly                               | Something changed, on the site or in how visitors behave              | Look for a recent change to that page or campaign that could explain it                                              |
| Old data is missing                                   | It aged out past the **Retention** period                             | Increase **Retention** going forward; past data that was removed cannot be recovered                                 |
| A metric is unfamiliar                                | The figure measures one part of visitor behaviour                     | Note what it measures before acting; for example **Unique visits** counts distinct visitors rather than total visits |
