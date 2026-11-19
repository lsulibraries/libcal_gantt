<?php

declare(strict_types=1);

namespace Drupal\libcal_gantt\Form;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\libcal_gantt\Service\LibCalClient;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Admin form: /admin/config/services/libcal-gantt.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * Fallback target for the site-wide "Full calendar" link.
   *
   * The real default ships in config/install/libcal_gantt.settings.yml and
   * is seeded on existing sites by libcal_gantt_update_10003(), so this
   * constant only supplies a value for a site whose saved config predates
   * the setting and has not run database updates yet. GanttChartBlock
   * reads it for the same reason.
   */
  public const DEFAULT_FULL_CALENDAR_URL = 'https://lsu.libcal.com/calendar/eventsandprogramming?cid=-1&t=m&d=0000-00-00&cal=-1&inc=0';

  protected CacheTagsInvalidatorInterface $cacheTagsInvalidator;

  public static function create(ContainerInterface $container): static {
    /** @var static $instance */
    $instance = parent::create($container);
    $instance->cacheTagsInvalidator = $container->get('cache_tags.invalidator');
    return $instance;
  }

  protected function getEditableConfigNames(): array {
    return ['libcal_gantt.settings'];
  }

  public function getFormId(): string {
    return 'libcal_gantt_settings_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('libcal_gantt.settings');

    $form['api'] = [
      '#type' => 'details',
      '#title' => $this->t('Springshare / LibCal API'),
      '#open' => TRUE,
    ];

    $form['api']['host'] = [
      '#type' => 'url',
      '#title' => $this->t('LibCal host'),
      '#default_value' => $config->get('host'),
      '#description' => $this->t('Your LibCal instance base URL, e.g. https://yourlibrary.libcal.com (no trailing slash).'),
      '#required' => TRUE,
    ];

    $form['api']['client_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Client ID'),
      '#default_value' => $config->get('client_id'),
      '#description' => $this->t('From LibCal Admin > API > API Authentication > Create New Application. Grant the application read access to Events.'),
      '#required' => TRUE,
    ];

    $form['api']['client_secret'] = [
      '#type' => 'password',
      '#title' => $this->t('Client secret'),
      '#description' => $config->get('client_secret')
        ? $this->t('A secret is currently stored. Leave blank to keep it. For production, consider moving this to the Key module rather than plain site configuration.')
        : $this->t('For production, consider storing this via the Key module rather than plain site configuration.'),
    ];

    $form['api']['calendars'] = [
      '#type' => 'textarea',
      '#rows' => 3,
      '#title' => $this->t('Calendars'),
      '#default_value' => $config->get('calendars') ?: "8030|Events\n16219|Library Displays|no-hours",
      '#description' => $this->t('One calendar per line, as "calendar ID[,ID...]|Tab label[|no-hours]" - e.g. "8030|Events" or "8030,8031|Combined View" to merge several LibCal calendars into one tab. Each line becomes its own switchable tab above the chart, in the order listed here - the first line is shown by default. Calendar IDs come from LibCal Admin > Calendars. Add "|no-hours" at the end of a line for a calendar whose events aren\'t tied to building hours (e.g. always-visible physical displays) - that tab hides the Opens/Closes captions and the open/closed indicator, which would otherwise describe something unrelated to what it shows. If you only ever want one combined view with no tabs at all, just list a single line here.'),
      '#required' => TRUE,
    ];

    $form['display'] = [
      '#type' => 'details',
      '#title' => $this->t('Display window'),
      '#open' => TRUE,
    ];

    $form['display']['weekday_count'] = [
      '#type' => 'number',
      '#title' => $this->t('Number of weekdays to display'),
      '#default_value' => $config->get('weekday_count') ?: 10,
      '#min' => 1,
      '#max' => 30,
    ];

    // "Day starts at"/"Day ends at" used to live here. They dated from the
    // original time-axis layout, where a day column's width was a time
    // scale and events were positioned within that window. Bars have been
    // full-width and stacked (sorted by start time, not placed by it) for
    // a long time, and the hours captions stopped comparing against the
    // window before that - so both fields had no remaining effect except
    // an actively harmful one: they clipped event start times, which
    // mis-sorted anything outside the window and silently dropped
    // multi-day events that fell entirely outside it. Removed in favour of
    // reporting each event's real start time. See libcal_gantt_update_10001().
    $form['display']['timezone'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Timezone'),
      '#default_value' => $config->get('timezone'),
      '#description' => $this->t('PHP timezone identifier, e.g. America/Chicago. Leave blank to use the site default (%default).', [
        '%default' => $this->config('system.date')->get('timezone.default'),
      ]),
    ];

    $form['display']['campus_rows'] = [
      '#type' => 'textarea',
      '#rows' => 4,
      '#title' => $this->t('Location rows'),
      '#default_value' => $config->get('campus_rows') ?: "261|Main Library\n262|Hill Memorial Library",
      '#description' => $this->t('One row per line, as "campus ID|Row label" - e.g. "261|Main Library". The campus ID comes from each event\'s LibCal campus assignment (Admin > Calendars, or visible in a raw API response as campus.id) - NOT the location/room ID. This is a fixed allowlist: only events belonging to one of these campuses, or detected as an online event (see below), are shown on the chart at all; anything else is left off entirely rather than dumped into a generic row. Rows appear on the chart with the online-events row always first, followed by these campus rows in the order listed here. Save this field first, then a dedicated Hours feed URL field for each row listed here will appear in "Building hours" below.'),
      '#required' => TRUE,
    ];

    $form['display']['online_row_label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Online events row label'),
      '#default_value' => $config->get('online_row_label') ?: 'Online Event',
      '#description' => $this->t('Row label for online/virtual events. Always appears first, ahead of the location rows above.'),
      '#required' => TRUE,
    ];

    $form['display']['online_location_keywords'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Online location keywords (fallback)'),
      '#default_value' => $config->get('online_location_keywords') ?: 'online,virtual',
      '#description' => $this->t('Events set up with LibCal\'s own "Online Event" meeting integration (Zoom, Teams, etc.) are always detected automatically - no configuration needed for those, even when their location field is blank, which is normal for them. This keyword list is only a fallback for events that are online WITHOUT using that integration - e.g. a location literally named "Online" or "Zoom." Comma-separated, case-insensitive, matched as a substring against the location text. Leave blank to disable the fallback and rely only on LibCal\'s own online-meeting fields.'),
    ];

    // Site-wide because the destination of this link is a property of the
    // library, not of one block placement: without it the URL has to be
    // retyped on every teaser that is placed. A placement can still
    // override it in the block form when a second teaser genuinely needs a
    // different target.
    $form['display']['full_calendar_url'] = [
      // Not '#type' => 'url', which requires an absolute URL and would
      // reject the perfectly valid /events.
      '#type' => 'textfield',
      '#title' => $this->t('Full calendar URL'),
      '#default_value' => $config->get('full_calendar_url') ?? self::DEFAULT_FULL_CALENDAR_URL,
      '#maxlength' => 255,
      '#description' => $this->t('Target of the "Full calendar" link on the homepage teaser. Accepts an absolute URL (https://lsu.libcal.com/...) or a root-relative path (/events). Block placements that leave their own "Full calendar URL" empty inherit this value. Clearing this field renders the teaser with no "Full calendar" link at all.'),
    ];

    $form['hours'] = [
      '#type' => 'details',
      '#title' => $this->t('Building hours (optional)'),
      '#open' => (bool) $config->get('hours_feed_url') || (bool) array_filter((array) $config->get('campus_hours_feed_urls')),
      '#description' => $this->t('Shows each location\'s open/close times as small captions on the grid ("Opens 7:00 AM" above the day\'s events, "Closes 9:00 PM" below them, or "Closed" for the whole day), and as a text line per location in the mobile agenda. This uses a different part of LibCal than Events above: a public JSON feed you generate yourself, not the OAuth API.'),
    ];

    $form['hours']['hours_feed_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Hours feed URL (default)'),
      '#default_value' => $config->get('hours_feed_url'),
      '#description' => $this->t('In LibCal, go to Admin > Hours > Widgets > Weekly Data, set "# Weeks to Show" high enough to cover this chart plus a few "show more" clicks (e.g. 6), choose JSON as the format, click Generate Code/Preview, and paste the resulting URL here. This is the fallback used by any row below that doesn\'t have its own feed URL set - on a single-building site, setting just this one field covers every row. Leave blank (and leave every row\'s own feed URL blank too) to hide hours entirely. Note: LibCal commonly bundles every building into ONE feed response rather than giving each its own URL - if that\'s the case here, every row below will end up using this same URL, and each row\'s "Location ID (lid)" field (not its own separate URL) is what tells them apart. LibCal has changed this widget\'s exact JSON field names across versions, so double-check the hours look right against a real day once this is set - see the module README for how to adjust field-name parsing if needed.'),
    ];

    // One dedicated URL + lid field pair per row currently configured in
    // "Location rows" above, so a multi-building site can give each row
    // its own Hours feed without cramming a URL into that textarea.
    // Generated dynamically from the saved campus_rows config (not the
    // form's current, possibly-unsaved textarea value) - editing
    // "Location rows" and saving is what adds/removes a row's fields
    // here.
    $campusRows = LibCalClient::parseCampusRows((string) $config->get('campus_rows'));
    if ($campusRows) {
      $form['hours']['campus_hours_feed_urls'] = [
        '#type' => 'container',
        '#tree' => TRUE,
      ];
      $form['hours']['campus_hours_lids'] = [
        '#type' => 'container',
        '#tree' => TRUE,
      ];
      foreach ($campusRows as $campusId => $label) {
        $form['hours']['campus_hours_feed_urls'][$campusId] = [
          '#type' => 'url',
          '#title' => $this->t('Hours feed URL for @label', ['@label' => $label]),
          '#default_value' => $config->get('campus_hours_feed_urls.' . $campusId),
          '#description' => $this->t('Optional - only needed if @label\'s feed is a genuinely different URL than the site-wide default above. Most LibCal sites can leave this blank and just set "Location ID (lid)" below instead - see its description.'),
        ];
        $form['hours']['campus_hours_lids'][$campusId] = [
          '#type' => 'number',
          '#title' => $this->t('Location ID (lid) for @label', ['@label' => $label]),
          '#default_value' => $config->get('campus_hours_lids.' . $campusId),
          '#min' => 1,
          '#description' => $this->t('Only needed if the Hours feed URL this row uses (its own above, or the site-wide default) returns MULTIPLE buildings in one response - open the feed URL directly in a browser and look for a top-level "locations" array; if you see one, each entry has an "lid" number and a "name" - enter @label\'s lid here so its hours aren\'t mixed up with another building\'s. Leave blank if the feed only ever returns one location (no "locations" wrapper).', ['@label' => $label]),
        ];
      }
    }

    $form['hours']['hours_cache_ttl'] = [
      '#type' => 'number',
      '#title' => $this->t('Hours cache lifetime (seconds)'),
      '#default_value' => $config->get('hours_cache_ttl') ?: 3600,
      '#min' => 60,
      '#description' => $this->t('Hours change far less often than events, so this defaults to a much longer cache than the events cache above.'),
    ];

    $form['weather'] = [
      '#type' => 'details',
      '#title' => $this->t('Daily weather (optional)'),
      '#description' => $this->t('Adds one forecast line to each day in the homepage strip, under that day\'s building hours. Data comes from the National Weather Service (api.weather.gov), which needs no API key. Off by default; a forecast never delays or blocks the events feed - if the request fails the line is simply not rendered.'),
    ];

    $form['weather']['show_weather'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show a daily forecast in the homepage hours strip'),
      '#default_value' => (bool) $config->get('show_weather'),
      '#description' => $this->t('Only the first three days of the current window are ever given a forecast, and only on the initial view - not on days revealed by "Show more", where the forecast would be too far out to trust.'),
    ];

    // NWS has no ZIP or place lookup - a coordinate is the only thing its
    // API accepts. Typed in once rather than geocoded, since geocoding would
    // add a second external dependency to resolve an address that does not
    // move. One point covers every location in the chart; buildings a few
    // blocks apart share a forecast grid.
    $form['weather']['weather_lat'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Latitude'),
      '#default_value' => (string) $config->get('weather_lat'),
      '#size' => 16,
      '#description' => $this->t('Decimal degrees, e.g. 30.4133. Use one point near your buildings - not a ZIP code, which this API does not accept.'),
      '#states' => [
        'visible' => [':input[name="show_weather"]' => ['checked' => TRUE]],
      ],
    ];

    $form['weather']['weather_lon'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Longitude'),
      '#default_value' => (string) $config->get('weather_lon'),
      '#size' => 16,
      '#description' => $this->t('Decimal degrees, negative in the Americas, e.g. -91.1800.'),
      '#states' => [
        'visible' => [':input[name="show_weather"]' => ['checked' => TRUE]],
      ],
    ];

    $form['weather']['weather_contact'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Contact address for the weather API'),
      '#default_value' => (string) $config->get('weather_contact'),
      '#description' => $this->t('The National Weather Service asks every caller to identify itself with a contact address and refuses requests that do not. Defaults to this site\'s email address if left blank. A missing or rejected contact is the most common reason a correctly configured forecast still shows nothing.'),
      '#states' => [
        'visible' => [':input[name="show_weather"]' => ['checked' => TRUE]],
      ],
    ];

    $form['weather']['weather_cache_ttl'] = [
      '#type' => 'number',
      '#title' => $this->t('Weather cache lifetime (seconds)'),
      '#default_value' => $config->get('weather_cache_ttl') ?: 1800,
      '#min' => 300,
      '#description' => $this->t('A forecast is only revised a few times a day, so there is nothing to gain from fetching it more often than this. The coordinate-to-forecast-grid lookup is cached separately for a month, since it only changes if the weather service redraws its grid.'),
      '#states' => [
        'visible' => [':input[name="show_weather"]' => ['checked' => TRUE]],
      ],
    ];

    $form['on_this_day'] = [
      '#type' => 'details',
      '#title' => $this->t('Wikipedia "On this day" (optional)'),
      '#description' => $this->t('Fills homepage day cards that have nothing scheduled with one anniversary from that date, taken from the "On this day" list on Wikipedia\'s Main Page (no API key). A different one is picked at random on each page load. Days with events are never affected, and if Wikipedia does not answer the card simply shows "Nothing scheduled" as before.'),
    ];

    $form['on_this_day']['show_on_this_day'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show Wikipedia "On this day" facts on empty days'),
      '#default_value' => (bool) $config->get('show_on_this_day'),
      '#description' => $this->t('Homepage display style only; the full grid never shows them. Requests are made by this server, not by visitors\' browsers, and identify themselves with this site\'s email address as Wikimedia asks.'),
    ];

    $form['on_this_day']['on_this_day_cache_ttl'] = [
      '#type' => 'number',
      '#title' => $this->t('"On this day" cache lifetime (seconds)'),
      '#default_value' => $config->get('on_this_day_cache_ttl') ?: 86400,
      '#min' => 3600,
      '#description' => $this->t('The list for a date rarely changes, so one fetch per date per day is plenty. The random pick still happens on every page load; only the list is cached.'),
      '#states' => [
        'visible' => [':input[name="show_on_this_day"]' => ['checked' => TRUE]],
      ],
    ];

    $form['news'] = [
      '#type' => 'details',
      '#title' => $this->t('News and events'),
      '#description' => $this->t('The next few events for a page section, such as Special Collections’ News and events. Events with one of the categories below are shown; while no upcoming event has one, every event at the listed libraries is shown instead.'),
    ];

    $form['news']['news_calendar_ids'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Calendar IDs'),
      '#default_value' => $config->get('news_calendar_ids') ?? '8030',
      '#description' => $this->t('LibCal calendar IDs to read, comma-separated (8030 is Events & Programming).'),
    ];

    $form['news']['news_categories'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Categories'),
      '#default_value' => $config->get('news_categories') ?? 'Special Collections',
      '#description' => $this->t('LibCal category names, comma-separated, as they appear in LibCal (capitals don’t matter).'),
    ];

    $form['news']['news_campus_ids'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Libraries while untagged'),
      '#default_value' => $config->get('news_campus_ids') ?? '262',
      '#description' => $this->t('LibCal campus IDs, comma-separated (262 is Hill Memorial Library). Used only while no upcoming event has one of the categories.'),
    ];

    $form['news']['news_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Days to look ahead'),
      '#default_value' => $config->get('news_days') ?: 120,
      '#min' => 7,
      '#max' => 365,
    ];

    $form['advanced'] = [
      '#type' => 'details',
      '#title' => $this->t('Advanced'),
    ];

    $form['advanced']['event_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Max events per calendar request'),
      '#default_value' => $config->get('event_limit') ?: 100,
      '#min' => 1,
    ];

    $form['advanced']['cache_ttl'] = [
      '#type' => 'number',
      '#title' => $this->t('Cache lifetime (seconds)'),
      '#default_value' => $config->get('cache_ttl') ?: 900,
      '#min' => 60,
      '#description' => $this->t('How long fetched events are cached before LibCal is queried again.'),
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * Rejects coordinates the weather API would answer for but shouldn't.
   *
   * Validated here rather than left to WeatherClient, which can only fail
   * silently: without this, a transposed pair or a stray character is
   * indistinguishable, on the front end, from an API outage - the row just
   * never appears and there is nothing to look at. An out-of-range or
   * non-numeric value is caught, and so is enabling the feature with no
   * coordinate at all.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    // Checked before the weather block below, which returns early. A bare
    // "events" would resolve relative to whatever path the teaser happens
    // to be rendered on, so the link would work on the homepage and break
    // everywhere else - worth catching at save time rather than in
    // production.
    $fullCalendarUrl = trim((string) $form_state->getValue('full_calendar_url'));
    if ($fullCalendarUrl !== '' && !preg_match('#^(https?://|/)#i', $fullCalendarUrl)) {
      $form_state->setErrorByName('full_calendar_url', $this->t('The full calendar URL must begin with https://, http:// or / so it resolves the same way on every page.'));
    }

    if (!$form_state->getValue('show_weather')) {
      return;
    }

    foreach (['weather_lat' => 90, 'weather_lon' => 180] as $key => $limit) {
      $raw = trim((string) $form_state->getValue($key));
      if ($raw === '') {
        $form_state->setErrorByName($key, $this->t('A latitude and longitude are both required to show the weather, since the National Weather Service API has no ZIP code or place lookup.'));
        continue;
      }
      if (!is_numeric($raw) || abs((float) $raw) > $limit) {
        $form_state->setErrorByName($key, $this->t('@field must be a number between -@limit and @limit, in decimal degrees.', [
          '@field' => $form['weather'][$key]['#title'],
          '@limit' => $limit,
        ]));
      }
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('libcal_gantt.settings');

    $config
      ->set('host', rtrim((string) $form_state->getValue('host'), '/'))
      ->set('client_id', (string) $form_state->getValue('client_id'))
      ->set('calendars', (string) $form_state->getValue('calendars'))
      ->set('weekday_count', (int) $form_state->getValue('weekday_count'))
      ->set('event_limit', (int) $form_state->getValue('event_limit'))
      ->set('cache_ttl', (int) $form_state->getValue('cache_ttl'))
      ->set('timezone', (string) $form_state->getValue('timezone'))
      ->set('hours_feed_url', trim((string) $form_state->getValue('hours_feed_url')))
      ->set('hours_cache_ttl', (int) $form_state->getValue('hours_cache_ttl'))
      ->set('campus_rows', (string) $form_state->getValue('campus_rows'))
      ->set('online_row_label', trim((string) $form_state->getValue('online_row_label')))
      ->set('online_location_keywords', (string) $form_state->getValue('online_location_keywords'))
      ->set('full_calendar_url', trim((string) $form_state->getValue('full_calendar_url')))
      ->set('show_weather', (bool) $form_state->getValue('show_weather'))
      // Saved as trimmed strings, not cast to float, so an unset coordinate
      // stays empty rather than becoming 0.0 - see the note in
      // libcal_gantt.schema.yml.
      ->set('weather_lat', trim((string) $form_state->getValue('weather_lat')))
      ->set('weather_lon', trim((string) $form_state->getValue('weather_lon')))
      ->set('weather_contact', trim((string) $form_state->getValue('weather_contact')))
      ->set('weather_cache_ttl', (int) $form_state->getValue('weather_cache_ttl'))
      ->set('show_on_this_day', (bool) $form_state->getValue('show_on_this_day'))
      ->set('on_this_day_cache_ttl', (int) $form_state->getValue('on_this_day_cache_ttl'))
      ->set('news_calendar_ids', trim((string) $form_state->getValue('news_calendar_ids')))
      ->set('news_categories', trim((string) $form_state->getValue('news_categories')))
      ->set('news_campus_ids', trim((string) $form_state->getValue('news_campus_ids')))
      ->set('news_days', (int) $form_state->getValue('news_days'));

    // Only the per-row URL fields that were actually rendered (i.e. rows
    // currently in "Location rows") are in $form_state - trim and drop
    // blanks so config doesn't accumulate stale entries for rows that get
    // renamed or removed later.
    $campusHoursFeedUrls = [];
    foreach ((array) $form_state->getValue('campus_hours_feed_urls', []) as $campusId => $url) {
      $url = trim((string) $url);
      if ($url !== '') {
        $campusHoursFeedUrls[(int) $campusId] = $url;
      }
    }
    $config->set('campus_hours_feed_urls', $campusHoursFeedUrls);

    // Same treatment for the per-row lid fields - only non-blank, valid
    // (>0) values are kept.
    $campusHoursLids = [];
    foreach ((array) $form_state->getValue('campus_hours_lids', []) as $campusId => $lid) {
      $lid = trim((string) $lid);
      if ($lid !== '' && (int) $lid > 0) {
        $campusHoursLids[(int) $campusId] = (int) $lid;
      }
    }
    $config->set('campus_hours_lids', $campusHoursLids);

    $secret = $form_state->getValue('client_secret');
    if ($secret !== '' && $secret !== NULL) {
      $config->set('client_secret', (string) $secret);
    }

    $config->save();

    // Credentials or display settings changed - drop any cached token
    // and event lists so the new settings take effect immediately rather
    // than waiting out the old cache TTL.
    $this->cacheTagsInvalidator->invalidateTags([LibCalClient::CACHE_TAG]);

    parent::submitForm($form, $form_state);
  }

}
