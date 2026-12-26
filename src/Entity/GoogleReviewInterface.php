<?php

declare(strict_types=1);

namespace Drupal\google_reviews\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;

/**
 * Interface for Google review entities.
 */
interface GoogleReviewInterface extends ContentEntityInterface, EntityChangedInterface {

  /**
   * Returns the stable key from Google (author + time).
   */
  public function getGoogleKey(): string;

  /**
   * Returns the author display name.
   */
  public function getAuthorName(): string;

  /**
   * Returns the star rating (1–5).
   */
  public function getRating(): float;

  /**
   * Returns the review body text.
   */
  public function getReviewText(): string;

  /**
   * Returns the language of the stored review text.
   */
  public function getTextLanguage(): string;

  /**
   * Whether Google translated the stored review text.
   */
  public function isTranslated(): bool;

  /**
   * Returns the Unix time when the review was written.
   */
  public function getReviewTime(): int;

  /**
   * Whether the review is published.
   */
  public function isPublished(): bool;

}
