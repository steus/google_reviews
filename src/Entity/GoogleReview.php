<?php

declare(strict_types=1);

namespace Drupal\google_reviews\Entity;

use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the Google review content entity.
 *
 * @ContentEntityType(
 *   id = "google_review",
 *   label = @Translation("Google review"),
 *   label_collection = @Translation("Google reviews"),
 *   label_singular = @Translation("Google review"),
 *   label_plural = @Translation("Google reviews"),
 *   label_count = @PluralTranslation(
 *     singular = "@count Google review",
 *     plural = "@count Google reviews",
 *   ),
 *   handlers = {
 *     "list_builder" = "Drupal\google_reviews\Entity\GoogleReviewListBuilder",
 *     "view_builder" = "Drupal\Core\Entity\EntityViewBuilder",
 *     "form" = {
 *       "default" = "Drupal\google_reviews\Form\GoogleReviewForm",
 *       "edit" = "Drupal\google_reviews\Form\GoogleReviewForm",
 *       "delete" = "Drupal\Core\Entity\ContentEntityDeleteForm",
 *     },
 *     "access" = "Drupal\google_reviews\GoogleReviewAccessControlHandler",
 *     "views_data" = "Drupal\views\EntityViewsData",
 *     "route_provider" = {
 *       "html" = "Drupal\Core\Entity\Routing\AdminHtmlRouteProvider",
 *     },
 *     "translation" = "Drupal\content_translation\ContentTranslationHandler",
 *   },
 *   base_table = "google_review",
 *   data_table = "google_review_field_data",
 *   translatable = TRUE,
 *   admin_permission = "administer google reviews",
 *   entity_keys = {
 *     "id" = "id",
 *     "label" = "author_name",
 *     "uuid" = "uuid",
 *     "langcode" = "langcode",
 *     "published" = "status",
 *   },
 *   links = {
 *     "canonical" = "/admin/content/google-reviews/{google_review}",
 *     "edit-form" = "/admin/content/google-reviews/{google_review}/edit",
 *     "delete-form" = "/admin/content/google-reviews/{google_review}/delete",
 *     "collection" = "/admin/content/google-reviews",
 *   },
 * )
 */
class GoogleReview extends ContentEntityBase implements GoogleReviewInterface {

  use EntityChangedTrait;

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    if ($this->getGoogleKey() === '') {
      $key = \Drupal::service('google_reviews.sync')->buildGoogleKey([
        'author_name' => $this->getAuthorName(),
        'time' => $this->getReviewTime(),
        'text' => $this->getReviewText(),
      ]);
      $this->set('google_key', $key !== '' ? $key : hash('sha256', uniqid('google_review_', TRUE)));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getGoogleKey(): string {
    return (string) ($this->get('google_key')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getAuthorName(): string {
    return (string) ($this->get('author_name')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getRating(): float {
    return (float) ($this->get('rating')->value ?? 0);
  }

  /**
   * {@inheritdoc}
   */
  public function getReviewText(): string {
    return (string) ($this->get('review_text')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getTextLanguage(): string {
    return (string) ($this->get('text_language')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function isTranslated(): bool {
    return (bool) ($this->get('translated')->value ?? FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function getReviewTime(): int {
    return (int) ($this->get('review_time')->value ?? 0);
  }

  /**
   * {@inheritdoc}
   */
  public function isPublished(): bool {
    return (bool) ($this->get('status')->value ?? FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['google_key'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Google key'))
      ->setDescription(new TranslatableMarkup('Stable key derived from author and review time. Generated automatically when empty.'))
      ->setRequired(FALSE)
      ->setSetting('max_length', 64)
      ->addConstraint('UniqueField')
      ->setDisplayConfigurable('form', FALSE);

    $fields['author_name'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Author'))
      ->setRequired(TRUE)
      ->setTranslatable(FALSE)
      ->setSetting('max_length', 255)
      ->setDisplayOptions('view', [
        'label' => 'hidden',
        'type' => 'string',
        'weight' => 0,
      ])
      ->setDisplayOptions('form', [
        'type' => 'string_textfield',
        'weight' => 0,
      ])
      ->setDisplayConfigurable('view', TRUE)
      ->setDisplayConfigurable('form', TRUE);

    $fields['author_url'] = BaseFieldDefinition::create('uri')
      ->setLabel(new TranslatableMarkup('Author URL'))
      ->setTranslatable(FALSE)
      ->setDisplayOptions('form', [
        'type' => 'uri',
        'weight' => 1,
      ])
      ->setDisplayConfigurable('form', TRUE);

    $fields['profile_photo_url'] = BaseFieldDefinition::create('uri')
      ->setLabel(new TranslatableMarkup('Profile photo URL'))
      ->setTranslatable(FALSE)
      ->setDisplayOptions('form', [
        'type' => 'uri',
        'weight' => 2,
      ])
      ->setDisplayConfigurable('form', TRUE);

    $fields['rating'] = BaseFieldDefinition::create('decimal')
      ->setLabel(new TranslatableMarkup('Rating'))
      ->setRequired(TRUE)
      ->setTranslatable(FALSE)
      ->setSetting('precision', 2)
      ->setSetting('scale', 1)
      ->setDisplayOptions('view', [
        'label' => 'inline',
        'type' => 'number_decimal',
        'weight' => 1,
      ])
      ->setDisplayOptions('form', [
        'type' => 'number',
        'weight' => 3,
      ])
      ->setDisplayConfigurable('view', TRUE)
      ->setDisplayConfigurable('form', TRUE);

    $fields['review_text'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Review text'))
      ->setTranslatable(TRUE)
      ->setDisplayOptions('view', [
        'label' => 'hidden',
        'type' => 'basic_string',
        'weight' => 2,
      ])
      ->setDisplayOptions('form', [
        'type' => 'string_textarea',
        'weight' => 4,
        'settings' => ['rows' => 5],
      ])
      ->setDisplayConfigurable('view', TRUE)
      ->setDisplayConfigurable('form', TRUE);

    $fields['original_language'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Original language'))
      ->setTranslatable(FALSE)
      ->setSetting('max_length', 16);

    $fields['text_language'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Text language'))
      ->setTranslatable(TRUE)
      ->setSetting('max_length', 16);

    $fields['translated'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Translated by Google'))
      ->setTranslatable(TRUE)
      ->setDefaultValue(FALSE);

    $fields['relative_time'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Relative time'))
      ->setTranslatable(TRUE)
      ->setSetting('max_length', 128)
      ->setDisplayOptions('view', [
        'label' => 'hidden',
        'type' => 'string',
        'weight' => 3,
      ])
      ->setDisplayOptions('form', [
        'type' => 'string_textfield',
        'weight' => 5,
      ])
      ->setDisplayConfigurable('view', TRUE)
      ->setDisplayConfigurable('form', TRUE);

    $fields['review_time'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Review time'))
      ->setTranslatable(FALSE)
      ->setDisplayOptions('view', [
        'label' => 'inline',
        'type' => 'timestamp',
        'weight' => 4,
      ])
      ->setDisplayOptions('form', [
        'type' => 'datetime_timestamp',
        'weight' => 6,
      ])
      ->setDisplayConfigurable('view', TRUE)
      ->setDisplayConfigurable('form', TRUE);

    $fields['status'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Published'))
      ->setDefaultValue(TRUE)
      ->setTranslatable(TRUE)
      ->setDisplayOptions('form', [
        'type' => 'boolean_checkbox',
        'settings' => [
          'display_label' => TRUE,
        ],
        'weight' => 20,
      ])
      ->setDisplayConfigurable('form', TRUE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'))
      ->setTranslatable(FALSE);

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'))
      ->setTranslatable(FALSE);

    return $fields;
  }

}
