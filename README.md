# LibCal Gantt Timeline

![Drupal](https://img.shields.io/badge/Drupal-10.2%20%7C%2011-0678BE?logo=drupal&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)
![License](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)

A Drupal block that shows upcoming Springshare **LibCal** events for the next
few weekdays, alongside building hours. Built for LSU Libraries.

![Homepage teaser: three day cards with events, building hours and weather, a weekend strip, and live open/closed status](images/example-homepage.png)

## Features

- **Two display styles**, chosen per block placement:
  - **Homepage teaser** — compact day cards (today first), a weekend strip,
    Show more / Show less, and a Full calendar link.
  - **Full grid** — one row per location, one column per weekday. It switches
    to a day-by-day agenda on narrow screens.
- **Calendar tabs** — several LibCal calendars (e.g. Events and Library
  Displays) can each be a tab.
- **Multi-day events** are drawn once, spanning the days they cover.
- **Building hours** from LibCal Hours, with live "open now" status.
- **Weather** *(optional)* — a daily forecast from the National Weather
  Service on the homepage teaser's first three days. The day carousel shows
  it for every day up to 16 days out: NWS for its week, then Open-Meteo (no
  key, CC BY 4.0, credited with a small "Forecast: Open-Meteo" link).
- **Wikipedia "On this day"** *(optional)* — an empty homepage day gets a
  random anniversary from that date, with a link to the article. It's picked
  again on every page load.
- Dark, light or auto theme, a Large text toggle, and CSS custom properties
  for theming.
- LibCal credentials stay on the server. The browser only calls this site's
  own `/libcal-gantt/events` endpoint.

## Requirements

- Drupal 10.2+ or 11, PHP 8.1+
- LibCal API access, with an API application (client ID and secret) that can
  read Events

## Installation

Add the module to `web/modules/custom/libcal_gantt`, for example as a git
submodule:

```bash
git submodule add https://github.com/lsulibraries/libcal_gantt.git web/modules/custom/libcal_gantt
drush en libcal_gantt -y
drush cr
```

Or with Composer:

```bash
composer config repositories.lsulibraries-libcal-gantt vcs https://github.com/lsulibraries/libcal_gantt
composer require lsulibraries/libcal_gantt:dev-main
```

## Configuration

### Module settings

**Admin > Configuration > Web services > LibCal Gantt Timeline**
(`/admin/config/services/libcal-gantt`)

| Setting | What to enter |
| --- | --- |
| LibCal host, Client ID, Client secret | e.g. `https://lsu.libcal.com`, plus the credentials from LibCal Admin > API |
| Calendars | One `ID[,ID...]\|Tab label[\|no-hours]` per line, e.g. `8030\|Events` and `16219\|Library Displays\|no-hours`. `no-hours` hides building hours on that tab. |
| Number of weekdays to display, Timezone | Defaults: 10 weekdays, and the site's timezone |
| Location rows | One `campus ID\|Row label` per line, e.g. `261\|Main Library`. **Save this before setting up hours.** |
| Online events row label / keywords | The label for the online row, plus fallback keywords for spotting online events |
| Full calendar URL | Where the teaser's Full calendar button goes. A placement can override it. |
| Building hours *(optional)* | An Hours feed URL, plus an optional feed URL and location ID (`lid`) for each row |
| Daily weather *(optional)* | Turn it on and enter a latitude/longitude. The contact address defaults to the site email. Days 8–16 (day carousel) use the same coordinate with Open-Meteo; nothing else to set. |
| Wikipedia "On this day" *(optional)* | Tick **Show Wikipedia "On this day" facts on empty days** |
| News and events | Calendar IDs (default 8030), category names (default `Special Collections`), the campus IDs used while no upcoming event has one of those categories (default 262), and days to look ahead (120). Read by a theme through the `libcal_gantt.news_events` service. |
| Advanced | Max events per request, and the events cache lifetime |

### For themes: next events and the latest Instagram post

Two services a theme can call when it builds a page section:

- `libcal_gantt.news_events` → `upcoming($limit)` returns the next events
  picked by the News and events settings, each with the day's forecast when
  it is 16 days away or less (the same weather service as the day carousel,
  so Open-Meteo days carry `source: open-meteo` and need its credit).
  Each event also carries its `description` and `presenter` as plain text,
  its `audience` names, whether `registration` is required, and `seats` and
  `seatsLeft` (`NULL` when LibCal sets no limit or gives no count).
- `libcal_gantt.instagram` → `latest()` returns the post the last pull saved
  (caption, permalink, date, and a local copy of its picture), or `NULL`. Add
  the cache tag `libcal_gantt:instagram` to anything that shows it.

**Instagram pull.** The Instagram API needs a long-lived token for a Business
or Creator account (Instagram API with Instagram Login). Put the token alone
in a file outside the web root, readable only by the deploy user
(`chmod 600`), and run the pull from that user's crontab, hourly:

```bash
drush php:script <module dir>/scripts/instagram_pull.php -- token=<token file>
```

Add `dry=1` to see what it would do. The pull refreshes the token weekly and
writes it back to the same file, so it stays valid as long as cron runs; after
60 days without a pull it expires and a new one has to be generated. It saves
the newest picture under `public://libcal_gantt/instagram/` and keeps only
that one. Any failure keeps the last saved post.

### Placing the block

Place **LibCal Events Gantt Chart** under **Admin > Structure > Block layout**.
Each placement has these settings:

- **Display style** — Full grid or Homepage teaser
- **Heading**, **Days shown** (3 by default) and **Full calendar URL** —
  homepage teaser only
- **Show legend**, **Theme** (dark, light or auto), and **Show light/dark toggle
  to visitors** (full grid only)

## Upgrading

After updating the files, run:

```bash
drush updb
drush cr
```

## Customizing the look

Override the CSS custom properties on `.libcal-gantt-chart` in your theme:

```css
.libcal-gantt-chart {
  --libcal-gantt-bar-bg: #003057;
  --libcal-gantt-bar-color: #fff;
  --libcal-gantt-header-bg: #f4f4f4;
  --libcal-gantt-row-label-width: 180px;
}
```

You can also style these state classes: `now_open` / `now_closed`,
`past_date`, and `empty_weekend` / `event_weekend`. Only the **Workshop**
category tag is shown. To change that, edit `CATEGORY_ALLOWLIST` in
`js/gantt-timeline.js`.

## Troubleshooting

- **JS changes don't show up:** run `drush cr` and hard-refresh the browser.
- **No weather or "On this day" facts:** check that the setting is ticked,
  then look in **Reports > Recent log messages** for `libcal_gantt` errors.
  You can also open `/libcal-gantt/events?facts=1` and check
  `onThisDayStatus`.

## Security notes

- The client secret is stored in Drupal config. Don't commit a config export
  that contains it. For production, consider the
  [Key module](https://www.drupal.org/project/key).
- The Instagram token is never stored in config or the database: only the
  token file holds it, and only the cron pull reads it.
- `/libcal-gantt/events` is public on purpose. It only returns event and hours
  data that LibCal already publishes.

## Changelog

- **2026-12-11:** News and events: each event from
  `libcal_gantt.news_events` now carries its description and presenter
  (plain text), audience, whether registration is required, and the seats
  left when LibCal gives a limit, so a theme can show them. They come from
  the same cached events request; nothing new is fetched.
- **2026-12-02:** The `|no-hours` flag on a Calendars line now works. The
  parser used to keep it in the tab label (the tab read "Library
  Displays|no-hours") and never set `showHours`, so hours still showed on
  that tab. A trailing `no-hours` now hides hours and stays out of the label,
  including the calendar options in Palefire Modular.

## License

[GPL-2.0-or-later](LICENSE)
