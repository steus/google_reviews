<?php

declare(strict_types=1);

namespace Drupal\google_reviews\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ExtensionPathResolver;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\google_reviews\Entity\GoogleReviewInterface;
use Drupal\google_reviews\Service\GoogleReviewsSync;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Carousel of cached Google reviews.
 */
#[Block(
  id: 'google_reviews_carousel',
  admin_label: new TranslatableMarkup('Google reviews carousel'),
  category: new TranslatableMarkup('Google Reviews'),
)]
class GoogleReviewsCarouselBlock extends BlockBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected GoogleReviewsSync $sync,
    protected LanguageManagerInterface $languageManager,
    protected ConfigFactoryInterface $configFactory,
    protected ExtensionPathResolver $extensionPathResolver,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('google_reviews.sync'),
      $container->get('language_manager'),
      $container->get('config.factory'),
      $container->get('extension.path.resolver'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'limit' => 10,
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function blockForm($form, FormStateInterface $form_state): array {
    $form = parent::blockForm($form, $form_state);
    $form['limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Number of reviews'),
      '#default_value' => $this->configuration['limit'],
      '#min' => 1,
      '#max' => 10,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit($form, FormStateInterface $form_state): void {
    parent::blockSubmit($form, $form_state);
    $this->configuration['limit'] = (int) $form_state->getValue('limit');
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $limit = max(1, min(10, (int) $this->configuration['limit']));
    $config = $this->configFactory->get('google_reviews.settings');
    $only_with_comments = (bool) $config->get('only_with_comments');
    $storage = $this->entityTypeManager->getStorage('google_review');
    $query = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('status', 1)
      ->sort('review_time', 'DESC');
    // Load the full published set when comments are required, then slice.
    // Otherwise a star-only review could occupy a slot and hide a later comment.
    if (!$only_with_comments) {
      $query->range(0, $limit);
    }
    $ids = $query->execute();

    $langcode = $this->languageManager->getCurrentLanguage()->getId();
    $reviews = [];
    $entities = $storage->loadMultiple($ids);
    foreach ($ids as $id) {
      $entity = $entities[$id] ?? NULL;
      if (!$entity instanceof GoogleReviewInterface) {
        continue;
      }
      $translation_count = count($entity->getTranslationLanguages());
      // API sync stores one translation per site language. If that language is
      // missing, keep the review off the page. Paste import usually stores only
      // the default language, so those reviews still fall back.
      if ($entity->hasTranslation($langcode)) {
        $entity = $entity->getTranslation($langcode);
      }
      elseif ($translation_count > 1) {
        continue;
      }
      $text = $entity->getReviewText();
      $relative_time = (string) ($entity->get('relative_time')->value ?? '');
      if ($only_with_comments && trim($text) === '') {
        continue;
      }
      if (trim($text) !== '' && !$this->textMatchesLanguage($entity, $langcode, $text)) {
        continue;
      }
      $reviews[] = [
        'author' => $entity->getAuthorName(),
        'rating' => $entity->getRating(),
        'text' => $text,
        'translated' => $entity->isTranslated(),
        'relative_time' => $relative_time,
        'review_time' => $entity->getReviewTime(),
        'profile_photo_url' => (string) ($entity->get('profile_photo_url')->value ?? ''),
      ];
      if (count($reviews) >= $limit) {
        break;
      }
    }

    if (!$reviews) {
      return [
        '#markup' => '',
        '#cache' => [
          'tags' => [
            'google_review_list',
            'config:google_reviews.settings',
          ],
          'contexts' => ['languages:language_interface'],
        ],
      ];
    }

    $summary = $this->sync->getSummary();
    $show_link = (bool) $config->get('show_reviews_link');
    $link_url = $show_link ? $this->sync->getReviewsUrl() : '';
    $link_text = trim((string) $config->get('reviews_link_text'));
    if ($this->isDefaultReviewsLinkText($link_text)) {
      $link_text = (string) $this->t('See all Google reviews');
    }

    $module_path = $this->extensionPathResolver->getPath('module', 'google_reviews');
    $css_path = DRUPAL_ROOT . '/' . $module_path . '/css/carousel.css';
    $js_path = DRUPAL_ROOT . '/' . $module_path . '/js/carousel.js';
    $css_url = base_path() . $module_path . '/css/carousel.css';
    $js_url = base_path() . $module_path . '/js/carousel.js';
    if (is_file($css_path)) {
      $css_url .= '?' . filemtime($css_path);
    }
    if (is_file($js_path)) {
      $js_url .= '?' . filemtime($js_path);
    }

    $build = [
      '#theme' => 'google_reviews_carousel',
      '#reviews' => $reviews,
      '#rating' => $summary['rating'] ?? NULL,
      '#user_ratings_total' => $summary['user_ratings_total'] ?? NULL,
      '#show_link' => $show_link && $link_url !== '',
      '#link_url' => $link_url,
      '#link_text' => $link_text,
      '#css_url' => $css_url,
      '#show_average_rating' => $config->get('show_average_rating') ?? TRUE,
      '#show_average_rating_stars' => $config->get('show_average_rating_stars') ?? TRUE,
      '#show_review_rating_stars' => $config->get('show_review_rating_stars') ?? TRUE,
      '#hide_relative_time' => (bool) $config->get('hide_relative_time'),
      '#attached' => [
        'library' => ['google_reviews/carousel_loader'],
        'drupalSettings' => [
          'googleReviewsCarousel' => [
            'css' => $css_url,
            'js' => $js_url,
          ],
        ],
      ],
      '#cache' => [
        'tags' => [
          'google_review_list',
          'config:google_reviews.settings',
        ],
        'contexts' => ['languages:language_interface'],
      ],
    ];

    return $build;
  }

  /**
   * Whether the stored link text is the default translatable label.
   *
   * Config may still hold the English source or a translation saved earlier.
   * Those values are detected through the translation API so each site keeps
   * its own wording from the .po files.
   */
  protected function isDefaultReviewsLinkText(string $link_text): bool {
    if ($link_text === '' || $link_text === 'See all Google reviews') {
      return TRUE;
    }

    foreach ($this->languageManager->getLanguages() as $language) {
      $translated = (string) $this->t('See all Google reviews', [], [
        'langcode' => $language->getId(),
      ]);
      if ($link_text === $translated) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Whether the review text is in the page language.
   *
   * Google sometimes leaves a review untranslated even when another language
   * was requested. Those reviews stay hidden on that storefront language.
   * Paste imports usually have no language metadata, so the stored text is
   * shown until an editor adds a translation.
   */
  protected function textMatchesLanguage(GoogleReviewInterface $entity, string $langcode, string $text): bool {
    $text_language = $entity->getTextLanguage();
    if ($text_language !== '') {
      return $text_language === $langcode;
    }

    // Unknown language: keep paste-only reviews visible on every storefront.
    if (count($entity->getTranslationLanguages()) < 2) {
      return TRUE;
    }

    $has_cyrillic = (bool) preg_match('/\p{Cyrillic}/u', $text);
    return match ($langcode) {
      'ru' => $has_cyrillic,
      'et', 'en' => !$has_cyrillic,
      default => TRUE,
    };
  }

}
