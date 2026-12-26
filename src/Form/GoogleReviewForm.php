<?php

declare(strict_types=1);

namespace Drupal\google_reviews\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;

/**
 * Form controller for Google review edit forms.
 */
class GoogleReviewForm extends ContentEntityForm {

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $status = parent::save($form, $form_state);
    $entity = $this->entity;
    $this->messenger()->addStatus($this->t('Saved review by %author.', [
      '%author' => $entity->label(),
    ]));
    $form_state->setRedirectUrl($entity->toUrl('collection'));
    return $status;
  }

}
