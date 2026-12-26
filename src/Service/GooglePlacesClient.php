<?php

declare(strict_types=1);

namespace Drupal\google_reviews\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Site\Settings;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Fetches Place Details (reviews) from the legacy Google Places API.
 */
class GooglePlacesClient {

  public const PLACE_ID_PATTERN = '/^[A-Za-z0-9_-]{10,255}$/';

  /**
   * Settings.php key for the Places API key (preferred over config).
   */
  public const SETTINGS_API_KEY = 'google_reviews.api_key';

  public function __construct(
    protected ClientInterface $httpClient,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerChannelInterface $logger,
    protected Settings $settings,
  ) {}

  /**
   * Validates a Google Place ID.
   */
  public function isValidPlaceId(string $place_id): bool {
    return (bool) preg_match(self::PLACE_ID_PATTERN, $place_id);
  }

  /**
   * Resolves the API key: settings.php first, then module config.
   */
  public function getApiKey(): string {
    $from_settings = trim((string) $this->settings->get(self::SETTINGS_API_KEY, ''));
    if ($from_settings !== '') {
      return $from_settings;
    }
    return trim((string) $this->configFactory->get('google_reviews.settings')->get('api_key'));
  }

  /**
   * Whether the API key comes from settings.php.
   */
  public function isApiKeyFromSettings(): bool {
    return trim((string) $this->settings->get(self::SETTINGS_API_KEY, '')) !== '';
  }

  /**
   * Fetches place rating and reviews for a language.
   *
   * @return array{
   *   place_id?: string,
   *   rating?: float,
   *   user_ratings_total?: int,
   *   url?: string,
   *   reviews?: list<array<string, mixed>>,
   *   error?: string
   * }
   */
  public function fetchPlaceDetails(string $language = '', string $reviews_sort = 'newest'): array {
    $config = $this->configFactory->get('google_reviews.settings');
    $api_key = $this->getApiKey();
    $place_id = trim((string) $config->get('place_id'));
    $endpoint = trim((string) $config->get('api_endpoint'))
      ?: 'https://maps.googleapis.com/maps/api/place/details/json';

    if ($api_key === '' || $place_id === '') {
      return ['error' => 'Missing API key or Place ID.'];
    }
    if (!$this->isValidPlaceId($place_id)) {
      return ['error' => 'Invalid Place ID.'];
    }

    if (!in_array($reviews_sort, ['newest', 'most_relevant'], TRUE)) {
      $reviews_sort = 'newest';
    }

    $query = [
      'place_id' => $place_id,
      'key' => $api_key,
      'fields' => 'place_id,name,rating,user_ratings_total,url,reviews',
      'reviews_sort' => $reviews_sort,
      // Ask Google to translate reviews into the requested language.
      'reviews_no_translations' => 'false',
    ];
    if ($language !== '') {
      $query['language'] = $language;
    }

    try {
      $response = $this->httpClient->request('GET', $endpoint, [
        'query' => $query,
        'timeout' => 20,
      ]);
      $payload = json_decode((string) $response->getBody(), TRUE);
      if (!is_array($payload)) {
        return ['error' => 'Invalid JSON from Places API.'];
      }

      $status = (string) ($payload['status'] ?? '');
      if ($status !== 'OK' && $status !== 'ZERO_RESULTS') {
        $message = (string) ($payload['error_message'] ?? $status);
        $this->logger->error('Places API error: @status @message', [
          '@status' => $status,
          '@message' => $message,
        ]);
        return ['error' => $message !== '' ? $message : $status];
      }

      $result = $payload['result'] ?? [];
      if (!is_array($result)) {
        return [];
      }

      return [
        'place_id' => (string) ($result['place_id'] ?? $place_id),
        'rating' => isset($result['rating']) ? (float) $result['rating'] : NULL,
        'user_ratings_total' => isset($result['user_ratings_total']) ? (int) $result['user_ratings_total'] : NULL,
        'url' => (string) ($result['url'] ?? ''),
        'reviews' => is_array($result['reviews'] ?? NULL) ? $result['reviews'] : [],
      ];
    }
    catch (GuzzleException $e) {
      $this->logger->error('Places API request failed: @message', [
        '@message' => $e->getMessage(),
      ]);
      return ['error' => $e->getMessage()];
    }
  }

}
