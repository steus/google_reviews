<?php

declare(strict_types=1);

namespace Drupal\google_reviews\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\State\StateInterface;
use Drupal\google_reviews\Entity\GoogleReviewInterface;

/**
 * Syncs Google Place reviews into google_review entities.
 *
 * Page views never call Places API. Data comes from pasted JSON, or from
 * optional API sync via cron, settings form, or Drush.
 */
class GoogleReviewsSync {

  public const STATE_LAST_SYNC = 'google_reviews.last_sync';
  public const STATE_SUMMARY = 'google_reviews.summary';

  public function __construct(
    protected GooglePlacesClient $placesClient,
    protected GoogleReviewsPasteParser $pasteParser,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected LanguageManagerInterface $languageManager,
    protected LoggerChannelInterface $logger,
    protected TimeInterface $time,
  ) {}

  /**
   * Whether automatic cron refresh is due.
   */
  public function isRefreshDue(): bool {
    if (!$this->hasCredentials()) {
      return FALSE;
    }
    $config = $this->configFactory->get('google_reviews.settings');
    $days = (int) ($config->get('refresh_days') ?: 60);
    if ($days < 1) {
      $days = 60;
    }
    $last = (int) $this->state->get(self::STATE_LAST_SYNC, 0);
    if ($last === 0) {
      return TRUE;
    }
    return ($this->time->getRequestTime() - $last) >= ($days * 86400);
  }

  /**
   * Whether API key and Place ID are configured.
   */
  public function hasCredentials(): bool {
    $config = $this->configFactory->get('google_reviews.settings');
    $place_id = trim((string) $config->get('place_id'));
    return $this->placesClient->getApiKey() !== ''
      && $this->placesClient->isValidPlaceId($place_id);
  }

  /**
   * Returns cached place summary (rating totals, URL).
   *
   * @return array{rating?: float|null, user_ratings_total?: int|null, url?: string, place_id?: string, synced_at?: int}
   */
  public function getSummary(): array {
    $summary = $this->state->get(self::STATE_SUMMARY, []);
    return is_array($summary) ? $summary : [];
  }

  /**
   * Builds the public Google reviews URL.
   */
  public function getReviewsUrl(): string {
    $config = $this->configFactory->get('google_reviews.settings');
    $custom = trim((string) $config->get('reviews_link_url'));
    if ($custom !== '') {
      return $custom;
    }
    $summary = $this->getSummary();
    if (!empty($summary['url'])) {
      return (string) $summary['url'];
    }
    $place_id = trim((string) $config->get('place_id'));
    if ($place_id !== '') {
      return 'https://search.google.com/local/reviews?placeid=' . rawurlencode($place_id);
    }
    return '';
  }

  /**
   * Imports reviews from pasted JSON. No API key is required.
   *
   * Pasted reviews are kept even below the API minimum rating: the editor
   * already chose which reviews to publish.
   *
   * @return array{ok: bool, message: string, imported: int, deleted: int}
   */
  public function importFromPaste(string $raw): array {
    $parsed = $this->pasteParser->parse($raw);
    if (!empty($parsed['error'])) {
      return [
        'ok' => FALSE,
        'message' => (string) $parsed['error'],
        'imported' => 0,
        'deleted' => 0,
      ];
    }

    $config = $this->configFactory->get('google_reviews.settings');
    $max_reviews = (int) ($config->get('max_reviews') ?: 5);
    if ($max_reviews < 1) {
      $max_reviews = 5;
    }

    return $this->importPlaceData($parsed, 0.0, $max_reviews, FALSE);
  }

  /**
   * Syncs reviews for all site languages.
   *
   * @return array{ok: bool, message: string, imported: int, deleted: int}
   */
  public function sync(): array {
    if (!$this->hasCredentials()) {
      return [
        'ok' => FALSE,
        'message' => 'Configure API key and a valid Place ID before syncing.',
        'imported' => 0,
        'deleted' => 0,
      ];
    }

    $config = $this->configFactory->get('google_reviews.settings');
    $minimum_rating = (float) ($config->get('minimum_rating') ?? 4);
    $max_reviews = (int) ($config->get('max_reviews') ?: 20);
    if ($max_reviews < 1) {
      $max_reviews = 20;
    }

    $default_langcode = $this->languageManager->getDefaultLanguage()->getId();
    $languages = $this->languageManager->getLanguages();

    $reviews_by_lang = [];
    $summary_data = NULL;
    foreach ($languages as $language) {
      $langcode = $language->getId();
      $merged = $this->fetchMergedLanguageReviews($langcode);
      if (!empty($merged['error']) && $summary_data === NULL && $langcode === $default_langcode) {
        return [
          'ok' => FALSE,
          'message' => (string) $merged['error'],
          'imported' => 0,
          'deleted' => 0,
        ];
      }
      if (!empty($merged['error'])) {
        $this->logger->warning('Skip language @lang during sync: @error', [
          '@lang' => $langcode,
          '@error' => $merged['error'],
        ]);
        continue;
      }
      $reviews_by_lang[$langcode] = $merged['reviews'];
      if ($summary_data === NULL) {
        $summary_data = $merged['summary'];
      }
    }

    if ($summary_data === NULL) {
      return [
        'ok' => FALSE,
        'message' => 'Places API returned no review data.',
        'imported' => 0,
        'deleted' => 0,
      ];
    }

    $this->state->set(self::STATE_SUMMARY, [
      'place_id' => $summary_data['place_id'] ?? $config->get('place_id'),
      'rating' => $summary_data['rating'] ?? NULL,
      'user_ratings_total' => $summary_data['user_ratings_total'] ?? NULL,
      'url' => $summary_data['url'] ?? '',
      'synced_at' => $this->time->getRequestTime(),
    ]);

    $union = [];
    foreach ($reviews_by_lang as $lang_reviews) {
      foreach ($lang_reviews as $key => $review) {
        if (!isset($union[$key])) {
          $union[$key] = $review;
        }
      }
    }
    $kept = $this->filterAndLimit(array_values($union), $minimum_rating, $max_reviews);

    $storage = $this->entityTypeManager->getStorage('google_review');
    $seen_keys = [];
    $imported = 0;

    foreach ($kept as $review) {
      $key = $this->buildGoogleKey($review);
      if ($key === '') {
        continue;
      }
      $seen_keys[] = $key;
      $entity = $this->loadByGoogleKey($key);
      if (!$entity) {
        /** @var \Drupal\google_reviews\Entity\GoogleReviewInterface $entity */
        $entity = $storage->create([
          'langcode' => $default_langcode,
          'google_key' => $key,
          'status' => TRUE,
        ]);
      }
      $default_review = $this->pickDefaultReview($reviews_by_lang, $default_langcode, $key, $review);
      $this->applyReviewValues($entity, $default_review, $default_langcode, TRUE);
      foreach ($reviews_by_lang as $langcode => $lang_reviews) {
        if ($langcode === $default_langcode || empty($lang_reviews[$key])) {
          continue;
        }
        $this->applyReviewValues($entity, $lang_reviews[$key], $langcode, FALSE);
      }
      $entity->save();
      $imported++;
    }

    $deleted = $this->deleteMissing($seen_keys);
    $this->state->set(self::STATE_LAST_SYNC, $this->time->getRequestTime());

    $this->logger->notice('Google reviews sync finished: @imported kept/updated, @deleted removed.', [
      '@imported' => $imported,
      '@deleted' => $deleted,
    ]);

    return [
      'ok' => TRUE,
      'message' => sprintf('Synced %d reviews (%d removed).', $imported, $deleted),
      'imported' => $imported,
      'deleted' => $deleted,
    ];
  }

  /**
   * Writes a normalized Place payload into entities.
   *
   * @param array<string, mixed> $data
   *
   * @return array{ok: bool, message: string, imported: int, deleted: int, seen_keys?: list<string>}
   */
  protected function importPlaceData(array $data, float $minimum_rating, int $max_reviews, bool $apply_minimum_rating): array {
    $config = $this->configFactory->get('google_reviews.settings');
    $existing = $this->getSummary();
    $default_langcode = $this->languageManager->getDefaultLanguage()->getId();

    $place_id = trim((string) ($data['place_id'] ?? ''));
    if ($place_id === '') {
      $place_id = trim((string) ($existing['place_id'] ?? $config->get('place_id') ?? ''));
    }

    $this->state->set(self::STATE_SUMMARY, [
      'place_id' => $place_id,
      'rating' => $data['rating'] ?? $existing['rating'] ?? NULL,
      'user_ratings_total' => $data['user_ratings_total'] ?? $existing['user_ratings_total'] ?? NULL,
      'url' => !empty($data['url']) ? (string) $data['url'] : (string) ($existing['url'] ?? ''),
      'synced_at' => $this->time->getRequestTime(),
    ]);

    $reviews = is_array($data['reviews'] ?? NULL) ? $data['reviews'] : [];
    $reviews = $this->filterAndLimit(
      $reviews,
      $apply_minimum_rating ? $minimum_rating : 0.0,
      $max_reviews,
    );

    $storage = $this->entityTypeManager->getStorage('google_review');
    $seen_keys = [];
    $imported = 0;

    foreach ($reviews as $review) {
      $key = $this->buildGoogleKey($review);
      if ($key === '') {
        continue;
      }
      $seen_keys[] = $key;
      $entity = $this->loadByGoogleKey($key);
      if (!$entity) {
        /** @var \Drupal\google_reviews\Entity\GoogleReviewInterface $entity */
        $entity = $storage->create([
          'langcode' => $default_langcode,
          'google_key' => $key,
          'status' => TRUE,
        ]);
      }
      $this->applyReviewValues($entity, $review, $default_langcode, TRUE);
      $entity->save();
      $imported++;
    }

    $deleted = $this->deleteMissing($seen_keys);
    $this->state->set(self::STATE_LAST_SYNC, $this->time->getRequestTime());

    $this->logger->notice('Google reviews import finished: @imported kept/updated, @deleted removed.', [
      '@imported' => $imported,
      '@deleted' => $deleted,
    ]);

    return [
      'ok' => TRUE,
      'message' => sprintf('Imported %d reviews (%d removed).', $imported, $deleted),
      'imported' => $imported,
      'deleted' => $deleted,
      'seen_keys' => $seen_keys,
    ];
  }

  /**
   * Fetches newest and most relevant reviews for one language and merges them.
   *
   * Place Details returns at most 5 reviews per request. Newest is often
   * rating-only; most relevant usually includes comments. Languages can also
   * return different relevant sets, so the caller unions them.
   *
   * @return array{
   *   reviews: array<string, array<string, mixed>>,
   *   summary: array<string, mixed>|null,
   *   error?: string
   * }
   */
  protected function fetchMergedLanguageReviews(string $language): array {
    $merged = [];
    $summary = NULL;
    $error = NULL;

    foreach (['newest', 'most_relevant'] as $sort) {
      $data = $this->placesClient->fetchPlaceDetails($language, $sort);
      if (!empty($data['error'])) {
        $error = (string) $data['error'];
        continue;
      }
      if ($summary === NULL) {
        $summary = $data;
      }
      $reviews = is_array($data['reviews'] ?? NULL) ? $data['reviews'] : [];
      foreach ($reviews as $review) {
        if (!is_array($review)) {
          continue;
        }
        $key = $this->buildGoogleKey($review);
        if ($key === '') {
          continue;
        }
        $existing_text = trim((string) ($merged[$key]['text'] ?? ''));
        $incoming_text = trim((string) ($review['text'] ?? ''));
        if (!isset($merged[$key]) || ($existing_text === '' && $incoming_text !== '')) {
          $merged[$key] = $review;
        }
      }
    }

    if ($summary === NULL) {
      return [
        'reviews' => [],
        'summary' => NULL,
        'error' => $error ?: 'Places API returned no review data.',
      ];
    }

    return [
      'reviews' => $merged,
      'summary' => $summary,
    ];
  }

  /**
   * Picks the payload used for the default translation.
   *
   * Place Details can return a review in one language and omit it in another.
   * Prefer the site default language, then the other site languages.
   *
   * @param array<string, array<string, array<string, mixed>>> $reviews_by_lang
   * @param array<string, mixed> $fallback
   *
   * @return array<string, mixed>
   */
  protected function pickDefaultReview(array $reviews_by_lang, string $default_langcode, string $key, array $fallback): array {
    $preferred = array_unique(array_merge([$default_langcode], array_keys($reviews_by_lang)));
    foreach ($preferred as $langcode) {
      if (!empty($reviews_by_lang[$langcode][$key]) && is_array($reviews_by_lang[$langcode][$key])) {
        return $reviews_by_lang[$langcode][$key];
      }
    }
    return $fallback;
  }

  /**
   * Filters by minimum rating, prefers comments, sorts newest first, slices.
   *
   * @param list<array<string, mixed>> $reviews
   *
   * @return list<array<string, mixed>>
   */
  protected function filterAndLimit(array $reviews, float $minimum_rating, int $max_reviews): array {
    $filtered = array_values(array_filter($reviews, static function (array $review) use ($minimum_rating): bool {
      return isset($review['rating']) && (float) $review['rating'] >= $minimum_rating;
    }));

    usort($filtered, static function (array $a, array $b): int {
      $a_text = trim((string) ($a['text'] ?? '')) !== '' ? 1 : 0;
      $b_text = trim((string) ($b['text'] ?? '')) !== '' ? 1 : 0;
      if ($a_text !== $b_text) {
        return $b_text <=> $a_text;
      }
      return ((int) ($b['time'] ?? 0)) <=> ((int) ($a['time'] ?? 0));
    });

    return array_slice($filtered, 0, $max_reviews);
  }

  /**
   * Builds a stable key for a Google review payload.
   *
   * @param array<string, mixed> $review
   */
  public function buildGoogleKey(array $review): string {
    $author = trim((string) ($review['author_name'] ?? ''));
    $time = (int) ($review['time'] ?? 0);
    if ($author === '' || $time < 1) {
      $text = trim((string) ($review['text'] ?? ''));
      if ($author === '' || $text === '') {
        return '';
      }
      return hash('sha256', $author . '|' . $text);
    }
    return hash('sha256', $author . '|' . $time);
  }

  /**
   * Loads a review entity by google_key.
   */
  protected function loadByGoogleKey(string $key): ?GoogleReviewInterface {
    $storage = $this->entityTypeManager->getStorage('google_review');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('google_key', $key)
      ->range(0, 1)
      ->execute();
    if (!$ids) {
      return NULL;
    }
    $entity = $storage->load(reset($ids));
    return $entity instanceof GoogleReviewInterface ? $entity : NULL;
  }

  /**
   * Applies API values onto an entity / translation.
   *
   * @param array<string, mixed> $review
   */
  protected function applyReviewValues(GoogleReviewInterface $entity, array $review, string $langcode, bool $is_default): void {
    if ($is_default) {
      if ($entity->language()->getId() !== $langcode && !$entity->isNew()) {
        // Keep default translation as source of shared fields.
        $entity = $entity->getUntranslated();
      }
      $entity->set('author_name', (string) ($review['author_name'] ?? ''));
      $author_url = (string) ($review['author_url'] ?? '');
      $photo = (string) ($review['profile_photo_url'] ?? '');
      $entity->set('author_url', $author_url !== '' ? $author_url : NULL);
      $entity->set('profile_photo_url', $photo !== '' ? $photo : NULL);
      $entity->set('rating', (float) ($review['rating'] ?? 0));
      $entity->set('review_time', (int) ($review['time'] ?? 0));
      $entity->set('review_text', (string) ($review['text'] ?? ''));
      $entity->set('relative_time', (string) ($review['relative_time_description'] ?? ''));
      $entity->set('original_language', $this->normalizeLanguage((string) ($review['original_language'] ?? '')));
      $entity->set('text_language', $this->normalizeLanguage((string) ($review['language'] ?? '')));
      $entity->set('translated', !empty($review['translated']));
      return;
    }

    if ($entity->hasTranslation($langcode)) {
      $translation = $entity->getTranslation($langcode);
    }
    else {
      $translation = $entity->addTranslation($langcode);
    }
    $translation->set('review_text', (string) ($review['text'] ?? ''));
    $translation->set('relative_time', (string) ($review['relative_time_description'] ?? ''));
    $translation->set('text_language', $this->normalizeLanguage((string) ($review['language'] ?? '')));
    $translation->set('translated', !empty($review['translated']));
    $translation->set('status', TRUE);
    if ($entity->get('original_language')->isEmpty() && !empty($review['original_language'])) {
      $entity->set('original_language', $this->normalizeLanguage((string) $review['original_language']));
    }
  }

  /**
   * Keeps the primary language subtag, for example "en-US" to "en".
   */
  protected function normalizeLanguage(string $language): string {
    $language = strtolower(trim($language));
    if ($language === '') {
      return '';
    }
    return explode('-', $language)[0];
  }

  /**
   * Deletes local reviews that were not returned by the latest sync.
   *
   * @param list<string> $seen_keys
   */
  protected function deleteMissing(array $seen_keys): int {
    $storage = $this->entityTypeManager->getStorage('google_review');
    $query = $storage->getQuery()->accessCheck(FALSE);
    if ($seen_keys) {
      $query->condition('google_key', $seen_keys, 'NOT IN');
    }
    $ids = $query->execute();
    if (!$ids) {
      return 0;
    }
    $entities = $storage->loadMultiple($ids);
    $storage->delete($entities);
    return count($entities);
  }

}
