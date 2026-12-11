<?php

declare(strict_types=1);

namespace Drupal\libcal_gantt\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * One unit's next few events, with the forecast for those close enough.
 *
 * For a page section (the Palefire theme's News and events) rather than the
 * Gantt chart or the day carousel: no day grid, no hours, just the next
 * events in order, looked ahead `news_days` days.
 *
 * WHICH EVENTS. Events whose LibCal category is one of `news_categories`
 * (names, comma-separated, matched without regard to case). While no
 * upcoming event carries such a category, every event at one of the
 * `news_campus_ids` libraries is used instead, so the section isn't empty
 * before staff start tagging. upcoming() reports which rule applied.
 *
 * WEATHER. Through WeatherClient::getForecast(), so the same horizon and
 * sources as the carousel: the National Weather Service's week, Open-Meteo
 * out to day 16 (credited by `source`), nothing past that. A date with no
 * forecast simply has no `weather`.
 *
 * Fails soft like the rest of the module: no LibCal answer, no events.
 */
class NewsEvents {

  public function __construct(
    protected readonly LibCalClient $libcal,
    protected readonly WeatherClient $weather,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly TimeInterface $time,
  ) {}

  /**
   * The next events.
   *
   * @param int $limit
   *   How many to return at most.
   *
   * @return array{events: array<int, array<string, mixed>>, rule: string, timezone: string}
   *   rule is 'category', 'campus' or '' (nothing found). Each event: id,
   *   title, url, location, categories (names), campusId, start and end
   *   (\DateTimeImmutable in the site timezone), allDay, image, imageAlt,
   *   description and presenter (plain text, '' if none), audience (names),
   *   registration (bool), seats and seatsLeft (int, or NULL when LibCal
   *   gives no limit or no count), weather (WeatherClient's summary for its
   *   first day, or NULL).
   */
  public function upcoming(int $limit = 4): array {
    $config = $this->configFactory->get('libcal_gantt.settings');
    $timezone = $this->timezone();
    $none = ['events' => [], 'rule' => '', 'timezone' => $timezone->getName()];

    $calendars = self::ids((string) ($config->get('news_calendar_ids') ?? '8030'));
    if (!$calendars) {
      return $none;
    }
    $days = max(7, min(365, (int) ($config->get('news_days') ?: 120)));
    $now = (new \DateTimeImmutable('@' . $this->time->getRequestTime()))->setTimezone($timezone);

    $events = [];
    foreach ($this->libcal->getUpcomingEvents($calendars, $now->format('Y-m-d'), $days) as $raw) {
      $event = $this->normalize($raw, $timezone);
      // Still to come, or under way.
      if ($event && $event['end'] >= $now) {
        $events[] = $event;
      }
    }

    $wanted = array_map('mb_strtolower', array_filter(array_map('trim', explode(',', (string) ($config->get('news_categories') ?? 'Special Collections')))));
    $rule = 'category';
    $picked = array_filter($events, static fn (array $e): bool => (bool) array_intersect($wanted, array_map('mb_strtolower', $e['categories'])));
    if (!$picked) {
      $campuses = self::ids((string) ($config->get('news_campus_ids') ?? '262'));
      $rule = 'campus';
      $picked = array_filter($events, static fn (array $e): bool => in_array($e['campusId'], $campuses, TRUE));
    }
    if (!$picked) {
      return $none;
    }

    // One event can come back from two merged calendars.
    $unique = [];
    foreach ($picked as $event) {
      $unique[$event['id'] ?: $event['title'] . $event['start']->format('c')] ??= $event;
    }
    $picked = array_values($unique);
    usort($picked, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
    $picked = array_slice($picked, 0, max(1, $limit));

    $dates = array_values(array_unique(array_map(static fn (array $e): string => $e['start']->format('Y-m-d'), $picked)));
    $forecast = $this->weather->getForecast($dates, $timezone);
    foreach ($picked as &$event) {
      $event['weather'] = $forecast[$event['start']->format('Y-m-d')] ?? NULL;
    }
    unset($event);

    return ['events' => $picked, 'rule' => $rule, 'timezone' => $timezone->getName()];
  }

  /**
   * The fields a page needs from one raw LibCal event, or NULL.
   */
  protected function normalize(array $raw, \DateTimeZone $timezone): ?array {
    try {
      $start = (new \DateTimeImmutable((string) ($raw['start'] ?? '')))->setTimezone($timezone);
      $end = !empty($raw['end']) ? (new \DateTimeImmutable((string) $raw['end']))->setTimezone($timezone) : $start;
    }
    catch (\Exception) {
      return NULL;
    }
    $title = trim(html_entity_decode(strip_tags((string) ($raw['title'] ?? '')), ENT_QUOTES | ENT_HTML5));
    if ($title === '') {
      return NULL;
    }

    $categories = [];
    foreach ((array) ($raw['category'] ?? []) as $category) {
      $name = trim((string) (is_array($category) ? ($category['name'] ?? '') : $category));
      if ($name !== '') {
        $categories[] = $name;
      }
    }
    $location = $raw['location'] ?? '';
    $url = $raw['url'] ?? '';
    $image = $raw['featured_image'] ?? '';

    $audience = [];
    foreach ((array) ($raw['audience'] ?? []) as $group) {
      $name = self::plain((string) (is_array($group) ? ($group['name'] ?? '') : $group));
      if ($name !== '') {
        $audience[] = $name;
      }
    }

    // Seats: a number, or {total, taken} on some versions of the API.
    // 0 or nothing means no limit, so no count.
    $seats = $raw['seats'] ?? NULL;
    $taken = $raw['seats_taken'] ?? NULL;
    if (is_array($seats)) {
      $taken = $seats['taken'] ?? $seats['seats_taken'] ?? $taken;
      $seats = $seats['total'] ?? $seats['seats'] ?? NULL;
    }
    $seats = is_numeric($seats) && (int) $seats > 0 ? (int) $seats : NULL;
    $left = $seats !== NULL && is_numeric($taken) ? max(0, $seats - (int) $taken) : NULL;

    return [
      'id' => (string) ($raw['id'] ?? ''),
      'title' => $title,
      'url' => (string) (is_array($url) ? ($url['public'] ?? '') : $url),
      'location' => trim((string) (is_array($location) ? ($location['name'] ?? '') : $location)),
      'categories' => array_values(array_unique($categories)),
      'campusId' => (int) (is_array($raw['campus'] ?? NULL) ? ($raw['campus']['id'] ?? 0) : ($raw['campus'] ?? 0)),
      'start' => $start,
      'end' => $end < $start ? $start : $end,
      'allDay' => !empty($raw['allday']),
      'image' => (string) (is_array($image) ? ($image['url'] ?? '') : $image),
      'imageAlt' => trim((string) ($raw['featured_image_alt_text'] ?? '')),
      'description' => self::plain((string) ($raw['description'] ?? '')),
      'presenter' => self::plain((string) ($raw['presenter'] ?? '')),
      'audience' => array_values(array_unique($audience)),
      'registration' => !empty($raw['registration']),
      'seats' => $seats,
      'seatsLeft' => $left,
    ];
  }

  /**
   * Plain text from LibCal's HTML: tags out, entities decoded, one line.
   */
  protected static function plain(string $html): string {
    $text = preg_replace('#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', ' ', $html) ?? $html;
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
    return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
  }

  /**
   * The site timezone, as GanttEventsController resolves it.
   */
  protected function timezone(): \DateTimeZone {
    $name = (string) ($this->configFactory->get('libcal_gantt.settings')->get('timezone')
      ?: $this->configFactory->get('system.date')->get('timezone.default')
      ?: date_default_timezone_get());
    try {
      return new \DateTimeZone($name);
    }
    catch (\Exception) {
      return new \DateTimeZone('UTC');
    }
  }

  /**
   * Positive integers from a comma-separated list.
   *
   * @return array<int, int>
   */
  protected static function ids(string $raw): array {
    return array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)), static fn (int $id): bool => $id > 0)));
  }

}
