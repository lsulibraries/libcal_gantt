<?php

declare(strict_types=1);

namespace Drupal\libcal_gantt\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

/**
 * The latest post of one Instagram account, pulled on a schedule.
 *
 * WHY A PULL, NOT A REQUEST PER PAGE. The Instagram API (Instagram Login,
 * graph.instagram.com) needs a long-lived access token for a Business or
 * Creator account. That token is a secret, and it expires 60 days after it
 * was last refreshed. So it never goes into config or the database: it sits
 * in a file only the deploy user can read (passed to pull() by
 * scripts/instagram_pull.php, run from that user's crontab), and pages only
 * ever read what the last pull saved to State. A web request can't see the
 * token, can't slow down on Instagram and can't fail because of it.
 *
 * THE IMAGE IS COPIED. Instagram's media URLs are signed and stop working
 * after a while, and loading them would bring Instagram's CDN into every
 * page view. The pull saves the newest post's picture (a video's cover
 * frame) under public://libcal_gantt/instagram/ and keeps only that one, so
 * the theme can serve it through an image style with its real width and
 * height.
 *
 * THE TOKEN IS KEPT ALIVE. A long-lived token can be refreshed once it is a
 * day old and until it expires; each refresh gives a new 60-day token. The
 * pull refreshes it once a week (self::REFRESH_AFTER) and writes the new
 * one back to the same file, so an hourly cron keeps it valid indefinitely.
 * If cron stops for 60 days, the token dies and someone has to generate a
 * new one in the Meta developer dashboard.
 *
 * EVERYTHING FAILS SOFT. Any failure leaves the last saved post in place
 * and logs a warning to the libcal_gantt channel; latest() returns NULL
 * only when nothing was ever saved, and the theme then leaves the card out.
 */
class InstagramClient {

  /**
   * Cache tag on everything that shows the post; cleared by each new post.
   */
  public const CACHE_TAG = 'libcal_gantt:instagram';

  /**
   * State key holding the saved post and the token's last refresh time.
   */
  public const STATE_KEY = 'libcal_gantt.instagram';

  protected const API = 'https://graph.instagram.com';

  /**
   * Where the post's picture is saved; only the newest is kept.
   */
  protected const DIRECTORY = 'public://libcal_gantt/instagram';

  /**
   * Seconds between token refreshes: weekly, well inside the 60 days.
   */
  protected const REFRESH_AFTER = 604800;

  /**
   * Largest picture accepted, in bytes. Instagram's are well under this.
   */
  protected const MAX_BYTES = 12582912;

  public function __construct(
    protected readonly ClientInterface $httpClient,
    protected readonly StateInterface $state,
    protected readonly FileSystemInterface $fileSystem,
    protected readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected readonly TimeInterface $time,
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * The last saved post, or NULL when there is none.
   *
   * @return array<string, mixed>|null
   *   id, username, caption, permalink, timestamp (Unix), media_type, uri
   *   (the saved picture), width, height, checked (Unix, last pull).
   */
  public function latest(): ?array {
    $saved = $this->state->get(self::STATE_KEY, []);
    $post = $saved['post'] ?? NULL;
    if (!is_array($post) || empty($post['uri']) || !file_exists((string) $post['uri'])) {
      return NULL;
    }
    return $post + ['checked' => $saved['checked'] ?? NULL];
  }

  /**
   * Refreshes the token if due, then saves the account's newest post.
   *
   * @param string $tokenFile
   *   Path to the file holding the long-lived access token (nothing else).
   *   It must be readable and writable by the user running the pull.
   * @param bool $dry
   *   TRUE to report what would happen without refreshing, saving or
   *   clearing anything.
   *
   * @return array<int, string>
   *   Lines describing what happened, for the pull script to print.
   */
  public function pull(string $tokenFile, bool $dry = FALSE): array {
    $report = [];
    $token = is_readable($tokenFile) ? trim((string) file_get_contents($tokenFile)) : '';
    if ($token === '') {
      $this->logger->warning('Instagram: no token in @file.', ['@file' => $tokenFile]);
      return ['No token: ' . $tokenFile . ' is missing, unreadable or empty.'];
    }

    $saved = $this->state->get(self::STATE_KEY, []);
    $now = $this->time->getRequestTime();

    $refreshed = (int) ($saved['refreshed'] ?? 0);
    if ($now - $refreshed >= self::REFRESH_AFTER) {
      if ($dry) {
        $report[] = 'Would refresh the token (last refreshed ' . ($refreshed ? date('Y-m-d', $refreshed) : 'never') . ').';
      }
      else {
        $fresh = $this->request('/refresh_access_token', [
          'grant_type' => 'ig_refresh_token',
          'access_token' => $token,
        ]);
        $new = (string) ($fresh['access_token'] ?? '');
        if ($new !== '' && $this->writeToken($tokenFile, $new)) {
          $token = $new;
          $saved['refreshed'] = $now;
          $days = (int) round(((int) ($fresh['expires_in'] ?? 0)) / 86400);
          $report[] = 'Refreshed the token' . ($days ? " (valid $days days)" : '') . '.';
        }
        else {
          // A token under a day old can't be refreshed yet; an expired one
          // never can. Either way the old one is tried below.
          $report[] = 'Token refresh failed; trying the current token.';
        }
      }
    }

    $media = $this->request('/me/media', [
      'fields' => 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp,username',
      'limit' => 1,
      'access_token' => $token,
    ]);
    $item = $media['data'][0] ?? NULL;
    if (!is_array($item) || empty($item['id'])) {
      if (!$dry) {
        $this->state->set(self::STATE_KEY, $saved);
      }
      return array_merge($report, ['No post returned; the last saved post stays.']);
    }

    $previous = $saved['post'] ?? [];
    $type = (string) ($item['media_type'] ?? 'IMAGE');
    $picture = (string) ($type === 'VIDEO' ? ($item['thumbnail_url'] ?? '') : ($item['media_url'] ?? ''));
    $post = [
      'id' => (string) $item['id'],
      'username' => (string) ($item['username'] ?? ''),
      'caption' => trim((string) ($item['caption'] ?? '')),
      'permalink' => (string) ($item['permalink'] ?? ''),
      'timestamp' => strtotime((string) ($item['timestamp'] ?? '')) ?: $now,
      'media_type' => $type,
    ];

    $same = ($previous['id'] ?? '') === $post['id'] && !empty($previous['uri']) && file_exists((string) $previous['uri']);
    if ($dry) {
      $report[] = ($same ? 'Unchanged: ' : 'New post: ') . $post['permalink'] . ' (' . date('Y-m-d H:i', $post['timestamp']) . ', ' . $type . ')';
      $report[] = 'Caption: ' . mb_strimwidth(preg_replace('/\s+/u', ' ', $post['caption']) ?? '', 0, 120, '…');
      return $report;
    }

    if ($same) {
      // The caption can be edited after posting; keep the saved picture.
      $post += array_intersect_key($previous, array_flip(['uri', 'width', 'height']));
    }
    else {
      $file = $picture !== '' ? $this->savePicture($picture, $post['id']) : NULL;
      if (!$file) {
        $this->state->set(self::STATE_KEY, $saved);
        return array_merge($report, ['The new post’s picture could not be saved; the last saved post stays.']);
      }
      $post += $file;
      $report[] = 'Saved new post ' . $post['permalink'] . '.';
    }

    $changed = $post != array_intersect_key($previous, $post);
    $saved['post'] = $post;
    $saved['checked'] = $now;
    $this->state->set(self::STATE_KEY, $saved);
    if ($changed) {
      $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
    }
    elseif ($same) {
      $report[] = 'Unchanged: ' . $post['permalink'] . '.';
    }

    return $report;
  }

  /**
   * Saves the picture as the only file in self::DIRECTORY.
   *
   * @return array{uri: string, width: int, height: int}|null
   *   NULL when the download fails or isn't an image.
   */
  protected function savePicture(string $url, string $id): ?array {
    try {
      $response = $this->httpClient->request('GET', $url, ['timeout' => 20, 'connect_timeout' => 5]);
    }
    catch (GuzzleException $e) {
      $this->logger->warning('Instagram: picture download failed: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
    $body = (string) $response->getBody();
    $info = $body !== '' && strlen($body) <= self::MAX_BYTES ? @getimagesizefromstring($body) : FALSE;
    $extension = match ($info['mime'] ?? '') {
      'image/jpeg' => 'jpg',
      'image/png' => 'png',
      'image/webp' => 'webp',
      default => '',
    };
    if (!$info || $extension === '') {
      $this->logger->warning('Instagram: the post’s picture was not a JPEG, PNG or WebP image.');
      return NULL;
    }

    $directory = self::DIRECTORY;
    if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      $this->logger->warning('Instagram: @dir is not writable.', ['@dir' => $directory]);
      return NULL;
    }
    $name = preg_replace('/[^0-9A-Za-z_]/', '', $id) . '.' . $extension;
    try {
      $uri = $this->fileSystem->saveData($body, $directory . '/' . $name, FileExists::Replace);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Instagram: could not save the picture: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
    // Readable by the web server's group, which generates the image style.
    @chmod($this->fileSystem->realpath($uri) ?: $uri, 0664);

    foreach ($this->fileSystem->scanDirectory($directory, '/.*/') as $old) {
      if ($old->uri !== $uri) {
        $this->fileSystem->delete($old->uri);
      }
    }

    return ['uri' => $uri, 'width' => (int) $info[0], 'height' => (int) $info[1]];
  }

  /**
   * Replaces the token file's contents, keeping it private (0600).
   */
  protected function writeToken(string $file, string $token): bool {
    $temp = $file . '.new';
    if (@file_put_contents($temp, $token . "\n") === FALSE) {
      $this->logger->warning('Instagram: could not write the refreshed token next to @file.', ['@file' => $file]);
      return FALSE;
    }
    @chmod($temp, 0600);
    return @rename($temp, $file);
  }

  /**
   * One GET against graph.instagram.com, decoded, never allowed to throw.
   *
   * The token travels in the query string, as the API requires, so it is
   * never logged: only the path is.
   */
  protected function request(string $path, array $query): array {
    try {
      $response = $this->httpClient->request('GET', self::API . $path, [
        'query' => $query,
        'headers' => ['Accept' => 'application/json'],
        'timeout' => 10,
        'connect_timeout' => 4,
      ]);
      $data = json_decode((string) $response->getBody(), TRUE);
      return is_array($data) ? $data : [];
    }
    catch (GuzzleException $e) {
      $code = method_exists($e, 'getResponse') && $e->getResponse() ? $e->getResponse()->getStatusCode() : 0;
      $this->logger->warning('Instagram: @path failed (HTTP @code).', ['@path' => $path, '@code' => $code ?: 'none']);
      return [];
    }
  }

}
