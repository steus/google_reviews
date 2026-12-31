<?php

declare(strict_types=1);

namespace Drupal\google_reviews\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Url;
use Drupal\google_reviews\Service\GooglePlacesClient;
use Drupal\google_reviews\Service\GoogleReviewsPasteParser;
use Drupal\google_reviews\Service\GoogleReviewsSync;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Google Reviews module settings, paste import, and optional API sync.
 */
class SettingsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    protected GoogleReviewsSync $sync,
    protected GooglePlacesClient $placesClient,
    protected StateInterface $state,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('google_reviews.sync'),
      $container->get('google_reviews.places_client'),
      $container->get('state'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'google_reviews_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['google_reviews.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('google_reviews.settings');
    $summary = $this->sync->getSummary();
    $last_sync = (int) $this->state->get(GoogleReviewsSync::STATE_LAST_SYNC, 0);

    $form['status'] = [
      '#type' => 'details',
      '#title' => $this->t('Current data'),
      '#open' => TRUE,
    ];
    $refresh_days = (int) ($config->get('refresh_days') ?: 60);
    $auto_refresh = $this->sync->hasCredentials()
      ? $this->t('every @days days, via Google API cron', ['@days' => $refresh_days])
      : $this->t('off. Reviews change only after a new paste import or a manual edit.');

    $form['status']['summary'] = [
      '#theme' => 'item_list',
      '#items' => [
        $this->t('Average rating: @rating', [
          '@rating' => isset($summary['rating']) ? number_format((float) $summary['rating'], 1) : $this->t('n/a'),
        ]),
        $this->t('Total Google reviews: @count', [
          '@count' => $summary['user_ratings_total'] ?? $this->t('n/a'),
        ]),
        $this->t('Last import: @time', [
          '@time' => $last_sync
            ? \Drupal::service('date.formatter')->format($last_sync, 'medium')
            : $this->t('never'),
        ]),
        $this->t('Automatic refresh: @status', [
          '@status' => $auto_refresh,
        ]),
      ],
    ];

    $example = htmlspecialchars(GoogleReviewsPasteParser::EXAMPLE_TEXT, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $form['import'] = [
      '#type' => 'details',
      '#title' => $this->t('How to get review data'),
      '#open' => TRUE,
    ];
    $form['import']['help'] = [
      '#type' => 'item',
      '#markup' => Markup::create(
        '<p>' . $this->t('A Google API key is not required. Copy the public data from Google Maps and paste it into the form.') . '</p>'
        . '<ol>'
        . '<li>' . $this->t('Open <a href=":maps" target="_blank" rel="noopener noreferrer">Google Maps</a> and search for the business by name and city.', [
          ':maps' => 'https://www.google.com/maps',
        ]) . '</li>'
        . '<li>' . $this->t('Open the business card. Under the name, copy the average rating (for example 4.9) and the number of reviews.') . '</li>'
        . '<li>' . $this->t('Open the Reviews tab. Copy the page URL from the browser address bar.') . '</li>'
        . '<li>' . $this->t('Choose up to 5 reviews that have text. For each one copy the author name, star rating, date, and full review text.') . '</li>'
        . '<li>' . $this->t('Paste the values into the box below in the same shape as the example. Separate reviews with a line that contains only ---.') . '</li>'
        . '<li>' . $this->t('Click Import pasted data. A new import replaces the reviews currently stored on the site.') . '</li>'
        . '<li>' . $this->t('Stored reviews can be edited or translated afterwards on the <a href=":list">Google reviews</a> page. Repeat the import when the Google listing should be refreshed.', [
          ':list' => Url::fromRoute('entity.google_review.collection')->toString(),
        ]) . '</li>'
        . '</ol>'
        . '<p>' . $this->t('Date can be 2026-10-12 or 12.10.2026. If the date is omitted, paste order is kept. A Places API JSON response can also be pasted if you already have one.') . '</p>'
        . '<p><strong>' . $this->t('Example') . '</strong></p>'
        . '<pre style="white-space:pre-wrap;max-width:48rem;">' . $example . '</pre>'
      ),
    ];
    $collection_url = Url::fromRoute('entity.google_review.collection')->toString();
    $form['import']['stored_reviews'] = [
      '#type' => 'item',
      '#markup' => Markup::create(
        '<p>' . $this->t('Imported reviews are stored as separate records. Open <a href=":list">Google reviews</a> to edit, hide, or translate a review.', [
          ':list' => $collection_url,
        ]) . '</p>'
      ),
    ];
    $form['import']['paste_data'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Pasted review data'),
      '#rows' => 16,
      '#description' => $this->t('Paste the copied reviews here, then click Import pasted data. A new import replaces the previously stored reviews.'),
      '#attributes' => [
        'placeholder' => GoogleReviewsPasteParser::EXAMPLE_TEXT,
      ],
    ];
    $form['import']['actions'] = [
      '#type' => 'actions',
      'import_paste' => [
        '#type' => 'submit',
        '#value' => $this->t('Import pasted data'),
        '#submit' => ['::submitImportPaste'],
        '#limit_validation_errors' => [['paste_data']],
        '#button_type' => 'primary',
      ],
    ];

    $form['display'] = [
      '#type' => 'details',
      '#title' => $this->t('Block link'),
      '#open' => TRUE,
    ];
    $form['display']['show_average_rating'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show overall rating'),
      '#default_value' => $config->get('show_average_rating') ?? TRUE,
      '#description' => $this->t('Show the place average rating above the carousel.'),
    ];
    $form['display']['show_average_rating_stars'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show overall rating stars'),
      '#default_value' => $config->get('show_average_rating_stars') ?? TRUE,
      '#description' => $this->t('Show star icons next to the overall rating.'),
      '#states' => [
        'visible' => [
          ':input[name="show_average_rating"]' => ['checked' => TRUE],
        ],
      ],
    ];
    $form['display']['show_review_rating_stars'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show review rating stars'),
      '#default_value' => $config->get('show_review_rating_stars') ?? TRUE,
      '#description' => $this->t('Show star icons for each review in the carousel.'),
    ];
    $form['display']['hide_relative_time'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show only absolute dates'),
      '#default_value' => (bool) $config->get('hide_relative_time'),
      '#description' => $this->t('Hide relative time such as “2 months ago”. Each review keeps the calendar date.'),
    ];
    $form['display']['only_with_comments'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show only reviews with comments'),
      '#default_value' => (bool) $config->get('only_with_comments'),
      '#description' => $this->t('Hide star ratings that have no review text.'),
    ];
    $form['display']['show_reviews_link'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show “all reviews” link'),
      '#default_value' => (bool) $config->get('show_reviews_link'),
    ];
    $form['display']['reviews_link_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Custom reviews URL'),
      '#default_value' => $config->get('reviews_link_url'),
      '#description' => $this->t('Optional. Paste the Google Maps reviews URL here if it was not included in the JSON.'),
      '#states' => [
        'visible' => [
          ':input[name="show_reviews_link"]' => ['checked' => TRUE],
        ],
      ],
    ];
    $form['display']['reviews_link_text'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Link text'),
      '#default_value' => $config->get('reviews_link_text') ?: 'See all Google reviews',
      '#states' => [
        'visible' => [
          ':input[name="show_reviews_link"]' => ['checked' => TRUE],
        ],
      ],
    ];

    $form['filter'] = [
      '#type' => 'details',
      '#title' => $this->t('How many reviews to keep'),
      '#open' => FALSE,
    ];
    $form['filter']['max_reviews'] = [
      '#type' => 'number',
      '#title' => $this->t('Max reviews to store'),
      '#default_value' => $config->get('max_reviews') ?: 20,
      '#min' => 1,
      '#max' => 20,
      '#required' => TRUE,
      '#description' => $this->t('Google Place Details returns at most 5 reviews per request. Sync merges newest and most relevant results, which can yield more unique reviews. Paste import can keep the reviews you choose, up to this limit.'),
    ];

    $form['api'] = [
      '#type' => 'details',
      '#title' => $this->t('Optional: automatic sync with Google API'),
      '#open' => FALSE,
      '#description' => $this->t('Use this only if this site has its own Places API key. Leave it empty when reviews are imported by paste.'),
    ];
    $form['api']['api_key_help'] = [
      '#type' => 'item',
      '#markup' => Markup::create(
        '<p><strong>' . $this->t('How to get a Google API key') . '</strong></p>'
        . '<ol>'
        . '<li>' . $this->t('Open <a href=":console" target="_blank" rel="noopener noreferrer">Google Cloud Console</a> and sign in with the Google account that should own the key.', [
          ':console' => 'https://console.cloud.google.com/',
        ]) . '</li>'
        . '<li>' . $this->t('Create a project or select an existing one.') . '</li>'
        . '<li>' . $this->t('Enable billing for that project. Places API requests are not available without billing.') . '</li>'
        . '<li>' . $this->t('Open the <a href=":api" target="_blank" rel="noopener noreferrer">Places API</a> page and click Enable.', [
          ':api' => 'https://console.cloud.google.com/apis/library/places-backend.googleapis.com',
        ]) . '</li>'
        . '<li>' . $this->t('Open <a href=":credentials" target="_blank" rel="noopener noreferrer">Credentials</a>, click Create credentials → API key, and copy the key.', [
          ':credentials' => 'https://console.cloud.google.com/apis/credentials',
        ]) . '</li>'
        . '<li>' . $this->t('Restrict the key to Places API. If the site server has a fixed IP, also restrict the key to that IP.') . '</li>'
        . '<li>' . $this->t('Paste the key into the field below, or put it in settings.php as <code>$settings[\'@key\']</code>.', [
          '@key' => GooglePlacesClient::SETTINGS_API_KEY,
        ]) . '</li>'
        . '</ol>'
      ),
    ];
    $api_key_from_settings = $this->placesClient->isApiKeyFromSettings();
    $form['api']['api_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Google API key'),
      '#default_value' => $api_key_from_settings ? '' : $config->get('api_key'),
      '#required' => FALSE,
      '#disabled' => $api_key_from_settings,
      '#attributes' => $api_key_from_settings ? [
        'placeholder' => $this->t('Provided via settings.php'),
      ] : [],
      '#description' => $this->t('Optional. Places API key from Google Cloud Console. Prefer <code>$settings[\'@key\']</code> in settings.php so the key stays out of config export.', [
        '@key' => GooglePlacesClient::SETTINGS_API_KEY,
      ]),
    ];
    if ($api_key_from_settings) {
      $form['api']['api_key_status'] = [
        '#type' => 'item',
        '#markup' => '<p>' . $this->t('API key is currently loaded from <code>$settings[\'@key\']</code>.', [
          '@key' => GooglePlacesClient::SETTINGS_API_KEY,
        ]) . '</p>',
      ];
    }
    $form['api']['place_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Google Place ID'),
      '#default_value' => $config->get('place_id'),
      '#required' => FALSE,
      '#description' => $this->t('Needed only for API sync. Example: ChIJ…. Find it with the <a href=":link">Place ID finder</a> (first specify the Google API key).', [
        ':link' => 'https://developers.google.com/maps/documentation/javascript/examples/places-placeid-finder',
      ]),
    ];
    $form['api']['maps_url_or_cid'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Maps URL / CID (alternative — not used)'),
      '#default_value' => $config->get('maps_url_or_cid'),
      '#attributes' => ['readonly' => 'readonly'],
      '#description' => $this->t('Alternative lookup by Maps link or CID. Not implemented / non-working. Use Place ID.'),
    ];
    $form['api']['api_endpoint'] = [
      '#type' => 'url',
      '#title' => $this->t('Place Details endpoint'),
      '#default_value' => $config->get('api_endpoint') ?: 'https://maps.googleapis.com/maps/api/place/details/json',
      '#required' => FALSE,
    ];
    $form['api']['refresh_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Refresh every (days)'),
      '#default_value' => $config->get('refresh_days') ?: 60,
      '#min' => 1,
      '#max' => 365,
      '#required' => FALSE,
      '#description' => $this->t('Used only for automatic API sync. Cron fetches new reviews after this many days, and only when a Google API key and Place ID are set. Paste import does not refresh on a schedule.'),
    ];
    $form['api']['minimum_rating'] = [
      '#type' => 'number',
      '#title' => $this->t('Minimum rating to keep'),
      '#default_value' => $config->get('minimum_rating') ?? 4,
      '#min' => 1,
      '#max' => 5,
      '#step' => 0.5,
      '#required' => FALSE,
      '#description' => $this->t('Used only during API sync. Reviews below this rating are ignored.'),
    ];
    $form['api']['actions_sync'] = [
      '#type' => 'actions',
      'sync_now' => [
        '#type' => 'submit',
        '#value' => $this->t('Save and sync now'),
        '#submit' => ['::submitForm', '::submitSync'],
        '#button_type' => 'secondary',
      ],
    ];

    $form['schema'] = [
      '#type' => 'details',
      '#title' => $this->t('Schema.org markup'),
      '#open' => FALSE,
      '#description' => $this->t('Reviews stay on the page as text. They are not added to the structured data: Google does not show stars when a business publishes reviews about itself, and a second company block duplicated the one already in the site template.'),
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    $place_id = trim((string) $form_state->getValue('place_id'));
    if ($place_id !== '' && !$this->placesClient->isValidPlaceId($place_id)) {
      $form_state->setErrorByName('place_id', $this->t('Place ID looks invalid. Expected something like ChIJ…'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('google_reviews.settings');
    // Keep config api_key untouched when the real key comes from settings.php.
    if (!$this->placesClient->isApiKeyFromSettings()) {
      $config->set('api_key', trim((string) $form_state->getValue('api_key')));
    }

    $endpoint = trim((string) $form_state->getValue('api_endpoint'));
    $refresh_days = (int) $form_state->getValue('refresh_days');
    $minimum_rating = $form_state->getValue('minimum_rating');

    $config
      ->set('place_id', trim((string) $form_state->getValue('place_id')))
      ->set('maps_url_or_cid', trim((string) $form_state->getValue('maps_url_or_cid')))
      ->set('api_endpoint', $endpoint !== '' ? $endpoint : 'https://maps.googleapis.com/maps/api/place/details/json')
      ->set('refresh_days', $refresh_days > 0 ? $refresh_days : 60)
      ->set('minimum_rating', $minimum_rating !== NULL && $minimum_rating !== '' ? (float) $minimum_rating : 4)
      ->set('max_reviews', (int) $form_state->getValue('max_reviews'))
      ->set('only_with_comments', (bool) $form_state->getValue('only_with_comments'))
      ->set('show_average_rating', (bool) $form_state->getValue('show_average_rating'))
      ->set('show_average_rating_stars', (bool) $form_state->getValue('show_average_rating_stars'))
      ->set('show_review_rating_stars', (bool) $form_state->getValue('show_review_rating_stars'))
      ->set('hide_relative_time', (bool) $form_state->getValue('hide_relative_time'))
      ->set('show_reviews_link', (bool) $form_state->getValue('show_reviews_link'))
      ->set('reviews_link_url', trim((string) $form_state->getValue('reviews_link_url')))
      ->set('reviews_link_text', trim((string) $form_state->getValue('reviews_link_text')))
      ->set('schema_enabled', FALSE)
      ->save();
    parent::submitForm($form, $form_state);
  }

  /**
   * Imports reviews from the paste box. Does not require an API key.
   */
  public function submitImportPaste(array &$form, FormStateInterface $form_state): void {
    $raw = (string) $form_state->getValue('paste_data');
    $result = $this->sync->importFromPaste($raw);
    if ($result['ok']) {
      $this->messenger()->addStatus($this->t('Imported @imported reviews (@deleted removed).', [
        '@imported' => $result['imported'],
        '@deleted' => $result['deleted'],
      ]));
    }
    else {
      $this->messenger()->addError($this->t('Import failed: @message', [
        '@message' => $result['message'],
      ]));
    }
    $form_state->setRebuild(TRUE);
  }

  /**
   * Saves settings then runs a Places sync.
   */
  public function submitSync(array &$form, FormStateInterface $form_state): void {
    $result = $this->sync->sync();
    if ($result['ok']) {
      $this->messenger()->addStatus($this->t('@message', ['@message' => $result['message']]));
    }
    else {
      $this->messenger()->addError($this->t('Sync failed: @message', [
        '@message' => $result['message'],
      ]));
    }
  }

}
