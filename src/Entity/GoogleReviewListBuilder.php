<?php

declare(strict_types=1);

namespace Drupal\google_reviews\Entity;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Link;
use Drupal\Core\Url;

/**
 * List builder for Google review entities.
 */
class GoogleReviewListBuilder extends EntityListBuilder {

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    $header['author'] = $this->t('Author');
    $header['rating'] = $this->t('Rating');
    $header['text'] = $this->t('Text');
    $header['review_time'] = $this->t('Reviewed');
    $header['status'] = $this->t('Status');
    return $header + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    assert($entity instanceof GoogleReviewInterface);

    $text = $entity->getReviewText();
    if (mb_strlen($text) > 80) {
      $text = mb_substr($text, 0, 77) . '…';
    }

    $row['author'] = Link::createFromRoute(
      $entity->getAuthorName() ?: $this->t('(no name)'),
      'entity.google_review.edit_form',
      ['google_review' => $entity->id()],
    );
    $row['rating'] = number_format($entity->getRating(), 1);
    $row['text'] = $text;
    $row['review_time'] = $entity->getReviewTime()
      ? \Drupal::service('date.formatter')->format($entity->getReviewTime(), 'short')
      : '';
    $row['status'] = $entity->isPublished() ? $this->t('Published') : $this->t('Unpublished');
    return $row + parent::buildRow($entity);
  }

  /**
   * {@inheritdoc}
   */
  public function getDefaultOperations(EntityInterface $entity): array {
    $operations = parent::getDefaultOperations($entity);
    if ($entity->isTranslatable() && \Drupal::moduleHandler()->moduleExists('content_translation')) {
      $operations['translate'] = [
        'title' => $this->t('Translate'),
        'weight' => 20,
        'url' => Url::fromRoute('entity.google_review.content_translation_overview', [
          'google_review' => $entity->id(),
        ]),
      ];
    }
    return $operations;
  }

}
