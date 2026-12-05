<?php

namespace Drupal\cookieless_stats\Form;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirm form deleting all collected statistics.
 */
class PurgeForm extends ConfirmFormBase {

  /**
   * Constructs a PurgeForm.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $invalidator
   *   The cache tags invalidator.
   */
  public function __construct(
    protected Connection $database,
    protected StateInterface $state,
    protected CacheTagsInvalidatorInterface $invalidator,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('database'),
      $container->get('state'),
      $container->get('cache_tags.invalidator'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'cookieless_stats_purge';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Purge all statistics data?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('This deletes all raw hits, visits, downloads, daily totals and node counters. This action cannot be undone.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Purge all data');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('cookieless_stats.settings');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $nids = $this->database->select('cookieless_stats_node', 'n')
      ->fields('n', ['nid'])
      ->execute()
      ->fetchCol();
    foreach (['hit', 'visit', 'download', 'daily', 'node'] as $table) {
      $this->database->truncate('cookieless_stats_' . $table)->execute();
    }
    if ($this->database->schema()->tableExists('flood')) {
      $this->database->delete('flood')
        ->condition('event', ['cookieless_stats.hit', 'cookieless_stats.hit_ip'], 'IN')
        ->execute();
    }
    $this->state->deleteMultiple([
      'cookieless_stats.salt',
      'cookieless_stats.last_error',
      'cookieless_stats.private_ip_seen',
    ]);
    if ($nids) {
      $this->invalidator->invalidateTags(array_map(
        static fn ($nid) => 'cookieless_stats:node:' . $nid,
        $nids
      ));
    }
    $this->messenger()->addStatus($this->t('All statistics data has been purged.'));
    $form_state->setRedirect('cookieless_stats.settings');
  }

}
