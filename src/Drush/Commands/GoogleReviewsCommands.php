<?php

declare(strict_types=1);

namespace Drupal\google_reviews\Drush\Commands;

use Drupal\google_reviews\Service\GoogleReviewsSync;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Drush commands for Google reviews sync.
 */
final class GoogleReviewsCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    #[Autowire(service: 'google_reviews.sync')]
    private readonly GoogleReviewsSync $sync,
  ) {
    parent::__construct();
  }

  /**
   * Sync Google Place reviews into entities.
   */
  #[CLI\Command(name: 'google-reviews:sync', aliases: ['gr-sync'])]
  #[CLI\Usage(name: 'google-reviews:sync', description: 'Fetch reviews from Places API and update entities. Requires an API key.')]
  public function sync(): void {
    $result = $this->sync->sync();
    if ($result['ok']) {
      $this->logger()->success($result['message']);
      return;
    }
    $this->logger()->error($result['message']);
  }

}
