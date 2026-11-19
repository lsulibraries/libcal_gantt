<?php

/**
 * @file
 * Saves the latest Instagram post (Drupal\libcal_gantt\Service\InstagramClient).
 *
 * Run from cron as the user that owns the token file, hourly:
 *   drush php:script <module dir>/scripts/instagram_pull.php -- token=<path>
 * Add dry=1 to print what would happen without refreshing the token,
 * saving the post or clearing caches.
 *
 * token= is a file holding only the long-lived Instagram access token
 * (Instagram API with Instagram Login, Business or Creator account). Keep
 * it outside the web root and the repo, readable and writable by that user
 * alone (chmod 600): the pull refreshes the token weekly and writes the new
 * one back to the same file.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
  return;
}

$args = [];
foreach ((isset($extra) && is_array($extra)) ? $extra : [] as $arg) {
  if (str_contains((string) $arg, '=')) {
    [$k, $v] = explode('=', (string) $arg, 2);
    $args[trim($k)] = trim($v, " \t\"'");
  }
}
// News and events (NewsEvents) is cached with the page; clearing its tag
// each hour lets a newly added event show within the hour.
if (empty($args['dry'])) {
  \Drupal\Core\Cache\Cache::invalidateTags(['libcal_gantt:news']);
}
if (empty($args['token'])) {
  echo "Pass token=<path to the file holding the Instagram access token>.\n";
  return;
}

$lines = \Drupal::service('libcal_gantt.instagram')->pull($args['token'], !empty($args['dry']));
echo date('Y-m-d H:i') . ' ' . implode("\n" . str_repeat(' ', 17), $lines) . "\n";
