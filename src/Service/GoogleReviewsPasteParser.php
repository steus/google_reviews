<?php

declare(strict_types=1);

namespace Drupal\google_reviews\Service;

/**
 * Parses pasted Google review data (simple text, Places JSON, or a short JSON).
 */
class GoogleReviewsPasteParser {

  /**
   * Example plain-text paste shown in the admin instructions.
   */
  public const EXAMPLE_TEXT = <<<'TEXT'
rating: 4.9
total: 42
url: https://maps.google.com/?cid=YOUR_CID

---
author: Ivan Petrov
rating: 5
date: 2026-10-12
text:
Great service, very professional.

---
author: Maria
rating: 5
date: 2026-09-01
text:
Very good.
TEXT;

  /**
   * Example JSON shown in the admin instructions.
   */
  public const EXAMPLE_JSON = <<<'JSON'
{
  "rating": 4.9,
  "user_ratings_total": 42,
  "url": "https://maps.google.com/?cid=YOUR_CID",
  "reviews": [
    {
      "author_name": "Ivan Petrov",
      "rating": 5,
      "text": "Great service, very professional.",
      "time": "2026-10-12",
      "relative_time_description": "2 months ago"
    }
  ]
}
JSON;

  /**
   * Parses pasted text into a normalized Place Details payload.
   *
   * Accepts:
   * - a simple text block copied from Google Maps
   * - a full Places API response ({status, result})
   * - the Places "result" object
   * - a short manual object with rating / total / url / reviews
   * - a bare JSON array of reviews
   *
   * @return array{
   *   place_id?: string,
   *   rating?: float|null,
   *   user_ratings_total?: int|null,
   *   url?: string,
   *   reviews?: list<array<string, mixed>>,
   *   error?: string
   * }
   */
  public function parse(string $raw): array {
    $raw = $this->normalizeRaw($raw);
    if ($raw === '') {
      return ['error' => 'Paste the review data first.'];
    }

    $payload = json_decode($raw, TRUE);
    if (!is_array($payload)) {
      return $this->parseText($raw);
    }

    if ($this->isList($payload)) {
      $payload = ['reviews' => $payload];
    }

    if (isset($payload['status'])) {
      $status = (string) $payload['status'];
      if ($status !== 'OK' && $status !== 'ZERO_RESULTS') {
        $message = (string) ($payload['error_message'] ?? $status);
        return ['error' => $message !== '' ? $message : $status];
      }
      $payload = is_array($payload['result'] ?? NULL) ? $payload['result'] : [];
    }
    elseif (isset($payload['result']) && is_array($payload['result'])) {
      $payload = $payload['result'];
    }

    $reviews_raw = $payload['reviews'] ?? [];
    if (!is_array($reviews_raw)) {
      return ['error' => 'JSON must contain a "reviews" array.'];
    }

    $reviews = [];
    $index = 0;
    foreach ($reviews_raw as $review) {
      if (!is_array($review)) {
        continue;
      }
      $normalized = $this->normalizeReview($review, $index);
      if ($normalized === NULL) {
        continue;
      }
      $reviews[] = $normalized;
      $index++;
    }

    if (!$reviews) {
      return ['error' => 'No usable reviews found. Each review needs author_name (or author) and text.'];
    }

    $rating = $payload['rating'] ?? NULL;
    $total = $payload['user_ratings_total'] ?? $payload['total'] ?? NULL;
    $url = trim((string) ($payload['url'] ?? $payload['reviews_url'] ?? ''));
    $place_id = trim((string) ($payload['place_id'] ?? ''));

    return [
      'place_id' => $place_id,
      'rating' => is_numeric($rating) ? (float) $rating : NULL,
      'user_ratings_total' => is_numeric($total) ? (int) $total : NULL,
      'url' => $url,
      'reviews' => $reviews,
    ];
  }

  /**
   * Parses a simple copy/paste text block.
   *
   * @return array{
   *   place_id?: string,
   *   rating?: float|null,
   *   user_ratings_total?: int|null,
   *   url?: string,
   *   reviews?: list<array<string, mixed>>,
   *   error?: string
   * }
   */
  protected function parseText(string $raw): array {
    $chunks = preg_split('/^\s*---+\s*$/m', $raw) ?: [];
    $header = trim((string) array_shift($chunks));
    $summary = $this->parseTextFields($header);

    $reviews = [];
    $index = 0;
    foreach ($chunks as $chunk) {
      $fields = $this->parseTextFields($chunk);
      if (!$fields) {
        continue;
      }
      $normalized = $this->normalizeReview($fields, $index);
      if ($normalized === NULL) {
        continue;
      }
      $reviews[] = $normalized;
      $index++;
    }

    // Allow a paste that is only reviews, without a --- header.
    if (!$reviews && $header !== '') {
      $fields = $this->parseTextFields($header);
      $normalized = $this->normalizeReview($fields, 0);
      if ($normalized !== NULL) {
        $reviews[] = $normalized;
        $summary = [];
      }
    }

    if (!$reviews) {
      return ['error' => 'Could not read the pasted text. Copy the example and replace the values. Separate reviews with a line containing ---.'];
    }

    $rating = $summary['rating'] ?? NULL;
    $total = $summary['total'] ?? $summary['user_ratings_total'] ?? NULL;
    $url = trim((string) ($summary['url'] ?? $summary['reviews_url'] ?? ''));

    return [
      'place_id' => trim((string) ($summary['place_id'] ?? '')),
      'rating' => is_numeric($rating) ? (float) $rating : NULL,
      'user_ratings_total' => is_numeric($total) ? (int) $total : NULL,
      'url' => $url,
      'reviews' => $reviews,
    ];
  }

  /**
   * Parses "key: value" lines. The text field may continue on following lines.
   *
   * @return array<string, string>
   */
  protected function parseTextFields(string $chunk): array {
    $fields = [];
    $current = '';
    foreach (preg_split("/\r\n|\n|\r/", $chunk) ?: [] as $line) {
      if (preg_match('/^(rating|total|user_ratings_total|url|reviews_url|place_id|author|author_name|date|time|text|review_text|relative_time|relative_time_description)\s*:\s*(.*)$/iu', $line, $matches)) {
        $current = strtolower($matches[1]);
        if ($current === 'author_name') {
          $current = 'author';
        }
        if ($current === 'review_text') {
          $current = 'text';
        }
        if ($current === 'user_ratings_total') {
          $current = 'total';
        }
        if ($current === 'reviews_url') {
          $current = 'url';
        }
        if ($current === 'relative_time_description') {
          $current = 'relative_time';
        }
        $fields[$current] = trim($matches[2]);
        continue;
      }
      if ($current === 'text') {
        $fields['text'] = trim(($fields['text'] ?? '') . "\n" . $line);
      }
    }
    if (isset($fields['author'])) {
      $fields['author_name'] = $fields['author'];
    }
    if (isset($fields['date']) && !isset($fields['time'])) {
      $fields['time'] = $fields['date'];
    }
    if (isset($fields['relative_time'])) {
      $fields['relative_time_description'] = $fields['relative_time'];
    }
    return $fields;
  }

  /**
   * Strips BOM, markdown fences and surrounding whitespace.
   */
  protected function normalizeRaw(string $raw): string {
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
    $raw = trim($raw);
    if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $raw, $matches)) {
      $raw = trim($matches[1]);
    }
    return $raw;
  }

  /**
   * Normalizes one review object from Places API or manual JSON.
   *
   * @param array<string, mixed> $review
   *
   * @return array<string, mixed>|null
   */
  protected function normalizeReview(array $review, int $index): ?array {
    $author = trim((string) ($review['author_name'] ?? $review['author'] ?? ''));
    $text = trim((string) ($review['text'] ?? $review['review_text'] ?? ''));
    if ($author === '') {
      return NULL;
    }

    $rating = $review['rating'] ?? 0;
    $time = $this->parseTime($review['time'] ?? $review['date'] ?? $review['review_time'] ?? NULL);
    if ($time < 1) {
      // Keep paste order: first review is treated as newest.
      $time = time() - $index;
    }

    return [
      'author_name' => $author,
      'author_url' => trim((string) ($review['author_url'] ?? '')),
      'profile_photo_url' => trim((string) ($review['profile_photo_url'] ?? $review['photo'] ?? '')),
      'rating' => is_numeric($rating) ? (float) $rating : 0.0,
      'relative_time_description' => trim((string) ($review['relative_time_description'] ?? $review['relative_time'] ?? '')),
      'text' => $text,
      'time' => $time,
    ];
  }

  /**
   * Parses a Unix timestamp or a date string.
   */
  protected function parseTime(mixed $value): int {
    if ($value === NULL || $value === '') {
      return 0;
    }
    if (is_numeric($value)) {
      $time = (int) $value;
      // Milliseconds from some exports.
      if ($time > 9999999999) {
        $time = (int) floor($time / 1000);
      }
      return $time > 0 ? $time : 0;
    }

    $value = trim((string) $value);
    if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $value, $matches)) {
      $parsed = strtotime(sprintf('%04d-%02d-%02d', (int) $matches[3], (int) $matches[2], (int) $matches[1]));
      return $parsed !== FALSE ? $parsed : 0;
    }

    $parsed = strtotime($value);
    return $parsed !== FALSE ? $parsed : 0;
  }

  /**
   * Whether the decoded JSON is a list (bare reviews array).
   *
   * @param array<mixed> $payload
   */
  protected function isList(array $payload): bool {
    if ($payload === []) {
      return TRUE;
    }
    return array_is_list($payload);
  }

}
